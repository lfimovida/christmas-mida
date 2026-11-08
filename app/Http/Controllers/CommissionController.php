<?php

namespace App\Http\Controllers;

use App\Models\CancellationDebtBalance;
use App\Models\Commission;
use App\Models\CommissionAdjustment;
use App\Models\Funding;
use App\Models\GeneralSetting;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Commissions\BaseCommissionCalculator;
use App\Models\CommissionPolicy;
use App\Models\CommissionStatus;
use App\Models\ImportConflict;
use App\Services\Commissions\CommissionGenerator;
use App\Support\ExecutionTime;
use App\Support\CommissionMonthLock;
use App\Support\PayFlags;
use App\Exceptions\CommissionMonthPaidException;
use App\Services\WalletUnlock\WalletUnlockVerifier;
use App\Services\MockModeService;
use Illuminate\Http\Request;
use App\Services\Rvs\RvsFileDetector;
use App\Services\Rvs\RvsSnapshotSync;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;
use App\Imports\PaidReceiptsImport;
use App\Imports\OverduePaymentsImport;
use App\Imports\InCollectionPaymentsImport;
use App\Imports\CancellationProcessImport;
use App\Imports\CancelledReceiptsImport;
use App\Imports\RealVidaPdfImport;



class CommissionController extends Controller
{
    protected CommissionGenerator $commission_generator;
    protected WalletUnlockVerifier $wallet_unlock_verifier;


    public function __construct(CommissionGenerator $commission_generator, WalletUnlockVerifier $wallet_unlock_verifier)
    {
        $this->commission_generator = $commission_generator;
        $this->wallet_unlock_verifier = $wallet_unlock_verifier;
    }

    public function generateCommissions() {
        $this->assertCanGenerateCommissions();
        return Inertia::render('Commissions/Generate', [
            'publishedMonths' => GeneralSetting::getPublishedCommissionMonths(),
            'paidMonths' => CommissionMonthLock::lockedMonths(),
        ]);
    }

    /**
     * Commission generation is a company-wide financial close — only CEO and
     * FinancialDirector may trigger it. Defense in depth on top of the route
     * middleware (role:CEO|FinancialDirector).
     */
    private function assertCanGenerateCommissions(): void
    {
        if (!Auth::user() || !Auth::user()->hasAnyRole(['CEO', 'FinancialDirector'])) {
            abort(403, 'Apenas o CEO e a Direção Financeira podem gerar comissões.');
        }
    }

    public function generateCommissionsPost(Request $request) {
        $this->assertCanGenerateCommissions();
        ExecutionTime::extend(300); // 5 minutes for large XLS files + commission generation
        Log::info("Commission generation request received", ['month' => $request->input('month'), 'year' => $request->input('year')]);

        $request->validate([
            // Real Vida Seguros files (all optional)
            'paid_receipts_file' => 'nullable|mimes:csv,xls,xlsx|max:16384', // 16MB max
            'overdue_file' => 'nullable|mimes:csv,xls,xlsx|max:16384', // 16MB max
            'in_collection_file' => 'nullable|mimes:csv,xls,xlsx|max:16384', // 16MB max
            'cancellation_process_file' => 'nullable|mimes:csv,xls,xlsx|max:16384', // 16MB max
            'cancelled_receipts_file' => 'nullable|mimes:csv,xls,xlsx|max:16384', // 16MB max
            'extract_pdf_file'   => 'nullable|mimes:pdf|max:16384',
            // Files the browser could not name-match, routed by content below.
            'unclassified_files' => 'nullable|array',
            'unclassified_files.*' => 'file|mimes:csv,xls,xlsx|max:16384',
            'month' => 'required|integer|min:1|max:12',
            'year' => 'required|integer|min:2020|max:2030'
        ]);

        $importResults = [];
        $allUnmatched = [];
        $hasConflicts = false;

        $month = $request->input('month');
        $year  = $request->input('year');

        // LF-100421 — um mês pago nunca é regenerado, publicado ou não. Vem
        // antes da guarda de «publicado» (que tem saída: Despublicar) e antes
        // das importações, que também escrevem no mês.
        try {
            CommissionMonthLock::assertUnlocked((int) $year, (int) $month, ['entry' => 'web:commissions.generate-post', 'user_id' => Auth::id()]);
        } catch (CommissionMonthPaidException $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage(), 'message' => $e->getMessage()], 422);
        }

        // Refuse to overwrite a published month. The unpublish toggle is the
        // explicit escape hatch ("Comissões geradas" → Despublicar). Mirrors
        // the "paid" lock on excludeCommissionPolicy / addAdjustment.
        if (GeneralSetting::isCommissionMonthPublished((int) $year, (int) $month)) {
            Log::warning("Refused to regenerate published commissions", ['year' => $year, 'month' => $month, 'user_id' => Auth::id()]);
            return response()->json([
                'success' => false,
                'error'   => 'Não é possível regenerar comissões já publicadas. Despublique o mês primeiro em "Comissões geradas".',
                'message' => 'Não é possível regenerar comissões já publicadas. Despublique o mês primeiro em "Comissões geradas".',
            ], 422);
        }

        // The RVS Excel reports for this run, keyed by the field the importers
        // expect. Held locally rather than pushed back into the Request:
        // Request::allFiles() memoises into $convertedFiles the first time it
        // runs — which validation above already did — so files injected
        // afterwards are invisible to hasFile() and would be silently skipped.
        $rvsFiles = [];
        foreach (self::RVS_FIELD_BY_REPORT as $field) {
            if ($request->hasFile($field)) {
                $rvsFiles[$field] = $request->file($field);
            }
        }

        // Files the browser could not classify by name go to the detector, which
        // reads the columns instead. RVS exports every report as
        // "ListaDeRecibos.xls", so name-matching silently dropped them and the
        // close then ran with no files at all, generating from stale data.
        //
        // A name-matched file always wins: a slot already filled is never
        // overwritten, so a correctly named upload follows exactly the path it
        // follows today.
        if ($request->hasFile('unclassified_files')) {
            $stillUnknown = $this->routeUnclassifiedFiles($request->file('unclassified_files'), $rvsFiles);

            if ($stillUnknown) {
                return response()->json([
                    'success' => false,
                    'message' => 'Não foi possível identificar: ' . implode(', ', $stillUnknown)
                        . '. Confirme que são exportações de recibos da Real Vida, ou remova-os antes de gerar.',
                ], 422);
            }
        }

        // Commission source policy:
        //   'xls'    -> ignore PDF, run the 5 xls importers (legacy).
        //   'pdf'    -> run PDF (if uploaded); ignore paid/cancelled xls; xls
        //               status-tracking files (overdue / in_collection /
        //               pending_cancellation) still run.
        //   'hybrid' -> PDF if uploaded, else fall back to xls. Safe rollout default.
        $commissionSource = GeneralSetting::getCommissionSource();
        $hasPdf  = $request->hasFile('extract_pdf_file');
        $usePdf  = $hasPdf && in_array($commissionSource, ['pdf', 'hybrid'], true);

        // Run the PDF importer first when applicable. Successful PDF import
        // produces the same policy_payments rows the xls cobrados + anulados
        // importers would, so we skip those two xls importers below.
        $pdfImporter = null;
        if ($usePdf) {
            try {
                $pdfImporter = new RealVidaPdfImport();
                $pdfImporter->setTargetMonth((int) $month, (int) $year);
                Log::info('Processing RVS PDF extract');
                $pdfImporter->import($request->file('extract_pdf_file')->getRealPath());
                $stats = $pdfImporter->getStats();
                $importResults['extract_pdf_file'] = $stats;
                $allUnmatched = array_merge($allUnmatched, $pdfImporter->getUnmatched());
                Log::info('Completed processing extract_pdf_file', $stats);
            } catch (\Throwable $e) {
                Log::error('Error processing PDF extract: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
                // Return a JSON error (not redirect) so the axios client surfaces
                // the failure. A redirect()->back() resolves to a 200 page and the
                // frontend mistakes it for success.
                return response()->json([
                    'success' => false,
                    'message' => "Erro ao processar o PDF do Extrato RVS: " . $e->getMessage(),
                ], 422);
            }
        }

        // Pick the xls importers we still need to run.
        //
        // When PDF is used, the only xls importer that's redundant is the
        // paid_receipts (Recibos cobrados) one — the PDF's wallet section
        // covers it. Recibos anulados xls still has to run because the PDF
        // does NOT list cancellations of policies that have no active
        // receipt this month (e.g. an 8-month-old first-year policy
        // cancelled in March only appears in the xls anulados file). The
        // 3 status-tracking files always run.
        if ($usePdf) {
            $realVidaFiles = [
                'overdue_file'             => new OverduePaymentsImport(),
                'in_collection_file'       => new InCollectionPaymentsImport(),
                'cancellation_process_file'=> new CancellationProcessImport(),
                'cancelled_receipts_file'  => new CancelledReceiptsImport(),
            ];
        } else {
            $realVidaFiles = [
                'paid_receipts_file'       => new PaidReceiptsImport(),
                'overdue_file'             => new OverduePaymentsImport(),
                'in_collection_file'       => new InCollectionPaymentsImport(),
                'cancellation_process_file'=> new CancellationProcessImport(),
                'cancelled_receipts_file'  => new CancelledReceiptsImport(),
            ];
        }

        foreach ($realVidaFiles as $fileKey => $importer) {
            if (isset($rvsFiles[$fileKey])) {
                try {
                    $importer->setTargetMonth((int) $month, (int) $year);

                    Log::info("Processing Real Vida file: {$fileKey}");
                    // Suppress E_WARNING from PhpSpreadsheet's XLS reader (binary format quirks)
                    set_error_handler(function ($errno, $errstr) {
                        if ($errno === E_WARNING || $errno === E_NOTICE) return true;
                        return false;
                    });
                    try {
                        Excel::import($importer, $rvsFiles[$fileKey]);
                    } finally {
                        restore_error_handler();
                    }

                    $stats = $importer->getStats();
                    $importResults[$fileKey] = $stats;
                    $allUnmatched = array_merge($allUnmatched, $importer->getUnmatched());

                    if ($importer->hasConflicts()) {
                        $hasConflicts = true;
                    }

                    Log::info("Completed processing {$fileKey}", $stats);
                } catch (\Exception $e) {
                    Log::error("Error processing {$fileKey}: " . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
                    return response()->json([
                        'success' => false,
                        'message' => "Erro ao processar o ficheiro '{$fileKey}'. Verifique o formato e tente novamente.",
                    ], 422);
                }
            }
        }

        // Check for conflicts before proceeding
        if ($hasConflicts) {
            $conflictCount = ImportConflict::where('resolved', false)->count();
            return response()->json([
                'success' => false,
                'message' => "Foram detectados {$conflictCount} conflitos nos dados importados. Por favor, reveja antes de continuar.",
            ], 422);
        }

        // Collect matched policy user IDs across all importers (incl. PDF if it ran)
        $matchedPolicyUserIds = [];
        if ($pdfImporter) {
            $matchedPolicyUserIds = array_merge($matchedPolicyUserIds, $pdfImporter->getMatchedUserIds());
        }
        foreach ($realVidaFiles as $importer) {
            $matchedPolicyUserIds = array_merge($matchedPolicyUserIds, $importer->getMatchedUserIds());
        }
        $matchedPolicyUserIds = array_unique($matchedPolicyUserIds);

        Log::info("Generating commissions for month: $month, year: $year");

        $commissionRoles = [
            'Consultant',
            'TeamDirector',
            'JuniorDistrictDirector',
            'Coordinator',
            'NationalCoordinator',
            'OperationsDirector',
            'CreditTeamManager',
        ];

        if (!empty($matchedPolicyUserIds)) {
            // Only generate for users who had activity in the RVS files plus their supervisors
            // (supervisors earn team commissions from their subordinates' production).
            //
            // RVS matching only sees insurance activity, but credit pays too:
            // producers whose funding hits the commission trigger in the target
            // month, and every Gestor(a) de Crédito (paid per credit process
            // assigned to her), would otherwise be silently dropped from the
            // close. Both are added before the supervisor-chain expansion so
            // their supervisors also earn their team commissions.
            $creditProducerIds = [];
            $deededStatus = ProposalStatus::where('slug', 'funding-deeded')->first();
            if ($deededStatus) {
                $creditProducerIds = BaseCommissionCalculator::applyFundingMonthFilter(
                    Funding::query(), $deededStatus, (int) $year, (int) $month
                )->pluck('user_id')->filter()->unique()->values()->all();
            }
            $creditManagerIds = User::role('CreditTeamManager')->pluck('id')->all();

            $affectedUserIds = array_values(array_unique(array_merge(
                $matchedPolicyUserIds,
                $creditProducerIds,
                $creditManagerIds
            )));
            // Supervisores (até 5 níveis) e, LF-1470, sempre os Coordenadores
            // Nacionais: a base deles é a produção da empresa inteira.
            $users = CommissionGenerator::usersAffectedByFiles($affectedUserIds, $commissionRoles);

            Log::info("RVS import matched " . count($matchedPolicyUserIds) . " policy owner(s), "
                . count($creditProducerIds) . " credit producer(s), " . count($creditManagerIds)
                . " credit manager(s). Generating commissions for " . $users->count() . " users (including supervisors).");
        } else {
            // No RVS files uploaded — generate for all eligible users
            $users = User::whereHas('roles', function($query) use ($commissionRoles) {
                $query->whereIn('name', $commissionRoles);
            })->get();

            Log::info("No RVS files provided. Generating commissions for all " . $users->count() . " eligible users.");
        }

        Log::info("Found " . $users->count() . " users for commission generation");

        // Toggle: use current rates instead of historical rates for the target month
        $useCurrentRates = (bool) $request->input('use_current_rates', false);
        if ($useCurrentRates) {
            \App\Models\CommissionSetting::$useCurrentRates = true;
            Log::info("Using CURRENT commission rates (ignoring historical audit trail)");
        }

        // LF-1393 — quem tem «recebe comissões» desligado no mês continua a
        // passar pelo gerador (a dívida de cancelados é registada), mas sem
        // pagamento. Diz-se quem, para a Financeira ver.
        $flagOff = $users->reject(fn ($u) => PayFlags::receivesCommissions($u, (int) $year, (int) $month))->values();

        $generatedCount = 0;
        $errors = [];

        foreach ($users as $user) {
            try {
                Log::info("Generating commission for user: {$user->name} (ID: {$user->id})");
                $this->commission_generator->generateCommission($user, $month, $year);
                $generatedCount++;
                Log::info("Successfully generated commission for user: {$user->name}");
            } catch (CommissionMonthPaidException $e) {
                // Um recibo chegou a meio da geração: o mês fechou, pára aqui.
                // Não é um sucesso — quem gerou tem de saber que ficou a meio.
                \App\Models\CommissionSetting::$useCurrentRates = false;
                $message = "Geração interrompida depois de {$generatedCount} utilizador(es): " . $e->getMessage();

                return response()->json(['success' => false, 'error' => $message, 'message' => $message, 'commissionsGenerated' => $generatedCount], 422);
            } catch (\Exception $e) {
                $errorMsg = "Erro ao gerar comissões para {$user->name}: " . $e->getMessage();
                $errors[] = $errorMsg;
                Log::error($errorMsg . " | Stack trace: " . $e->getTraceAsString());
            }
        }

        // Reset the current rates flag
        \App\Models\CommissionSetting::$useCurrentRates = false;

        $message = "Comissões geradas com sucesso para {$generatedCount} utilizadores.";
        if ($flagOff->isNotEmpty()) {
            $message .= ' Sem pagamento («recebe comissões» desligado; só a dívida de cancelados): '
                . $flagOff->pluck('name')->implode(', ') . '.';
        }
        if ($useCurrentRates) {
            $message .= " (Taxas atuais aplicadas, ignorando histórico.)";
        }
        if (!empty($errors)) {
            $message .= " Erros: " . implode(', ', $errors);
        }

        // Refresh the "Apólices em Risco" mirror from the same uploads, so the
        // close does not leave it a month behind. Runs last and in isolation:
        // it writes only rvs_snapshot_receipts, and a failure here must never
        // fail or roll back commissions that are already generated.
        $snapshotMessage = $this->refreshRvsSnapshot($rvsFiles);
        if ($snapshotMessage) {
            $message .= ' ' . $snapshotMessage;
        }

        // Return JSON response with statistics for AJAX requests
        if (request()->expectsJson() || request()->ajax()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'importStats' => $importResults,
                'commissionsGenerated' => $generatedCount,
                'unmatched' => $allUnmatched,
                'errors' => $errors
            ]);
        }

        return redirect()->intended(route('homepage'))->with('success', $message);
    }

    /** Detector report key => the request field the importers read. */
    private const RVS_FIELD_BY_REPORT = [
        'in-collection'        => 'in_collection_file',
        'overdue'              => 'overdue_file',
        'cancellation-process' => 'cancellation_process_file',
        'paid-receipts'        => 'paid_receipts_file',
        'cancelled-receipts'   => 'cancelled_receipts_file',
    ];

    /**
     * Assign name-unmatched uploads to their slot by reading the file itself.
     *
     * Only fills EMPTY slots — a file the browser matched by name keeps
     * precedence, so nothing about the existing path changes.
     *
     * @param  \Illuminate\Http\UploadedFile[]  $uploads
     * @param  array<string,\Illuminate\Http\UploadedFile>  $rvsFiles  filled in place
     * @return string[] names of files that could not be identified at all
     */
    private function routeUnclassifiedFiles(array $uploads, array &$rvsFiles): array
    {
        $detector = app(RvsFileDetector::class);
        $stillUnknown = [];

        foreach ($uploads as $file) {
            // Needs a real extension for PhpSpreadsheet to pick a reader.
            $ext = $file->getClientOriginalExtension() ?: ($file->guessExtension() ?: 'xls');
            $stored = $file->storeAs('rvs-detect-tmp', uniqid('det_', true) . '.' . $ext);

            try {
                $match = $detector->detect(Storage::path($stored));
            } finally {
                Storage::delete($stored);
            }

            $field = $match ? (self::RVS_FIELD_BY_REPORT[$match['key']] ?? null) : null;

            if (! $field) {
                $stillUnknown[] = $file->getClientOriginalName();
                continue;
            }

            if (isset($rvsFiles[$field])) {
                Log::info("Unclassified file matched {$match['key']} but {$field} was already filled; keeping the named file.");
                continue;
            }

            Log::info("Routed unclassified file to {$field} by content", ['name' => $file->getClientOriginalName()]);
            $rvsFiles[$field] = $file;
        }

        return $stillUnknown;
    }

    /**
     * Rewrite the dashboard mirror from the Excel reports in this request.
     *
     * The PDF extract is deliberately not a source: it is a current-account
     * statement between RVS and L&F, and carries none of what the dashboard
     * needs (no Tomador, NIF, due date, SDD position or total premium). A close
     * done with the PDF alone therefore leaves the mirror untouched rather than
     * emptying it, and says so.
     *
     * @param  array<string,\Illuminate\Http\UploadedFile>  $rvsFiles
     * @return string|null sentence to append to the success message
     */
    private function refreshRvsSnapshot(array $rvsFiles): ?string
    {
        $files = array_values($rvsFiles);

        if (! $files) {
            return 'O quadro de Apólices em Risco não foi atualizado: o Extrato PDF não contém essa '
                . 'informação. Para o atualizar, carregue os relatórios Excel em "Sincronização RVS".';
        }

        try {
            $snapshot = app(RvsSnapshotSync::class);
            $result = $snapshot->fromUploadedFiles($files, RvsSnapshotSync::ORIGIN_COMMISSION, Auth::id());

            if (! $result['imported']) {
                return 'O quadro de Apólices em Risco não foi atualizado: nenhum dos ficheiros '
                    . 'corresponde a um relatório de recibos da Real Vida.';
            }

            return 'Quadro de Apólices em Risco atualizado — ' . $snapshot->summarise($result);
        } catch (\Throwable $e) {
            // Commissions are already generated and committed; the mirror is a
            // read-only view and must never take them down with it.
            Log::error('RVS snapshot refresh from commission close failed: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return 'As comissões foram geradas, mas não foi possível atualizar o quadro de Apólices '
                . 'em Risco. Os dados anteriores do quadro mantêm-se — pode atualizá-lo em '
                . '"Sincronização RVS".';
        }
    }

    public function generateCommissionForUser(Request $request) {
        $this->assertCanGenerateCommissions();

        $validated = $request->validate([
            'month' => 'required|integer',
            'year' => 'required|integer',
            'user_id' => 'required|integer|exists:users,id',
        ]);

        // LF-100421 — um mês pago nunca é regenerado. Mês inteiro, não só este
        // utilizador: é a mesma regra da geração em massa.
        try {
            CommissionMonthLock::assertUnlocked((int) $request->input('year'), (int) $request->input('month'), ['entry' => 'api:generate-commission', 'user_id' => Auth::id(), 'target_user' => $request->input('user_id')]);
        } catch (CommissionMonthPaidException $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage(), 'message' => $e->getMessage()], 422);
        }

        // Refuse to overwrite a published month. Matches the bulk endpoint.
        if (GeneralSetting::isCommissionMonthPublished((int) $request->input('year'), (int) $request->input('month'))) {
            Log::warning("Refused single-user regenerate on published month", ['year' => $request->input('year'), 'month' => $request->input('month'), 'user_id' => Auth::id(), 'target_user' => $request->input('user_id')]);
            return response()->json([
                'success' => false,
                'error'   => 'Não é possível regenerar comissões já publicadas. Despublique o mês primeiro.',
                'message' => 'Não é possível regenerar comissões já publicadas. Despublique o mês primeiro.',
            ], 422);
        }

        $user = User::where('id', $request->input('user_id'))->first();
        if (!$user) {
            return response()->json([
                'success' => false,
                'error' => 'Invalid user provided',
            ], 500);
        }
        // LF-1393 — com «recebe comissões» desligado nesse mês gera-se sem
        // pagamento (só a dívida de cancelados), e diz-se.
        $payoutOff = ! PayFlags::receivesCommissions($user, (int) $request->input('year'), (int) $request->input('month'));

        try {
            $this->commission_generator->generateCommission($user, $request->month, $request->year);
            return response()->json([
                'success' => true,
                'payout_off' => $payoutOff,
                'message' => $payoutOff
                    ? "{$user->name} não recebe comissões em {$request->input('month')}/{$request->input('year')} («recebe comissões» desligado na ficha): sem pagamento, só a dívida de cancelados."
                    : "Comissão gerada com sucesso para {$user->name}",
            ]);
        } catch (CommissionMonthPaidException $e) {
            // O mês fechou entre a guarda de cima e a gravação.
            return response()->json(['success' => false, 'error' => $e->getMessage(), 'message' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            Log::error("Error generating commission for user {$user->id}: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'error' => 'Erro ao gerar comissão. Verifique os logs para mais detalhes.',
            ], 500);
        }
    }

    public function verifyWalletUnlock(Request $request) {

        $validated = $request->validate([
            'month' => 'required|integer',
            'year' => 'required|integer',
            'user_id' => 'required|integer|exists:users,id',
        ]);

        $user = User::where('id', $request->input('user_id'))->first();
        if (!$user) {
            return response()->json([
                'success' => false,
                'error' => 'Invalid user provided',
            ], 500);
        }
        $result = $this->wallet_unlock_verifier->verifyWalletUnlock($user, $request->month, $request->year);
        return response()->json([
            'success' => true,
            'wallet_unlocked' => $result['initialUnlockStatus'] ?? false,
        ]);
    }

    public function getCommissionPolicies(Request $request)
    {
        $user = Auth::user();
        
        if (!$user) {
            return response()->json([
                'success' => false,
                'error' => 'User not authenticated',
            ], 401);
        }
        
        $query = CommissionPolicy::with(['commission.commissionStatus', 'user'])
            ->where('user_id', $user->id);

        if ($request->has('status') && $request->status !== '') {
            $status = $request->status;
            
            $commissionStatus = CommissionStatus::where('slug', $status)->first();
            if ($commissionStatus) {
                $query->whereHas('commission', function ($q) use ($commissionStatus) {
                    $q->where('commission_status_id', $commissionStatus->id);
                });
            }
        }

        if ($request->has('policy_number') && $request->policy_number !== '') {
            $escaped = str_replace(['%', '_'], ['\%', '\_'], $request->policy_number);
            $query->where('policy_number', 'like', '%' . $escaped . '%');
        }

        $page = $request->get('page', 1);
        $limit = min(max((int) $request->get('limit', 10), 1), 100);
        $offset = ($page - 1) * $limit;

        $total = $query->count();
        $commissionPolicies = $query->offset($offset)
            ->limit($limit)
            ->orderBy('created_at', 'desc')
            ->get();

        $transformedData = $commissionPolicies->map(function ($policy) {
            return [
                'id' => $policy->id,
                'commission_id' => $policy->commission_id,
                'status' => $policy->commission->commissionStatus->slug ?? 'pending-receipt',
                'type' => $this->mapTypeToFrontend($policy->type),
                'policy_number' => $policy->policy_number,
                'start_date' => $policy->start_date,
                'cancel_date' => $policy->cancel_date,
                'nif' => $policy->nif,
                'insurance_type' => $policy->insurance_type,
                'payment_splitting' => $policy->payment_splitting,
                'total_api' => (float) $policy->total_api,
                'total_commission' => (float) $policy->total_commission,
                'charged_base_ammount' => (float) $policy->charged_base_ammount,
                'base_api' => (float) $policy->base_api,
                'base_rate' => (float) $policy->base_rate,
                'base_commission' => (float) $policy->base_commission,
                'charged_complementary_ammount' => (float) $policy->charged_complementary_ammount,
                'complementary_api' => (float) $policy->complementary_api,
                'complementary_rate' => (float) $policy->complementary_rate,
                'complementary_commission' => (float) $policy->complementary_commission,
                'months_paid' => $policy->months_paid,
                'user_id' => $policy->user_id,
                'created_at' => $policy->created_at,
                'updated_at' => $policy->updated_at,
            ];
        });

        return response()->json([
            'data' => $transformedData,
            'pagination' => [
                'total' => $total,
                'totalPages' => ceil($total / $limit),
                'currentPage' => (int) $page,
                'limit' => (int) $limit
            ]
        ]);
    }

    public function getCommissionSummary(Request $request, $commissionId)
    {
        $user = Auth::guard('web')->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'error' => 'User not authenticated',
            ], 401);
        }

        $user_role = $user->getRoleNames()->first();

        // Check if this is a mock commission (for Trainee users)
        if (is_string($commissionId) && str_starts_with($commissionId, 'mock_commission_') && MockModeService::isMockModeEnabled() && $user_role == 'Trainee') {
            // Parse mock commission ID to get year and month
            $parts = explode('_', $commissionId);
            $year = (int)($parts[2] ?? now()->year);
            $month = (int)($parts[3] ?? now()->month);
            
            // Get mock receipt if exists
            $mockReceipt = MockModeService::getMockCommissionReceipt($commissionId);
            
            // Return mock commission summary
            return response()->json([
                'id' => $commissionId,
                'month' => $month,
                'year' => $year,
                'user_id' => $user->id,
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'wallet_value' => 0,
                    'agent_code' => $user->agent_code,
                    'role' => $user->getRoleNames()->first(),
                ],
                'status' => $mockReceipt ? 'pending-payment' : 'pending-receipt',
                'total_api' => 15000.00,
                'gross_commission' => 1200.00,
                'retention_fund' => 120.00,
                'net_amount' => 1080.00,
                'commission_refund_total' => 0.00,
                'total_charged' => 15000.00,
                'insurance_totals' => [
                    'P' => [
                        'active_api' => 15000.00,
                        'active_charged' => 15000.00,
                        'commission_receivable' => 1200.00,
                        'bonus_receivable' => 0.00,
                        'cancelled_api' => 0.00,
                        'cancelled_charged' => 0.00,
                        'commission_refund' => 0.00,
                        'bonus_refund' => 0.00,
                    ],
                ],
                'policies' => [
                    [
                        'id' => 'mock_policy_1',
                        'status' => 'pending-receipt',
                        'type' => 'Exclusivo',
                        'policy_number' => 'MOCK-2025-001',
                        'start_date' => Carbon::create($year, $month, 1)->format('Y-m-d'),
                        'cancel_date' => null,
                        'nif' => '123456789',
                        'insurance_type' => 'Seguro de Vida',
                        'payment_splitting' => null,
                        'total_api' => 15000.00,
                        'total_commission' => 1200.00,
                        'charged_base_ammount' => 15000.00,
                        'base_api' => 15000.00,
                        'base_rate' => 8.0,
                        'base_commission' => 1200.00,
                        'charged_complementary_ammount' => 0.00,
                        'complementary_api' => 0.00,
                        'complementary_rate' => 0.00,
                        'complementary_commission' => 0.00,
                        'months_paid' => 1,
                        'policy_creator' => null,
                    ],
                ],
                'has_receipt' => $mockReceipt !== null,
                'receipt_file_name' => $mockReceipt['file_name'] ?? null,
                'created_at' => Carbon::create($year, $month, 1)->toDateTimeString(),
                'updated_at' => now()->toDateTimeString(),
                'is_mock' => true,
            ]);
        }

        // Check if this is a calculated commission (for CEO debug)
        if (is_string($commissionId) && str_starts_with($commissionId, 'calculated_')) {
            // Only CEO can view calculated commissions
            if (!$user->hasRole('CEO')) {
                return response()->json([
                    'success' => false,
                    'error' => 'Não tem permissão para esta ação.',
                ], 403);
            }

            // Parse calculated commission ID: calculated_{userId}_{year}_{month}
            $parts = explode('_', $commissionId);
            $targetUserId = (int)($parts[1] ?? 0);
            $year = (int)($parts[2] ?? now()->year);
            $month = (int)($parts[3] ?? now()->month);

            if (!$targetUserId) {
                return response()->json([
                    'success' => false,
                    'error' => 'Invalid commission ID',
                ], 400);
            }

            $targetUser = \App\Models\User::find($targetUserId);
            if (!$targetUser) {
                return response()->json([
                    'success' => false,
                    'error' => 'User not found',
                ], 404);
            }

            // Calculate commission on-the-fly
            try {
                $role = $targetUser->getRoleNames()->first();
                $commissionClasses = \App\Services\Commissions\GenericCommissionMethods::getCommissionClasses();

                if (!isset($commissionClasses[$role])) {
                    return response()->json([
                        'success' => false,
                        'error' => 'No commission calculator for this role',
                    ], 400);
                }

                $commissionCalculator = new $commissionClasses[$role]($targetUser, $month, $year);
                $currentDate = Carbon::now();
                $commissionSummary = $commissionCalculator->calculate($targetUser, $currentDate);

                // Transform CommissionSummary to match database format
                $personalTotals = $commissionSummary->getPersonal();
                $teamTotals = $commissionSummary->getTeam();
                $personalWalletTotals = $commissionSummary->getPersonalWallet();
                $teamWalletTotals = $commissionSummary->getTeamWallet();

                // Build insurance totals
                $insuranceTotals = [];
                if (!$personalTotals->isEmpty()) {
                    $insuranceTotals['P'] = [
                        'active_api' => (float) $personalTotals->active_api,
                        'active_charged' => (float) $personalTotals->active_charged,
                        'commission_receivable' => (float) $personalTotals->commission_receivable,
                        'bonus_receivable' => (float) $personalTotals->bonus_receivable,
                        'cancelled_api' => (float) $personalTotals->cancelled_api,
                        'cancelled_charged' => (float) $personalTotals->cancelled_charged,
                        'commission_refund' => (float) $personalTotals->commission_refund,
                        'bonus_refund' => (float) $personalTotals->bonus_refund,
                    ];
                }
                if (!$teamTotals->isEmpty()) {
                    $insuranceTotals['T'] = [
                        'active_api' => (float) $teamTotals->active_api,
                        'active_charged' => (float) $teamTotals->active_charged,
                        'commission_receivable' => (float) $teamTotals->commission_receivable,
                        'bonus_receivable' => (float) $teamTotals->bonus_receivable,
                        'cancelled_api' => (float) $teamTotals->cancelled_api,
                        'cancelled_charged' => (float) $teamTotals->cancelled_charged,
                        'commission_refund' => (float) $teamTotals->commission_refund,
                        'bonus_refund' => (float) $teamTotals->bonus_refund,
                    ];
                }

                // Transform policies
                $policies = collect();
                foreach (['P' => $personalTotals, 'T' => $teamTotals, 'WP' => $personalWalletTotals, 'WT' => $teamWalletTotals] as $type => $totals) {
                    foreach ($totals->getActivePolicies() as $policyData) {
                        $policyModel = $policyData['policy'] ?? null;
                        if (!$policyModel) continue;
                        
                        $policies->push([
                            'id' => 'calc_' . $type . '_' . $policyModel->id,
                            'status' => 'A',
                            'type' => $this->mapTypeToFrontend($type),
                            'policy_number' => $policyModel->number ?? '',
                            'start_date' => $policyModel->start_date ?? null,
                            'cancel_date' => null,
                            'nif' => array_key_exists('nif', $policyData) ? $policyData['nif'] : ($policyModel->taxpayer_number ?? ''),
                            'insurance_type' => $policyModel->insuranceType->acronym ?? ($policyModel->insuranceType->name ?? ''),
                            'payment_splitting' => $policyModel->paymentSplitting->name ?? 'N/A',
                            'total_api' => (float) ($policyData['total_api'] ?? 0),
                            'total_commission' => (float) ($policyData['total_commission'] ?? 0),
                            'charged_base_ammount' => (float) ($policyData['charged_base_ammount'] ?? 0),
                            'base_api' => (float) ($policyData['base_api'] ?? 0),
                            'base_rate' => (float) ($policyData['base_rate'] ?? 0),
                            'base_commission' => (float) ($policyData['base_commission'] ?? 0),
                            'charged_complementary_ammount' => (float) ($policyData['charged_complementary_ammount'] ?? 0),
                            'complementary_api' => (float) ($policyData['complementary_api'] ?? 0),
                            'complementary_rate' => (float) ($policyData['complementary_rate'] ?? 0),
                            'complementary_commission' => (float) ($policyData['complementary_commission'] ?? 0),
                            'months_paid' => (int) ($policyData['months_paid'] ?? 0),
                            'policy_creator' => null,
                        ]);
                    }
                    foreach ($totals->getCancelledPolicies() as $policyData) {
                        $policyModel = $policyData['policy'] ?? null;
                        if (!$policyModel) continue;
                        
                        $policies->push([
                            'id' => 'calc_' . $type . '_' . $policyModel->id,
                            'status' => 'C',
                            'type' => $this->mapTypeToFrontend($type),
                            'policy_number' => $policyModel->number ?? '',
                            'start_date' => $policyModel->start_date ?? null,
                            'cancel_date' => $policyModel->cancel_date ?? null,
                            'nif' => array_key_exists('nif', $policyData) ? $policyData['nif'] : ($policyModel->taxpayer_number ?? ''),
                            'insurance_type' => $policyModel->insuranceType->acronym ?? ($policyModel->insuranceType->name ?? ''),
                            'payment_splitting' => $policyModel->paymentSplitting->name ?? 'N/A',
                            'total_api' => (float) ($policyData['total_api'] ?? 0),
                            'total_commission' => (float) ($policyData['total_commission'] ?? 0),
                            'charged_base_ammount' => (float) ($policyData['charged_base_ammount'] ?? 0),
                            'base_api' => (float) ($policyData['base_api'] ?? 0),
                            'base_rate' => (float) ($policyData['base_rate'] ?? 0),
                            'base_commission' => (float) ($policyData['base_commission'] ?? 0),
                            'charged_complementary_ammount' => (float) ($policyData['charged_complementary_ammount'] ?? 0),
                            'complementary_api' => (float) ($policyData['complementary_api'] ?? 0),
                            'complementary_rate' => (float) ($policyData['complementary_rate'] ?? 0),
                            'complementary_commission' => (float) ($policyData['complementary_commission'] ?? 0),
                            'months_paid' => (int) ($policyData['months_paid'] ?? 0),
                            'policy_creator' => null,
                        ]);
                    }
                }

                // Calculate active-only gross (matching PDF logic)
                $personalFunding = $commissionSummary->getPersonalFunding();
                $teamFunding = $commissionSummary->getTeamFunding();
                $activeOnlyGross = round(
                    $policies->where('status', 'A')->sum('total_commission')
                    + $personalFunding->commission_receivable
                    + $teamFunding->commission_receivable
                    + $personalFunding->royal_receivable
                    + $teamFunding->royal_receivable
                    + ($personalTotals->bonus_receivable ?? 0)
                    + ($teamTotals->bonus_receivable ?? 0),
                    2
                );

                return response()->json([
                    'id' => $commissionId,
                    'month' => $month,
                    'year' => $year,
                    'user_id' => $targetUser->id,
                    'user' => [
                        'id' => $targetUser->id,
                        'name' => $targetUser->name,
                        'email' => $targetUser->email,
                        'wallet_value' => $this->getUserWalletValue($targetUser),
                        'agent_code' => $targetUser->agent_code,
                        'role' => $targetUser->getRoleNames()->first(),
                    ],
                    'status' => 'pending-receipt',
                    'total_api' => (float) $commissionSummary->total_api,
                    'gross_commission' => $activeOnlyGross,
                    'retention_fund' => (float) $commissionSummary->retention_fund,
                    'net_amount' => (float) $commissionSummary->net_amount,
                    'commission_refund_total' => (float) $commissionSummary->commission_refund_total,
                    'total_charged' => (float) $commissionSummary->total_charged,
                    'insurance_totals' => $insuranceTotals,
                    'policies' => $policies->values()->toArray(),
                    'has_receipt' => false,
                    'receipt_file_name' => null,
                    'created_at' => Carbon::create($year, $month, 1)->toDateTimeString(),
                    'updated_at' => now()->toDateTimeString(),
                    'is_calculated' => true,
                ]);
            } catch (\Exception $e) {
                Log::error("Error calculating commission summary: " . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
                return response()->json([
                    'success' => false,
                    'error' => 'Erro ao calcular o resumo da comissão. Verifique os logs para mais detalhes.',
                ], 500);
            }
        }

        // A Trainee is always in mock mode (MockModeService::isMockModeEnabled()
        // is just hasRole('Trainee')), so anything that is not a mock_commission_*
        // id would fall into the fail-safe below and throw — turning the "Recibo"
        // modal into a 500 instead of an error message. Answer with the same 404
        // the endpoint already uses for a commission the caller cannot see.
        if (MockModeService::isMockModeEnabled()) {
            return response()->json([
                'success' => false,
                'error' => 'Esta comissão não está disponível no modo de formação.',
            ], 404);
        }

        // Fail-safe: Ensure we're NOT in mock mode before database operations
        MockModeService::ensureNotMockMode();

        // Build query - financial users can view any commission, others only their own
        $query = \App\Models\Commission::with([
            'commissionInsuranceTotals',
            'commissionFundingTotals',
            'commissionFundings',
            'commissionTeamOverrides',
            'policies',
            'commissionStatus',
            'receipt.document',
            'user',
            'adjustments.createdByUser',
        ]);

        // Financial/CEO users can view any commission, others only their own
        if (!$user->hasAnyRole(['FinancialDirector', 'CEO'])) {
            $query->where('user_id', $user->id);
        }

        $commission = $query->find($commissionId);

        if (!$commission) {
            return response()->json([
                'success' => false,
                'error' => 'Commission not found',
            ], 404);
        }

        // Block direct access for non-privileged users if the month is not published yet
        if (!$user->hasAnyRole(['FinancialDirector', 'CEO'])) {
            if (!GeneralSetting::isCommissionMonthPublished((int) $commission->year, (int) $commission->month)) {
                return response()->json([
                    'success' => false,
                    'error' => 'Esta comissão ainda não foi publicada.',
                ], 404);
            }
        }

        // Transform insurance totals
        $insuranceTotals = $commission->commissionInsuranceTotals->mapWithKeys(function ($total) {
            return [$total->type => [
                'active_api' => (float) $total->active_api,
                'active_charged' => (float) $total->active_charged,
                'commission_receivable' => (float) $total->commission_receivable,
                'bonus_receivable' => (float) $total->bonus_receivable,
                'cancelled_api' => (float) $total->cancelled_api,
                'cancelled_charged' => (float) $total->cancelled_charged,
                'commission_refund' => (float) $total->commission_refund,
                'bonus_refund' => (float) $total->bonus_refund,
            ]];
        });

        // Batch-load original policies to resolve creators without N+1 queries
        $policyNumbers = $commission->policies->pluck('policy_number')->filter()->unique()->values();
        $originalPoliciesMap = \App\Models\Policy::with('user')
            ->whereIn('number', $policyNumbers)
            ->get()
            ->keyBy('number');

        $policiesCount = $commission->policies->count();
        Log::info("Commission {$commissionId}: Found {$policiesCount} policies for user {$user->id}");

        $policies = $commission->policies->map(function ($policy) use ($user, $originalPoliciesMap) {
            $originalPolicy = $originalPoliciesMap->get($policy->policy_number);
            $policyCreator = null;

            if ($originalPolicy && $originalPolicy->user_id != $user->id) {
                $policyCreator = [
                    'id' => $originalPolicy->user_id,
                    'name' => $originalPolicy->user->name ?? null,
                ];
            }

            return [
                'id' => $policy->id,
                'status' => $policy->status,
                'type' => $this->mapTypeToFrontend($policy->type),
                'policy_number' => $policy->policy_number,
                'start_date' => $policy->start_date,
                'cancel_date' => $policy->cancel_date,
                'nif' => $policy->nif,
                'insurance_type' => $policy->insurance_type,
                'payment_splitting' => $policy->payment_splitting,
                'total_api' => (float) $policy->total_api,
                'total_commission' => (float) $policy->total_commission,
                'charged_base_ammount' => (float) $policy->charged_base_ammount,
                'base_api' => (float) $policy->base_api,
                'base_rate' => (float) $policy->base_rate,
                'base_commission' => (float) $policy->base_commission,
                'charged_complementary_ammount' => (float) $policy->charged_complementary_ammount,
                'complementary_api' => (float) $policy->complementary_api,
                'complementary_rate' => (float) $policy->complementary_rate,
                'complementary_commission' => (float) $policy->complementary_commission,
                'months_paid' => $policy->months_paid,
                'policy_creator' => $policyCreator,
                'excluded_at' => $policy->excluded_at,
                'excluded_by' => $policy->excluded_by,
                'exclusion_reason' => $policy->exclusion_reason,
            ];
        });
        
        Log::info("Commission {$commissionId}: Returning " . $policies->count() . " transformed policies");

        // Ensure policies is always an array (even if empty)
        $policiesArray = $policies->values()->toArray();
        
        Log::info("Commission {$commissionId}: Returning response with " . count($policiesArray) . " policies");
        
        $commissionUserId = $commission->user_id;
        $debtBalance = CancellationDebtBalance::latestBalanceFor($commissionUserId);
        // Accumulated retention fund = historical opening (imported from Liliana's
        // Saldos dos Canselados workbook) + sum of retained amounts on all commissions.
        $openingRetention = (float) ($commission->user?->opening_retention_fund ?? 0);
        $retentionFundTotal = $openingRetention + (float) Commission::where('user_id', $commissionUserId)->sum('retention_fund');

        // Exclusion impact is reported as informational only.
        // IMPORTANT: CommissionToDBConverter::saveToDatabase already applies the
        // exclusion adjustment to the stored gross_commission / retention_fund /
        // net_amount / commission_refund_total at regeneration time, so we just
        // trust the stored values here. Re-applying the adjustment here (as the
        // old code did) caused double-adjustment for João Marques and Luís Bicho.
        $excludedActiveCommission = (float) $commission->policies->where('excluded_at', '!=', null)
            ->where('status', 'A')->sum('total_commission');
        $excludedCancelledCommission = (float) $commission->policies->where('excluded_at', '!=', null)
            ->where('status', 'C')->sum('total_commission');
        $exclusionsAdjustment = -$excludedActiveCommission + $excludedCancelledCommission;

        $adjustedGross = $commission->getActiveOnlyGrossCommission();
        $adjustedRefundTotal = (float) $commission->commission_refund_total;
        $adjustedRetention = (float) $commission->retention_fund;
        // Trust the stored net_amount (the calculator already netted gross of
        // refund / wallet_refund / bonus_refund). Recomputing here from the
        // active-only gross drifted by 0.02€ from rounding twice. Adjustments
        // ride on top.
        $adjustedNet = (float) $commission->net_amount + (float) $commission->adjustments->sum('amount');

        return response()->json([
            'id' => $commission->id,
            'month' => $commission->month,
            'year' => $commission->year,
            'user_id' => $commission->user_id,
            'user' => $commission->user ? [
                'id' => $commission->user->id,
                'name' => $commission->user->name,
                'email' => $commission->user->email,
                'wallet_value' => $this->getUserWalletValue($commission->user),
                'agent_code' => $commission->user->agent_code,
                'role' => $commission->user->getRoleNames()->first(),
            ] : null,
            'status' => $commission->commissionStatus->slug ?? 'pending-receipt',
            'total_api' => (float) $commission->total_api,
            'gross_commission' => (float) $adjustedGross,
            'retention_fund' => (float) $adjustedRetention,
            'net_amount' => (float) $adjustedNet,
            'commission_refund_total' => (float) $adjustedRefundTotal,
            'total_charged' => (float) $commission->total_charged,
            // LF-100574: a line was excluded/restored after the last generation;
            // the stored net only follows at the next «Gerar comissões».
            'exclusions_pending' => $commission->hasExclusionChangesSinceGeneration(),
            // A closed month (receipt uploaded or paid, LF-100421) is never
            // generated again: the notice must not tell anyone to do so.
            'month_locked' => CommissionMonthLock::isLocked((int) $commission->year, (int) $commission->month),
            'cancellation_debt_created' => (float) ($commission->cancellation_debt_created ?? 0),
            'cancellation_debt_deducted' => (float) ($commission->cancellation_debt_deducted ?? 0),
            'debt_balance' => round((float) $debtBalance, 2),
            'retention_fund_total' => round((float) $retentionFundTotal, 2),
            'retention_fund_cap' => round((float) \App\Models\CommissionSetting::getRetentionFundCap(), 2),
            'retention_fund_remaining' => round(max(0, (float) \App\Models\CommissionSetting::getRetentionFundCap() - (float) $retentionFundTotal), 2),
            'exclusions_adjustment' => round((float) $exclusionsAdjustment, 2),
            'insurance_totals' => $insuranceTotals,
            'policies' => $policiesArray,
            'fundings' => $commission->commissionFundings->map(fn($f) => [
                'type' => $this->mapTypeToFrontend($f->type),
                'number' => $f->number,
                'deed_date' => $f->deed_date,
                'deed_amount' => (float) $f->deed_amount,
                'commission_rate' => (float) $f->commission_rate,
                'commission' => (float) $f->commission,
            ])->toArray(),
            'team_overrides' => $commission->commissionTeamOverrides->map(fn($o) => [
                'member_name'     => $o->member_name,
                'member_role'     => $o->member_role,
                'base_amount'     => (float) $o->base_amount,
                'override_rate'   => (float) $o->override_rate,
                'override_amount' => (float) $o->override_amount,
            ])->toArray(),
            'funding_totals' => $commission->commissionFundingTotals->mapWithKeys(function ($total) {
                return [$this->mapTypeToFrontend($total->type) => [
                    'total_deed_amount' => (float) $total->total_deed_amount,
                    'commission_receivable' => (float) $total->commission_receivable,
                    'royal_receivable' => (float) $total->royal_receivable,
                ]];
            })->toArray(),
            'adjustments' => $commission->adjustments->map(fn($a) => [
                'id' => $a->id,
                'description' => $a->description,
                'amount' => (float) $a->amount,
                'category' => $a->category,
                'created_by' => $a->createdByUser?->name ?? 'N/A',
                'created_at' => $a->created_at?->format('d/m/Y H:i'),
            ])->toArray(),
            'adjustments_total' => (float) $commission->adjustments->sum('amount'),
            'has_receipt' => $commission->hasReceipt(),
            'receipt_file_name' => $commission->receipt->file_name ?? null,
            'published' => GeneralSetting::isCommissionMonthPublished((int) $commission->year, (int) $commission->month),
            'created_at' => $commission->created_at,
            'updated_at' => $commission->updated_at,
        ]);
    }

    // --- Commission Adjustments CRUD ---

    public function addAdjustment(Request $request, $commissionId)
    {
        $user = Auth::user();
        if (!$user->hasAnyRole(['CEO', 'FinancialDirector'])) {
            return response()->json(['error' => 'Apenas CEO e Diretor Financeiro podem adicionar ajustes.'], 403);
        }

        $commission = Commission::findOrFail($commissionId);
        if ($commission->commissionStatus?->slug === 'paid') {
            return response()->json(['error' => 'Não é possível ajustar comissões já pagas.'], 400);
        }

        $request->validate([
            'description' => 'required|string|max:255',
            'amount' => 'required|numeric',
            'category' => 'nullable|in:correction,bonus,penalty,other',
        ]);

        $adjustment = CommissionAdjustment::create([
            'commission_id' => $commissionId,
            'description' => $request->description,
            'amount' => $request->amount,
            'category' => $request->category ?? 'other',
            'created_by' => $user->id,
        ]);

        return response()->json($adjustment, 201);
    }

    public function updateAdjustment(Request $request, $commissionId, $adjustmentId)
    {
        $user = Auth::user();
        if (!$user->hasAnyRole(['CEO', 'FinancialDirector'])) {
            return response()->json(['error' => 'Sem permissão.'], 403);
        }

        $adjustment = CommissionAdjustment::where('commission_id', $commissionId)->findOrFail($adjustmentId);
        $commission = Commission::findOrFail($commissionId);
        if ($commission->commissionStatus?->slug === 'paid') {
            return response()->json(['error' => 'Não é possível ajustar comissões já pagas.'], 400);
        }

        $request->validate([
            'description' => 'sometimes|string|max:255',
            'amount' => 'sometimes|numeric',
            'category' => 'sometimes|in:correction,bonus,penalty,other',
        ]);

        $adjustment->update(array_merge(
            $request->only(['description', 'amount', 'category']),
            ['updated_by' => $user->id]
        ));

        return response()->json($adjustment);
    }

    public function deleteAdjustment($commissionId, $adjustmentId)
    {
        $user = Auth::user();
        if (!$user->hasAnyRole(['CEO', 'FinancialDirector'])) {
            return response()->json(['error' => 'Sem permissão.'], 403);
        }

        $commission = Commission::findOrFail($commissionId);
        if ($commission->commissionStatus?->slug === 'paid') {
            return response()->json(['error' => 'Não é possível ajustar comissões já pagas.'], 400);
        }

        $adjustment = CommissionAdjustment::where('commission_id', $commissionId)->findOrFail($adjustmentId);
        $adjustment->delete();

        return response()->json(['success' => true]);
    }

    // --- Commission Policy Soft-Delete (CEO/FD only) ---

    public function excludeCommissionPolicy(Request $request, $commissionPolicyId)
    {
        $user = Auth::user();
        if (!$user->hasAnyRole(['CEO', 'FinancialDirector'])) {
            return response()->json(['error' => 'Sem permissão.'], 403);
        }

        // LF-100434 — o mês fechado do LF-100421 (pago, por pagar ou com
        // recibo, de QUALQUER comissão do mês), não só o estado desta comissão.
        $policy = CommissionPolicy::with('commission')->findOrFail($commissionPolicyId);
        if (CommissionMonthLock::isCommissionPolicyLocked($policy)) {
            return response()->json(['error' => 'Não é possível excluir linhas de um mês de comissões já pago ou com recibos carregados.'], 400);
        }

        $request->validate(['reason' => 'nullable|string|max:255']);

        $policy->excluded_at = now();
        $policy->excluded_by = $user->id;
        $policy->exclusion_reason = $request->input('reason');
        $policy->save();

        Log::info("CommissionPolicy {$policy->id} excluded by user {$user->id}");

        return response()->json(['success' => true, 'policy' => $policy]);
    }

    public function restoreCommissionPolicy($commissionPolicyId)
    {
        $user = Auth::user();
        if (!$user->hasAnyRole(['CEO', 'FinancialDirector'])) {
            return response()->json(['error' => 'Sem permissão.'], 403);
        }

        // LF-100434 — o mês fechado do LF-100421 (pago, por pagar ou com
        // recibo, de QUALQUER comissão do mês), não só o estado desta comissão.
        $policy = CommissionPolicy::with('commission')->findOrFail($commissionPolicyId);
        if (CommissionMonthLock::isCommissionPolicyLocked($policy)) {
            return response()->json(['error' => 'Não é possível restaurar linhas de um mês de comissões já pago ou com recibos carregados.'], 400);
        }

        // LF-100574: a line that was already excluded when the commission was
        // generated is out of the stored totals; restoring it leaves them stale
        // until the next generation. Undoing an exclusion made after the
        // generation changes nothing stored, so it is not marked.
        $excludedAtGeneration = $policy->commission?->wasExcludedAtGeneration($policy) ?? false;

        DB::transaction(function () use ($policy, $excludedAtGeneration) {
            $policy->excluded_at = null;
            $policy->excluded_by = null;
            $policy->exclusion_reason = null;
            $policy->save();

            if ($excludedAtGeneration) {
                // Query update: the commission's own updated_at must not move,
                // no amount was recalculated.
                Commission::whereKey($policy->commission_id)->toBase()->update(['exclusions_restored_at' => now()]);
            }
        });

        Log::info("CommissionPolicy {$policy->id} restored by user {$user->id}");

        return response()->json(['success' => true, 'policy' => $policy]);
    }


    // --- Commission Month Publishing (CEO/FD only) ---

    public function listCommissionMonths()
    {
        $user = Auth::user();
        if (!$user->hasAnyRole(['CEO', 'FinancialDirector'])) {
            return response()->json(['error' => 'Sem permissão.'], 403);
        }

        // Group existing commissions by year/month with counts and totals
        $months = Commission::selectRaw('year, month, COUNT(*) as total, SUM(net_amount) as net_total')
            ->groupBy('year', 'month')
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->get();

        $result = $months->map(function ($row) {
            return [
                'year' => (int) $row->year,
                'month' => (int) $row->month,
                'total' => (int) $row->total,
                'net_total' => (float) $row->net_total,
                'published' => GeneralSetting::isCommissionMonthPublished((int) $row->year, (int) $row->month),
            ];
        });

        return response()->json(['months' => $result]);
    }

    public function listCommissionsForMonth(Request $request)
    {
        $user = Auth::user();
        if (!$user->hasAnyRole(['CEO', 'FinancialDirector'])) {
            return response()->json(['error' => 'Sem permissão.'], 403);
        }

        $year = (int) $request->input('year');
        $month = (int) $request->input('month');

        $commissions = Commission::with(['user.roles', 'policies', 'commissionFundings', 'commissionFundingTotals', 'commissionInsuranceTotals', 'commissionTeamOverrides', 'adjustments'])
            ->where('year', $year)
            ->where('month', $month)
            ->orderByDesc('net_amount')
            ->get()
            ->map(function ($c) {
                return [
                    'id' => $c->id,
                    'user_id' => $c->user_id,
                    'user_name' => $c->user?->name ?? 'N/A',
                    'user_role' => $c->user?->getRoleNames()->first() ?? 'N/A',
                    // Trust stored net_amount + add adjustments. See note in
                    // getCommissionSummary().
                    'net_amount' => (float) $c->net_amount + (float) $c->adjustments->sum('amount'),
                    'gross_commission' => $c->getActiveOnlyGrossCommission(),
                    'retention_fund' => (float) $c->retention_fund,
                    'commission_refund_total' => (float) $c->commission_refund_total,
                    'total_api' => (float) $c->total_api,
                ];
            });

        return response()->json(['commissions' => $commissions]);
    }

    public function toggleCommissionMonthPublish(Request $request, $year, $month)
    {
        $user = Auth::user();
        if (!$user->hasAnyRole(['CEO', 'FinancialDirector'])) {
            return response()->json(['error' => 'Sem permissão.'], 403);
        }

        $year = (int) $year;
        $month = (int) $month;

        if (GeneralSetting::isCommissionMonthPublished($year, $month)) {
            GeneralSetting::unpublishCommissionMonth($year, $month);
            $published = false;
        } else {
            GeneralSetting::publishCommissionMonth($year, $month);
            $published = true;
        }

        Log::info("Commission month {$year}/{$month} " . ($published ? 'published' : 'unpublished') . " by user {$user->id}");

        // Send notifications only when publishing (not when unpublishing)
        if ($published) {
            $commissions = Commission::where('year', $year)
                ->where('month', $month)
                ->get();

            foreach ($commissions as $commission) {
                try {
                    \App\Services\EmailNotificationService::send('commission_generated', [
                        'commission_id' => $commission->id,
                        'month' => $commission->month,
                        'year' => $commission->year,
                        'total_api' => $commission->total_api,
                        'gross_commission' => $commission->gross_commission,
                        'net_amount' => $commission->net_amount,
                    ], $commission);
                } catch (\Exception $e) {
                    Log::warning('Failed to send commission published notification for commission ' . $commission->id . ': ' . $e->getMessage());
                }
            }

            Log::info("Sent commission published notifications for {$commissions->count()} commissions ({$year}/{$month})");
        }

        return response()->json(['success' => true, 'year' => $year, 'month' => $month, 'published' => $published]);
    }

    private function mapTypeToFrontend($type)
    {
        switch ($type) {
            case 'P':
                return 'Exclusivo';
            case 'T':
                return 'Ligado';
            case 'WP':
                return 'Personal Wallet';
            case 'WT':
                return 'Team Wallet';
            default:
                return 'Exclusivo';
        }
    }

    private function getUserWalletValue($user)
    {
        if (!$user) {
            return 0;
        }

        $policies = $user->policies()
            ->whereNull('cancel_date')
            ->where('current_payment_status', '!=', 'cancelled')
            ->get();

        return (float) $policies->sum(fn($policy) => $policy->getValorCarteira());
    }

}

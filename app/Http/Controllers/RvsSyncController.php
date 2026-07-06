<?php

namespace App\Http\Controllers;

use App\Models\GeneralSetting;
use App\Models\Policy;
use App\Models\RvsSync;
use App\Services\EmailNotificationService;
use App\Services\Rvs\RvsImportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

/**
 * "Sincronização RVS" — upload RVS files at any time to refresh policy/payment
 * status WITHOUT generating commissions. Shares the importer pipeline with
 * commission generation via RvsImportService.
 */
class RvsSyncController extends Controller
{
    /** Maps the upload form field names to RvsImportService option keys. */
    private const FIELD_MAP = [
        'paid_receipts_file'        => 'paid-receipts',
        'overdue_file'              => 'overdue',
        'in_collection_file'        => 'in-collection',
        'cancellation_process_file' => 'cancellation-process',
        'cancelled_receipts_file'   => 'cancelled-receipts',
        'extract_pdf_file'          => 'extract-pdf',
    ];

    public function index()
    {
        return Inertia::render('Rvs/Sync', [
            'commissionSource' => GeneralSetting::getCommissionSource(),
            'recentSyncs' => RvsSync::with('user:id,name')
                ->latest()
                ->limit(15)
                ->get()
                ->map(fn (RvsSync $s) => [
                    'id' => $s->id,
                    'user_name' => $s->user->name ?? 'N/A',
                    'month' => $s->month,
                    'year' => $s->year,
                    'files' => $s->files,
                    'policies_matched' => $s->policies_matched,
                    'payments_written' => $s->payments_written,
                    'unmatched_count' => $s->unmatched_count,
                    'at_risk_notified' => $s->at_risk_notified,
                    'created_at' => $s->created_at?->toIso8601String(),
                ]),
        ]);
    }

    public function store(Request $request, RvsImportService $importer)
    {
        set_time_limit(300);

        $request->validate([
            'paid_receipts_file'        => 'nullable|mimes:csv,xls,xlsx|max:16384',
            'overdue_file'              => 'nullable|mimes:csv,xls,xlsx|max:16384',
            'in_collection_file'        => 'nullable|mimes:csv,xls,xlsx|max:16384',
            'cancellation_process_file' => 'nullable|mimes:csv,xls,xlsx|max:16384',
            'cancelled_receipts_file'   => 'nullable|mimes:pdf,csv,xls,xlsx|max:16384',
            'extract_pdf_file'          => 'nullable|mimes:pdf|max:16384',
            'month' => 'required|integer|min:1|max:12',
            'year'  => 'required|integer|min:2020|max:2030',
        ]);

        $month = (int) $request->input('month');
        $year  = (int) $request->input('year');

        // Collect uploaded files into the service's option-keyed map. The files
        // are moved to a temp location KEEPING their original extension: the raw
        // upload tmp path (getRealPath()) has no extension, and PhpSpreadsheet /
        // Maatwebsite Excel can't detect a reader type without one ("No ReaderType
        // or WriterType could be detected"). We clean these up in the finally below.
        $files = [];
        $tempPaths = [];
        foreach (self::FIELD_MAP as $field => $optionKey) {
            if (! $request->hasFile($field)) {
                continue;
            }
            $file = $request->file($field);
            $ext = $file->getClientOriginalExtension() ?: ($file->guessExtension() ?: 'xlsx');
            $stored = $file->storeAs('rvs-sync-tmp', uniqid($optionKey . '_', true) . '.' . $ext);
            $files[$optionKey] = \Illuminate\Support\Facades\Storage::path($stored);
            $tempPaths[] = $stored;
        }

        if (empty($files)) {
            return response()->json([
                'success' => false,
                'message' => 'Nenhum ficheiro RVS foi carregado.',
            ], 422);
        }

        try {
            $result = $importer->import($files, $month, $year);
        } catch (\Throwable $e) {
            Log::error('RVS sync failed: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return response()->json([
                'success' => false,
                'message' => 'Erro ao processar os ficheiros RVS: ' . $e->getMessage(),
            ], 422);
        } finally {
            foreach ($tempPaths as $stored) {
                \Illuminate\Support\Facades\Storage::delete($stored);
            }
        }

        if ($result['has_conflicts']) {
            $conflictCount = \App\Models\ImportConflict::where('resolved', false)->count();
            return response()->json([
                'success' => false,
                'message' => "Foram detectados {$conflictCount} conflitos nos dados. Reveja antes de continuar.",
            ], 422);
        }

        // [GOD MODE] Notificações de "Apólice em Risco" (policy_payment_at_risk)
        // desativadas enquanto a feature "Apólices em Risco" está em god mode.
        // Descomentar a linha abaixo (e remover o = 0) para reativar o envio.
        // $atRiskNotified = $this->notifyAtRisk($result['newly_at_risk_policy_ids']);
        $atRiskNotified = 0;

        $sync = RvsSync::create([
            'user_id' => Auth::id(),
            'month' => $month,
            'year' => $year,
            'files' => $result['file_labels'],
            'stats' => $result['stats'],
            'policies_matched' => $result['policies_matched'],
            'payments_written' => $result['payments_written'],
            'unmatched_count' => $result['unmatched_count'],
            'at_risk_notified' => $atRiskNotified,
        ]);

        return response()->json([
            'success' => true,
            'message' => "Sincronização concluída: {$result['policies_matched']} apólices atualizadas, "
                . "{$result['payments_written']} recibos. {$atRiskNotified} consultor(es) notificado(s) sobre apólices em risco.",
            'sync_id' => $sync->id,
            'stats' => $result['stats'],
            'unmatched' => $result['unmatched'],
            'newly_at_risk' => count($result['newly_at_risk_policy_ids']),
        ]);
    }

    /**
     * Fire the "apólice em risco" notification to the owning consultant for each
     * policy that newly entered an at-risk status during this sync.
     */
    private function notifyAtRisk(array $policyIds): int
    {
        if (empty($policyIds)) {
            return 0;
        }

        $statusLabels = [
            'some_overdue' => 'Em atraso',
            'in_collection' => 'Em cobrança',
        ];

        $notified = 0;
        $policies = Policy::with(['payments' => fn ($q) => $q->whereIn('payment_status', ['overdue', 'in_collection', 'pending_cancellation'])->orderByDesc('days_overdue')])
            ->whereIn('id', $policyIds)
            ->get();

        foreach ($policies as $policy) {
            $worst = $policy->payments->first();
            try {
                $ok = EmailNotificationService::send('policy_payment_at_risk', [
                    'policy_number' => $policy->number,
                    'holder_name'   => $policy->holder_name,
                    'nif'           => $policy->taxpayer_number,
                    'status'        => $policy->current_payment_status,
                    'status_label'  => $statusLabels[$policy->current_payment_status] ?? $policy->current_payment_status,
                    'days_overdue'  => (int) ($worst->days_overdue ?? 0),
                    'due_date'      => $worst->due_date ?? null,
                ], $policy);
                if ($ok) {
                    $notified++;
                }
            } catch (\Throwable $e) {
                Log::warning('Failed at-risk notification for policy ' . $policy->id . ': ' . $e->getMessage());
            }
        }

        return $notified;
    }
}

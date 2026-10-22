<?php

namespace App\Http\Controllers;

use App\Models\Funding;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Models\User;
use App\Services\EmailNotificationService;
use App\Services\ProcessAssignmentService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;

class FinancialEscrituradosController extends Controller
{
    /**
     * Display list of proposals with stage 'Escriturado' that need to be marked as funding-deeded
     */
    public function index()
    {
        $user = Auth::user();
        
        // Only FinancialDirector can access
        if (!$user->hasAnyRole(['FinancialDirector', 'CEO'])) {
            abort(403, 'Apenas a Direção Financeira e o CEO têm acesso a esta página.');
        }

        // Get proposals with stage 'Escriturado' that don't have a Funding record yet
        $fundingProposalIds = Funding::whereNotNull('proposal_id')->pluck('proposal_id');
        
        $proposals = Proposal::where('business_sector_id', 2) // Funding proposals only
            ->where('stage', 'Escriturado')
            ->whereNotIn('id', $fundingProposalIds) // Only show those without Funding record
            ->with([
                'creator',
                'status',
            ])
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function($proposal) {
                // Load proposal details manually since it's a dynamic relationship
                $proposal->loadProposalDetails();
                
                return [
                    'id' => $proposal->id,
                    'number' => $proposal->number,
                    'stage' => $proposal->stage,
                    'status' => $proposal->status ? [
                        'id' => $proposal->status->id,
                        'name' => $proposal->status->name,
                        'slug' => $proposal->status->slug,
                    ] : null,
                    'creator' => $proposal->creator ? [
                        'id' => $proposal->creator->id,
                        'name' => $proposal->creator->name,
                    ] : null,
                    'created_at' => $proposal->created_at,
                    'proposal_details' => $proposal->proposalDetails ? [
                        'loan_capital' => $proposal->proposalDetails->loan_capital,
                        'requested_capital' => $proposal->proposalDetails->requested_capital,
                    ] : null,
                    // Who the production will be attributed to, and who else may
                    // be picked instead. Shown in the confirmation dialog so the
                    // decision is visible before the funding is written — after
                    // that there is no way to change it.
                    //
                    // producer_name also drives the listing column: it used to
                    // show the creator, so a reassigned process listed the person
                    // who submitted it while the dialog showed the one actually
                    // being paid. Two different names for the same row.
                    'producer_id' => $producerId = ProcessAssignmentService::fundingProducerId($proposal),
                    'producer_name' => $producerId ? (User::find($producerId)?->name) : null,
                    'producer_choices' => ProcessAssignmentService::eligibleProducerChoices($proposal),
                ];
            });

        // Already-deeded financings, grouped into monthly "folders" by deed date,
        // so the team can review what was escriturado in each month.
        $deededByMonth = Funding::with('user:id,name')
            ->whereNotNull('deed_date')
            ->orderBy('deed_date', 'desc')
            ->get()
            ->groupBy(fn ($funding) => Carbon::parse($funding->deed_date)->format('Y-m'))
            ->map(function ($group, $key) {
                [$year, $month] = explode('-', $key);

                return [
                    'key' => $key,
                    'year' => (int) $year,
                    'month' => (int) $month,
                    'count' => $group->count(),
                    'total' => (float) $group->sum('deed_amount'),
                    'items' => $group->map(fn ($funding) => [
                        'id' => $funding->id,
                        'number' => $funding->number,
                        'consultor' => $funding->user?->name,
                        'deed_date' => Carbon::parse($funding->deed_date)->format('Y-m-d'),
                        'deed_amount' => (float) $funding->deed_amount,
                        // The month the commission engine pays this funding in —
                        // may differ from the deed month when the financeira
                        // picked another one. NULL on legacy fundings (engine
                        // falls back to the funding-deeded status month).
                        'commission_month' => $funding->commission_month ? (int) $funding->commission_month : null,
                        'commission_year' => $funding->commission_year ? (int) $funding->commission_year : null,
                    ])->values(),
                ];
            })
            ->values();

        return Inertia::render('Financial/Escriturados', [
            'proposals' => $proposals,
            'deededByMonth' => $deededByMonth,
        ]);
    }

    /**
     * Bulk update proposals to funding-deeded status and create Funding records
     */
    public function bulkUpdateToFundingDeeded(Request $request)
    {
        $user = Auth::user();
        
        // Only FinancialDirector can access
        if (!$user->hasAnyRole(['FinancialDirector', 'CEO'])) {
            abort(403, 'Apenas a Direção Financeira e o CEO podem executar esta ação.');
        }

        $validated = $request->validate([
            'proposals' => 'required|array',
            'proposals.*.proposal_id' => 'required|integer|exists:proposals,id',
            'proposals.*.requested_capital' => 'nullable|numeric|min:0',
            'proposals.*.loan_capital' => 'nullable|numeric|min:0',
            'proposals.*.deed_date' => 'nullable|date',
            'proposals.*.commission_month' => 'nullable|integer|between:1,12',
            'proposals.*.commission_year' => 'nullable|integer|between:2020,2100',
            // Producer override from the confirmation dialog. Re-validated per
            // proposal below — the posted id is never trusted on its own.
            'proposals.*.producer_id' => 'nullable|integer|exists:users,id',
        ]);

        $proposalEntries = $validated['proposals'];

        // Get the funding-deeded status
        $deededStatus = ProposalStatus::where('slug', 'funding-deeded')->first();
        
        if (!$deededStatus) {
            if ($request->header('X-Inertia')) {
                return redirect()->route('financial.escriturados')
                    ->with('error', 'Estado "funding-deeded" não encontrado.');
            }
            
            return response()->json([
                'success' => false,
                'message' => 'Status "funding-deeded" not found',
            ], 404);
        }

        $successCount = 0;
        $errors = [];

        DB::beginTransaction();
        
        try {
            foreach ($proposalEntries as $entry) {
                $proposalId = $entry['proposal_id'];
                $overrideLoanCapital = isset($entry['loan_capital']) ? (float) $entry['loan_capital'] : null;
                $overrideRequestedCapital = isset($entry['requested_capital']) ? (float) $entry['requested_capital'] : null;
                $overrideDeedDate = $entry['deed_date'] ?? null;
                $overrideCommissionMonth = isset($entry['commission_month']) ? (int) $entry['commission_month'] : null;
                $overrideCommissionYear = isset($entry['commission_year']) ? (int) $entry['commission_year'] : null;

                try {
                    $proposal = Proposal::where('business_sector_id', 2)
                        ->where('stage', 'Escriturado')
                        ->findOrFail($proposalId);

                    // Check if Funding already exists
                    $existingFunding = Funding::where('proposal_id', $proposal->id)->first();
                    if ($existingFunding) {
                        $errors[] = "Proposal #{$proposal->number} already has a Funding record";
                        continue;
                    }

                    // Ensure proposal has a number
                    if (!$proposal->number) {
                        $proposal->number = $this->generateProposalNumber();
                    }

                    $proposal->loadProposalDetails();

                    // Apply requested_capital override if provided
                    if ($overrideRequestedCapital !== null && $proposal->proposalDetails) {
                        $proposal->proposalDetails->requested_capital = $overrideRequestedCapital;
                        $proposal->proposalDetails->save();
                    }

                    // Determine deed_amount: override loan_capital > existing loan_capital > override requested_capital > existing requested_capital
                    $deedAmount = $overrideLoanCapital
                        ?? $proposal->proposalDetails?->loan_capital
                        ?? $overrideRequestedCapital
                        ?? $proposal->proposalDetails?->requested_capital
                        ?? 0;

                    if ($deedAmount <= 0) {
                        $errors[] = "Proposal #{$proposal->number} has no valid capital amount";
                        continue;
                    }

                    $deedDate = $overrideDeedDate ? Carbon::parse($overrideDeedDate) : Carbon::now();

                    // Commission attribution month — defaults to the deed date's month,
                    // but the financeira can override it explicitly. This is what the
                    // commission engine uses to place the funding in the right month.
                    $commissionMonth = $overrideCommissionMonth ?? (int) $deedDate->month;
                    $commissionYear = $overrideCommissionYear ?? (int) $deedDate->year;

                    // Update proposal status to funding-deeded
                    $proposal->proposal_status_id = $deededStatus->id;
                    $proposal->save();

                    // Add to status history
                    ProposalStatusHistory::create([
                        'proposal_id' => $proposal->id,
                        'proposal_status_id' => $deededStatus->id,
                        'user_id' => $user->id,
                        'description' => 'Marcado como escriturado pela financeira',
                    ]);

                    // Producer: the rule (Responsável → Criador, both gated on
                    // being able to earn), unless the financeira picked someone
                    // else in the dialog. An override is only honoured for
                    // people already attached to THIS process — a posted id that
                    // is not among them is discarded, not obeyed.
                    $resolvedProducerId = ProcessAssignmentService::fundingProducerId($proposal);
                    $producerId = $resolvedProducerId;

                    if (array_key_exists('producer_id', $entry)) {
                        $chosen = $entry['producer_id'] !== null ? (int) $entry['producer_id'] : null;
                        $allowed = ProcessAssignmentService::eligibleProducerChoices($proposal);

                        if ($chosen === null || array_key_exists($chosen, $allowed)) {
                            $producerId = $chosen;
                        } else {
                            $errors[] = "Proposta #{$proposal->number}: produtor indicado não pertence ao processo — usado o produtor por defeito";
                        }
                    }

                    // Create Funding record
                    $funding = Funding::create([
                        'number' => $proposal->number,
                        'user_id' => $producerId,
                        'deed_date' => $deedDate,
                        'deed_amount' => $deedAmount,
                        'commission_month' => $commissionMonth,
                        'commission_year' => $commissionYear,
                        'proposal_id' => $proposal->id,
                    ]);

                    // Overriding the rule moves money, so it leaves a trace like
                    // every other consequential decision here. Only when it
                    // actually differs — confirming the default is not an event.
                    if ($producerId !== $resolvedProducerId) {
                        $nameFor = fn (?int $id) => $id ? (User::find($id)?->name ?? "#{$id}") : 'ninguém';
                        ProposalStatusHistory::create([
                            'proposal_id' => $proposal->id,
                            'proposal_status_id' => $proposal->proposal_status_id,
                            'user_id' => $user->id,
                            'description' => 'Produtor da comissão alterado de «' . $nameFor($resolvedProducerId)
                                . '» para «' . $nameFor($producerId) . '» por ' . $user->name . '.',
                        ]);
                    }

                    // Send funding created notification
                    try {
                        EmailNotificationService::send('funding_created', [
                            'funding_number' => $proposal->number,
                            'deed_date' => $funding->deed_date->format('Y-m-d'),
                            'deed_amount' => $deedAmount,
                            'proposal_id' => $proposal->id,
                        ], $funding);
                    } catch (\Exception $e) {
                        Log::warning('Failed to send funding created notification: ' . $e->getMessage());
                    }

                    $successCount++;

                } catch (\Exception $e) {
                    Log::error("Error processing proposal {$proposalId}: " . $e->getMessage());
                    $errors[] = "Error processing proposal #{$proposalId}: " . $e->getMessage();
                }
            }

            DB::commit();

            // Check if this is an Inertia request
            if ($request->header('X-Inertia')) {
                $message = $successCount > 0 
                    ? "{$successCount} proposta(s) marcada(s) como prontas para comissões com sucesso!"
                    : 'Nenhuma proposta foi atualizada.';
                
                if (!empty($errors)) {
                    $message .= ' Alguns erros ocorreram: ' . implode(', ', $errors);
                }
                
                return redirect()->route('financial.escriturados')
                    ->with('success', $message);
            }

            // Fallback for non-Inertia requests (API calls)
            return response()->json([
                'success' => true,
                'message' => "Successfully updated {$successCount} proposal(s)",
                'success_count' => $successCount,
                'errors' => $errors,
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Bulk update to funding-deeded failed: ' . $e->getMessage());
            
            // Check if this is an Inertia request
            if ($request->header('X-Inertia')) {
                return redirect()->route('financial.escriturados')
                    ->with('error', 'Erro ao atualizar propostas: ' . $e->getMessage());
            }
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to update proposals: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Fallback for legacy processes that reached the deed unnumbered. Since the
     * model assigns the number on creation, new processes arrive here already
     * numbered and this never fires.
     */
    private function generateProposalNumber(): string
    {
        return Proposal::generateNumber();
    }
}


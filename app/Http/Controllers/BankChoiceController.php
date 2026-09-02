<?php

namespace App\Http\Controllers;

use App\Models\BankFine;
use App\Models\Proposal;
use App\Services\EmailNotificationService;
use App\Services\SimulationMapService;
use App\Support\BankEligibility;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

/**
 * Public bank-choice page (LF-100065) — "Simulações e Comparações".
 *
 * The client report email carries a tokenized link here; the client compares
 * the banks of the simulation-map scenario the GC sent, opens each bank's
 * FINE, and confirms "Avançar com a escolha do banco X". Confirming records
 * the choice on the process and moves the stage to "Banco Selecionado"
 * (pending side follows via the stage sync on Proposal::booted()).
 *
 * Token pattern mirrors the public documents page: plain unique column on
 * proposals, no expiry — the page locks itself by process state (choice made
 * or terminal stage). Mutations re-resolve the proposal by token; CSRF is the
 * normal web-session XSRF (like publico/docs/*).
 */
class BankChoiceController extends Controller
{
    private const TERMINAL_STAGES = ['Escriturado', 'Cancelado', 'Descontinuado', 'Recusado RGPD'];

    /** Stages the choice may advance FROM — never regress anything else. */
    private const ADVANCE_FROM = ['Simulação banco', 'Simulação de Bancos Enviada'];

    /** The pseudo-bank column of Transferência scenarios (the client's current loan). */
    private const PSEUDO_BANK = 'ATUAL';

    public function show(string $token)
    {
        $proposal = Proposal::where('bank_choice_token', $token)->firstOrFail();

        $proposal->loadProposalDetails();
        $details = $proposal->proposalDetails;
        $holders = $details?->accountHolders;
        $firstHolder = $holders?->firstWhere('first_holder', true) ?? $holders?->first();

        $scenarios = SimulationMapService::scenariosFor($proposal);
        $scenario = $this->scenario($proposal, $scenarios);

        // FINEs matched to the scenario's bank COLUMNS. The two sides spell the
        // bank differently ("Caixa Geral de Depósitos" vs the "CGD" column), so
        // the match is canonical — the old upper-case compare silently dropped
        // FINEs and the client saw an incomplete comparison (LF-1092).
        $fines = SimulationMapService::finesForScenario($proposal, $scenario);

        return Inertia::render('Public/BankChoice', [
            'token'             => $token,
            'processNumber'     => $proposal->number ?: ('GC ' . $proposal->id),
            'clientName'        => $firstHolder?->name,
            'financingType'     => $details?->financing_type,
            'analysisDate'      => $proposal->bank_choice_sent_at?->format('d-m-Y'),
            'scenario'          => $scenario,
            // Rótulo do cenário — só quando o processo tem mais do que um
            // cenário preenchido (LF-1090: um cenário único não é um "cenário").
            'scenarioLabel'     => SimulationMapService::filledScenarioCount($scenarios) > 1
                ? ($scenario['type_label'] ?? $scenario['name'] ?? null)
                : null,
            'finesByBank'       => $fines,
            'selectedBankName'  => $proposal->selected_bank_name,
            'selectedAt'        => $proposal->bank_selected_at?->format('d-m-Y H:i'),
            'isClosed'          => in_array($proposal->stage, self::TERMINAL_STAGES, true),
            'pseudoBank'        => self::PSEUDO_BANK,
        ]);
    }

    public function choose(Request $request, string $token)
    {
        $proposal = Proposal::where('bank_choice_token', $token)->firstOrFail();

        $data = $request->validate([
            'bank_name' => ['required', 'string', 'max:255'],
        ]);
        $bankName = trim($data['bank_name']);

        if ($proposal->selected_bank_name) {
            return back()->withErrors(['bank_name' => 'A escolha já foi registada. Para a alterar, contacta a tua Gestora de Crédito.']);
        }
        if (in_array($proposal->stage, self::TERMINAL_STAGES, true)) {
            return back()->withErrors(['bank_name' => 'Este processo já foi concluído — a escolha já não está disponível.']);
        }

        $scenario = $this->scenario($proposal);
        $bankNames = collect($scenario['banks'] ?? [])->pluck('bank_name')->map(fn ($b) => mb_strtoupper(trim($b)));
        if (mb_strtoupper($bankName) === self::PSEUDO_BANK || !$bankNames->contains(mb_strtoupper($bankName))) {
            return back()->withErrors(['bank_name' => 'Escolhe um dos bancos apresentados.']);
        }

        // Defence in depth for a product sold through a single lender (LF-267).
        // The scenario columns are free text typed by the GC into the Mapa de
        // Simulações, so the check above only proves the client picked one of
        // the columns — not that the column was a bank this product may use.
        $proposal->loadProposalDetails();
        $financingType = $proposal->proposalDetails?->financing_type;
        if (!BankEligibility::allows($financingType, $bankName)) {
            return back()->withErrors(['bank_name' => BankEligibility::refusalMessage($financingType)]);
        }

        DB::transaction(function () use ($proposal, $bankName, $request) {
            $proposal->selected_bank_name = $bankName;
            $proposal->bank_selected_at = now();
            $proposal->bank_selected_confirmed_ip = $request->ip();
            // The client's own confirmation is the platform event that moves the
            // process to "Banco Selecionado" — only forward, never a regression.
            $advanced = in_array($proposal->stage, self::ADVANCE_FROM, true);
            if ($advanced) {
                $proposal->stage = 'Banco Selecionado';
            }
            $proposal->save();

            // Public page: no authenticated user — history rows carry the
            // creator, same convention as the documents submission.
            \App\Models\ProposalStatusHistory::create([
                'proposal_id'        => $proposal->id,
                'proposal_status_id' => $proposal->proposal_status_id,
                'user_id'            => $proposal->creator_id,
                'description'        => "Cliente escolheu o banco {$bankName}."
                    . ($advanced ? ' Processo avançou para Banco Selecionado.' : ''),
            ]);
        });

        // Staff notification outside the transaction — never blocks the choice.
        try {
            $proposal->loadProposalDetails();
            $holders = $proposal->proposalDetails?->accountHolders;
            $firstHolder = $holders?->firstWhere('first_holder', true) ?? $holders?->first();

            EmailNotificationService::send(
                'funding_bank_selected',
                [
                    'client_name'         => $firstHolder?->name,
                    'bank_name'           => $bankName,
                    'proposal_id'         => $proposal->id,
                    'proposal_number'     => $proposal->number ?: ('GC ' . $proposal->id),
                    'financing_type'      => $proposal->proposalDetails?->financing_type,
                    'selected_at'         => now()->format('d-m-Y H:i'),
                    'proposal_detail_url' => url("/processos/detalhe/{$proposal->id}"),
                ],
                $proposal
            );
        } catch (\Throwable $e) {
            Log::warning('Falha ao notificar a equipa da escolha do banco', [
                'proposal_id' => $proposal->id,
                'error'       => $e->getMessage(),
            ]);
        }

        return back();
    }

    /**
     * Stream one of this process's FINE PDFs inline, scoped to the token.
     */
    public function viewFine(string $token, int $fineId)
    {
        $proposal = Proposal::where('bank_choice_token', $token)->firstOrFail();

        $fine = BankFine::where('id', $fineId)
            ->where('proposal_id', $proposal->id)
            ->firstOrFail();

        // FINEs live on the private disk (LF-100074) — the token check above is
        // what authorizes this read. Streaming (not a redirect to /storage) is
        // what keeps the bytes behind that check.
        return ProcessManagementController::streamFine($fine);
    }

    /** The scenario the GC sent (bank_choice_scenario_index, falling back to the first). */
    private function scenario(Proposal $proposal, ?array $scenarios = null): ?array
    {
        $scenarios ??= SimulationMapService::scenariosFor($proposal);
        if (empty($scenarios)) {
            return null;
        }
        $wanted = (int) ($proposal->bank_choice_scenario_index ?? 0);
        foreach ($scenarios as $sc) {
            if ($sc['index'] === $wanted) {
                return $sc;
            }
        }
        return $scenarios[0];
    }
}

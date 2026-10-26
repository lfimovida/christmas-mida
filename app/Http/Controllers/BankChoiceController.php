<?php

namespace App\Http\Controllers;

use App\Models\BankFine;
use App\Models\FundingSimulationMap;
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
 * or terminal stage; a terminal stage closes the page and the FINEs too,
 * LF-100127). Mutations re-resolve the proposal by token; CSRF is the
 * normal web-session XSRF (like publico/docs/*).
 */
class BankChoiceController extends Controller
{
    // A mesma lista do modelo: uma etapa fechada que lá entre fecha também este link.
    private const TERMINAL_STAGES = Proposal::COMPLETED_STAGES;

    /** Stages the choice may advance FROM — never regress anything else. */
    private const ADVANCE_FROM = ['Simulação banco', 'Simulação de Bancos Enviada'];

    /** The pseudo-bank column of Transferência scenarios (the client's current loan). */
    private const PSEUDO_BANK = 'ATUAL';

    /**
     * O link público da escolha do banco morre com a retirada de consentimento
     * (LF-100200), tal como o dos documentos.
     *
     * Este é o gémeo por guardar: o `viewFine()` não tinha guarda nenhuma e o
     * `show()` só marcava `isClosed`. Num processo retirado ANTES deste PR — o
     * expurgo antigo não apagava o token nem tocava em `bank_fines` — a linha, o
     * PDF e o token continuam todos lá, e o link que está no email do cliente
     * servia a FINE (nome, NIF, taxas) a quem tivesse o URL, sem autenticação
     * nenhuma. O `choose()` ainda escreve o `bank_selected_confirmed_ip`, que é
     * precisamente uma das colunas que o expurgo passou a limpar.
     *
     * 404 e não uma página fechada: depois do expurgo não há processo nenhum
     * para mostrar.
     */
    private static function abortIfRgpdWithdrawn(Proposal $proposal): void
    {
        if ($proposal->rgpdWithdrawn()) {
            abort(404);
        }
    }

    /**
     * LF-100127 — um processo fechado (Escriturado, Cancelado, Descontinuado,
     * Recusado RGPD) fecha o link inteiro, não só a escolha.
     *
     * O token não expira, e o `choose()` era o único que recusava estas etapas:
     * o `show()` continuava a mostrar o Mapa de Simulações (nome do cliente,
     * valores, a lista de FINEs) e o `viewFine()` a servir o PDF de cada FINE, a
     * quem tivesse ficado com o URL do email — anos depois de o processo acabar.
     * Uma só verificação para as três rotas, para nunca voltarem a divergir.
     */
    private static function isClosed(Proposal $proposal): bool
    {
        return in_array($proposal->stage, self::TERMINAL_STAGES, true);
    }

    public function show(string $token)
    {
        $proposal = Proposal::where('bank_choice_token', $token)->firstOrFail();
        self::abortIfRgpdWithdrawn($proposal);

        // Processo fechado: uma página que o diz, e nada do processo — nem o
        // nome, nem o mapa, nem as FINEs. Página e não 404, para o cliente
        // perceber o que se passa em vez de julgar o link estragado.
        if (self::isClosed($proposal)) {
            return Inertia::render('Public/BankChoice', [
                'token'           => $token,
                'linkUnavailable' => true,
                'isClosed'        => true,
            ]);
        }

        $proposal->loadProposalDetails();
        $details = $proposal->proposalDetails;
        $holders = $details?->accountHolders;
        $firstHolder = $holders?->firstWhere('first_holder', true) ?? $holders?->first();

        // Every FILLED scenario reaches the client now, not only the one the GC
        // had active when it sent (LF-100112). Each carries its own FINE-per-bank
        // map and a display label; `defaultPosition` is the tab shown first (the
        // one the GC sent — bank_choice_scenario_index). LF-1090: labels are set
        // only when there is more than one filled scenario.
        $sentIndex = $proposal->bank_choice_scenario_index !== null ? (int) $proposal->bank_choice_scenario_index : null;
        $client = SimulationMapService::clientScenarios(
            $proposal,
            $sentIndex,
            $proposal->bank_choice_scenario_fingerprint
        );
        $clientScenarios = $client['scenarios'];

        // M2 — FAIL CLOSED. scenario_index is an ARRAY POSITION and the map is
        // delete-and-recreate on every autosave, so deleting a tab renumbers
        // everything below it: the index the link was sent with can be gone, or
        // can now hold a DIFFERENT rate scenario. Falling back to another tab
        // showed a client sent "Taxa fixa" someone else's numbers, and the
        // choice validated against the substituted scenario, so it went
        // through. When the sent scenario cannot be resolved we show nothing
        // and say so.
        $scenarioUnavailable = ! $client['sentResolved'];
        if ($scenarioUnavailable) {
            $clientScenarios = [];
        }

        // Quando o mapa foi gravado pela última vez — é a data a que os números
        // desta página dizem respeito (M1). As linhas são apagadas e recriadas a
        // cada gravação, por isso o máximo de updated_at é a última edição.
        $mapUpdatedAt = FundingSimulationMap::where('proposal_id', $proposal->id)->max('updated_at');
        $mapUpdatedAt = $mapUpdatedAt ? \Illuminate\Support\Carbon::parse($mapUpdatedAt) : null;

        // Legacy single-scenario props kept alongside the list so nothing that
        // still reads them breaks: the default (sent) scenario and its fines.
        // NOTE: when the scenario the GC sent is not publishable (empty), it is
        // not in the list, defaultPosition falls back to 0, and this compat prop
        // therefore points at the FIRST publishable scenario — a deliberate
        // fallback, not the sent one. The client page reads `scenarios` +
        // `defaultScenarioIndex`, not this prop, so it is unaffected.
        $default = $clientScenarios[$client['defaultPosition']] ?? null;

        return Inertia::render('Public/BankChoice', [
            'token'                 => $token,
            'processNumber'         => $proposal->number ?: ('GC ' . $proposal->id),
            'clientName'            => $firstHolder?->name,
            'financingType'         => $details?->financing_type,
            // M1 — a página lê o mapa AO VIVO, e o mapa é apagado-e-recriado a
            // cada gravação automática da GC; o link não expira. Rotular esses
            // números com a data de ENVIO ("Data de Análise") afirmava que eram
            // os do PDF que seguiu no email, e podiam já não ser.
            //
            // Decisão: continuar a mostrar os valores ATUAIS (é contra eles que
            // a escolha é validada do lado do servidor, e é a versão que a GC já
            // corrigiu), mas dizer isso — a data de envio como data de envio, a
            // data dos números como data dos números, e um aviso quando as duas
            // divergem.
            'sentAt'                => $proposal->bank_choice_sent_at?->format('d-m-Y'),
            'figuresAsOf'           => $mapUpdatedAt?->format('d-m-Y H:i'),
            'figuresChangedSinceSent' => $mapUpdatedAt !== null
                && $proposal->bank_choice_sent_at !== null
                && $mapUpdatedAt->greaterThan($proposal->bank_choice_sent_at),
            // Todos os cenários preenchidos (LF-100112). O cliente alterna entre eles.
            'scenarios'             => $clientScenarios,
            'defaultScenarioIndex'  => $client['defaultPosition'],
            // Compat: o cenário enviado por defeito + as suas FINEs / rótulo.
            'scenario'              => $default,
            'scenarioLabel'         => $default['label'] ?? null,
            'finesByBank'           => $default['finesByBank'] ?? [],
            'selectedBankName'      => $proposal->selected_bank_name,
            'selectedAt'            => $proposal->bank_selected_at?->format('d-m-Y H:i'),
            // Sempre false aqui (o processo fechado saiu acima); fica o prop
            // para a página não depender da ordem das guardas.
            'isClosed'              => self::isClosed($proposal),
            'pseudoBank'            => self::PSEUDO_BANK,
            // A simulação que o link identifica já não existe (ou já não é a
            // mesma). A página diz isso por extenso em vez de mostrar outra.
            'scenarioUnavailable'   => $scenarioUnavailable,
        ]);
    }

    public function choose(Request $request, string $token)
    {
        $proposal = Proposal::where('bank_choice_token', $token)->firstOrFail();
        self::abortIfRgpdWithdrawn($proposal);

        $data = $request->validate([
            'bank_name'      => ['required', 'string', 'max:255'],
            // A aba em que o cliente estava — o mesmo banco pode aparecer em dois
            // cenários com valores diferentes, por isso guardamos qual foi.
            'scenario_index' => ['nullable', 'integer', 'min:0'],
        ]);
        $bankName = trim($data['bank_name']);

        if ($proposal->selected_bank_name) {
            return back()->withErrors(['bank_name' => 'A escolha já foi registada. Para a alterar, contacta a tua Gestora de Crédito.']);
        }
        if (self::isClosed($proposal)) {
            return back()->withErrors(['bank_name' => 'Este processo já foi concluído — a escolha já não está disponível.']);
        }

        // The client tells us WHICH scenario it chose from (LF-100112). The
        // choice is validated against THAT scenario's own selectable banks — the
        // same bank in a different tab carries different money, so the tab is
        // part of the choice. Only when the page could not name a scenario (an
        // old cached page) do we fall back to the union of all surfaced
        // scenarios. The pseudo-bank ("ATUAL") is never a valid choice.
        $sentIndex = $proposal->bank_choice_scenario_index !== null ? (int) $proposal->bank_choice_scenario_index : null;
        $client = SimulationMapService::clientScenarios(
            $proposal,
            $sentIndex,
            $proposal->bank_choice_scenario_fingerprint
        );

        // M2 — the same fail-closed rule as show(). If the scenario this link
        // was sent with no longer resolves, the page is showing the unavailable
        // state, so nothing legitimate can be confirmed from it — and a stale
        // tab that posts anyway must not slip a substituted scenario through.
        if (! $client['sentResolved']) {
            return back()->withErrors([
                'bank_name' => 'Esta simulação já não está disponível — contacta a tua Gestora de Crédito.',
            ]);
        }

        $chosenIndex = $data['scenario_index'] ?? null;
        $chosenIndex = $chosenIndex === null ? null : (int) $chosenIndex;

        $chosenScenario = null;
        if ($chosenIndex !== null) {
            foreach ($client['scenarios'] as $sc) {
                if ((int) $sc['index'] === $chosenIndex) {
                    $chosenScenario = $sc;
                    break;
                }
            }
            // A scenario_index the client cannot legitimately be on (not surfaced).
            if (! $chosenScenario) {
                return back()->withErrors(['bank_name' => 'Escolhe um dos bancos apresentados.']);
            }
            $selectable = SimulationMapService::selectableBanksInScenario($chosenScenario);
        } else {
            $selectable = SimulationMapService::selectableBankNames($proposal);
        }

        if (mb_strtoupper($bankName) === self::PSEUDO_BANK || !in_array(mb_strtoupper($bankName), $selectable, true)) {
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

        // The scenario label recorded in the history line so staff know which
        // offer the client accepted (internal record — not gated by LF-1090,
        // which only governs what the client sees).
        $scenarioLabel = $chosenScenario
            ? ($chosenScenario['type_label'] ?? $chosenScenario['name'] ?? null)
            : null;

        DB::transaction(function () use ($proposal, $bankName, $request, $chosenIndex, $chosenScenario, $scenarioLabel) {
            // A guarda acima — e o TERMINAL_STAGES — são leituras feitas antes de
            // qualquer bloqueio: a retirada pode terminar entre elas e esta
            // escrita, e o `withdraw()` só muda a etapa no fim da sua transação.
            // Relê debaixo do bloqueio da linha (o `withdraw()` bloqueia a mesma)
            // antes de gravar o banco, a etapa e o IP do titular.
            if (Proposal::whereKey($proposal->id)->lockForUpdate()->first()?->rgpdWithdrawn()) {
                abort(404);
            }

            $proposal->selected_bank_name = $bankName;
            $proposal->bank_selected_at = now();
            $proposal->bank_selected_confirmed_ip = $request->ip();
            // Which scenario the client actually chose (may differ from the tab
            // the GC sent — bank_choice_scenario_index keeps that meaning).
            $proposal->bank_selected_scenario_index = $chosenIndex;
            // LF-1109: the index is a position the autosave renumbers; the
            // fingerprint lets the detail page tell the same scenario from
            // whatever later took its place.
            $proposal->bank_selected_scenario_fingerprint = $chosenScenario
                ? SimulationMapService::scenarioFingerprint($chosenScenario)
                : null;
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
                'description'        => "Cliente escolheu o banco {$bankName}"
                    . ($scenarioLabel ? " (cenário: {$scenarioLabel})" : '') . '.'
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
                    'proposal_detail_url' => url("/processos/detalhe/{$proposal->detailKey()}"),
                ],
                $proposal
            );
        } catch (\Throwable $e) {
            Log::warning('Falha ao notificar a equipa da escolha do banco', [
                'proposal_id' => $proposal->id,
                'error'       => $e->getMessage(),
            ]);
        }

        // LF-1460 — o banco precisa dos documentos do imóvel para pedir a
        // avaliação: o pedido sai agora, automático (salvo se Administração o
        // pôs manual). Fora da transação e nunca bloqueia a escolha; o serviço
        // tem as guardas (fechado, RGPD, tipo sem imóvel) e é idempotente.
        try {
            \App\Services\PropertyDocumentRequestService::onBankChosen($proposal);
        } catch (\Throwable $e) {
            Log::warning('Falha no pedido automático dos documentos do imóvel', [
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
        self::abortIfRgpdWithdrawn($proposal);
        // LF-100127: processo fechado não serve FINE nenhuma. 404, como as
        // outras recusas desta rota (RGPD, FINE expurgada, banco fora do Mapa):
        // o separador que abre um PDF não é sítio para explicações — quem
        // explica é a página do link, acima.
        if (self::isClosed($proposal)) {
            abort(404);
        }

        $fine = BankFine::where('id', $fineId)
            ->where('proposal_id', $proposal->id)
            // Uma FINE expurgada não se serve, mesmo com um token válido: a
            // linha fica para a auditoria, os bytes não. Sem isto, uma purga que
            // tenha falhado a apagar o ficheiro (ou uma linha marcada antes de o
            // disco responder) continuava a servir o PDF — nome, NIF e taxas.
            ->whereNull('purged_at')
            ->firstOrFail();

        // LF-100480: só se serve a FINE de um banco que a página apresenta ao
        // cliente (as colunas do Mapa com FINE nos cenários publicados). Uma FINE
        // do mesmo processo mas de um banco fora do Mapa não é oferta nenhuma.
        $sentIndex = $proposal->bank_choice_scenario_index !== null ? (int) $proposal->bank_choice_scenario_index : null;
        $offered = [];
        foreach (SimulationMapService::clientScenarios($proposal, $sentIndex, $proposal->bank_choice_scenario_fingerprint)['scenarios'] as $scenario) {
            foreach ($scenario['finesByBank'] ?? [] as $offeredFineId) {
                $offered[(int) $offeredFineId] = true;
            }
        }
        if (! isset($offered[$fine->id])) {
            abort(404);
        }

        // FINEs live on the private disk (LF-100074) — the token check above is
        // what authorizes this read. Streaming (not a redirect to /storage) is
        // what keeps the bytes behind that check.
        return ProcessManagementController::streamFine($fine);
    }
}

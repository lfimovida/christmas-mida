<?php

namespace App\Services\Fine;

use App\Models\BankFine;
use App\Models\Proposal;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\SimulationMapService;
use App\Support\BankNameMatcher;
use RuntimeException;

/**
 * LF-100091 — Mida WRITES the FINE report (successor to LF-232, which shipped
 * only the container in PR #149).
 *
 * Produces the draft of the client report email for a credit process. The
 * Gestora de Crédito reviews and edits it before it ever reaches the client:
 * the output lands in `proposal_client_reports.ai_draft`, NEVER over `body`,
 * and nothing is sent from here — the existing draft/"Enviar" pair stays the
 * sole human approval gate (requirement F2 of the 20/08 meeting).
 *
 * CALIBRATED against the three REAL manual reports the GCs write today
 * (/root/Shared "Fwd_ Simulação Financiamento - GC …" examples, 28/08 —
 * checklist in LF-100091 «Calibração»). The draft follows their structure,
 * MINUS the saudação (product decision Francisco 28/08: the sending template
 * client-report.blade.php already greets the client, so a greeting in the
 * draft would be duplicated — the draft starts directly at the enquadramento):
 *   enquadramento ("No seguimento… FINEs… pelos Bancos: X, Y, Z");
 *   valor de aquisição (só em aquisição); um parágrafo por banco com fórmula
 *   fixa (montante simulado, prestação mensal, prazo, estrutura de taxa POR
 *   EXTENSO); custos de escritura por banco + nota IMT/Selo; Seguro de Vida
 *   sempre o da L&F/Real Vida (um valor mensal, nunca o do banco); em
 *   transferência, comparação com a situação atual (a DIFERENÇA DE PRESTAÇÃO,
 *   calculada AQUI e não pelo modelo — não é uma "poupança": os seguros que o
 *   cliente paga hoje não constam do mapa) + custos do processo (certidão permanente ~15€,
 *   levantamento de hipoteca ~50€); fecho boilerplate determinístico (anexos,
 *   Multirriscos junto da Instituição, "meras simulações", validade 30 dias).
 *   E NUNCA uma recomendação ou ranking de bancos — apresentação factual.
 *
 * CRUCIAL SOURCE OF TRUTH: this reads the GC-APPROVED simulation map
 * (SimulationMapService::scenariosFor), NOT the FINE PDF. The numbers that go
 * to the client are the ones the GC validated in the map, not what the
 * extraction guessed from the document. A value missing from the map means the
 * corresponding sentence is OMITTED — never invented.
 *
 * SCENARIO-SCOPED: the report is written for ONE scenario — the one the client
 * will actually be shown on the bank-choice page.
 *
 * The prompt restates the rules Mida historically violates (L1 of the 20/08
 * meeting — she gives excessive or incorrect information):
 *  - D2: NO projected future variable-rate instalment; describe the spread and
 *    the rate STRUCTURE only, in words. The rate line is labelled TAN (the map
 *    column), never "Euribor + spread", which would invite the model to sum
 *    them.
 *  - Excel row 340 / LF-100079: the FINE's own life-insurance is IGNORED; OUR
 *    life insurance (Real Vida) is what applies. The seguro de vida is labelled
 *    "nosso — Real Vida" ONLY when the map's provenance confirms it
 *    (seguro_vida_fonte === 'simulador_lf'); otherwise it is flagged as
 *    unconfirmed rather than mislabelled as ours.
 *  - Calibration 28/08: the real reports NEVER recommend a bank. The draft
 *    contains NO recommendation; a model output with recommendation-flavoured
 *    prose ANYWHERE in the document is rejected — whether or not it names a
 *    bank (assertNoRecommendation). The deterministic lowest-monthly-cost
 *    computation is still returned as AUDIT METADATA (ai_draft_recommendation)
 *    for the blocked LF-100104 work — it is never part of the draft text.
 *  - Staging 28/08 (proposal 131): a number may only ever appear under its OWN
 *    label. The ambiguous legacy valor_credito cell is never forwarded, missing
 *    formula fields are spelled out as "(em falta)" instead of silently
 *    skipped, and assertNumericProvenance rejects any draft quoting a €-amount
 *    that was not in the data sent to the model.
 *  - LF-1126 (Francisco 28/08): the real reports quote ONE per-bank escritura
 *    number, but the map stores the parts (Custos Contratuais + DPA), so the
 *    model summed them (202,80 + 915 = 1.117,80€) — arithmetic the provenance
 *    guard rejects, and it rewrote the same sum on every regeneration, wedging
 *    the GC in a rejection loop. The per-column subtotal is now PRE-COMPUTED in
 *    PHP and sent as its own labelled line (escrituraTotal), and the prompt
 *    forbids ALL arithmetic with that exact failure as the negative example.
 */
class FineReportWriter
{
    /**
     * Provenance value that means the seguro de vida came from OUR Real Vida
     * simulator (RealVidaHabitacaoSimulator::SOURCE, introduced by #190). Kept
     * as a literal so this composes on main where that class does not yet exist.
     */
    private const SEGURO_VIDA_OURS = 'simulador_lf';

    /**
     * The transferência comparison line. "Diferença de prestação", never
     * "poupança": it compares instalments only, and the client's current
     * insurance premiums are not in the map, so the real monthly saving is
     * unknown. Public so the wording is testable.
     */
    public const DIFERENCA_PRESTACAO_LABEL =
        'Diferença de prestação mensal face à prestação atual (calculada pelo sistema — compara SÓ prestações; não inclui seguros, que a coluna «ATUAL» não traz)';

    /**
     * LF-100211 (T1) — linha enviada, em transferência, para um banco cuja
     * prestação o sistema NÃO pode comparar com a atual (falta a prestação do
     * banco ou a da coluna «ATUAL»). Sem ela o modelo, a quem o sistema pede a
     * comparação, fazia a subtração sozinho e a guarda de proveniência rejeitava
     * o rascunho em todas as regenerações.
     */
    public const SEM_COMPARACAO_LABEL =
        'Comparação com a prestação atual: NÃO FORNECIDA pelo sistema — não compares prestações nem escrevas qualquer diferença para este banco';

    /** Boilerplate process costs of a transferência (real-report constants). */
    private const CUSTO_CERTIDAO_PERMANENTE = '15,00€';
    private const CUSTO_LEVANTAMENTO_HIPOTECA = '50,00€';

    /**
     * Revisão C-1 — o ponto 5 da estrutura. No processo 214 (nenhum Seguro de
     * Vida no mapa) o rascunho aceite dizia «O valor do Seguro de Vida junto da
     * L&F fica em 50€/mês» — inventado. A frase só é pedida quando algum banco
     * enviado tem valor; sem nenhum, o modelo é mandado omiti-la.
     */
    private const REGRA_SEGURO_VIDA = '5. Seguro de Vida: UMA frase com o valor mensal ("O valor do Seguro de Vida
   junto da L&F fica em S€/mês."), respeitando o rótulo recebido (regra 2), só com
   os valores das linhas de Seguro de Vida que recebes. Se o valor diferir entre
   bancos, indica cada valor; um banco sem essa linha não tem valor.';

    /**
     * Revisão C-2 — no processo 214 o rascunho pôs um só «Valor de Aquisição:
     * 260.000€» (o da CGD) por cima dos seis bancos, com o BPI a 100.000€ e a UCI
     * a 400.000€. O PHP decide se há um valor comum.
     */
    public const VALOR_AQUISICAO_COMUM_LABEL = 'VALOR DE AQUISIÇÃO (igual em todos os bancos — escreve-o UMA vez)';
    public const VALOR_AQUISICAO_DIFERE_LABEL = 'VALOR DE AQUISIÇÃO: DIFERENTE entre bancos — indica-o SÓ no parágrafo de cada banco, com o valor desse banco (ex.: "No Banco X, com um valor de aquisição de N€, o montante de empréstimo simulado é de M€, …"); NUNCA escrevas um Valor de Aquisição comum';

    private const REGRA_SEM_SEGURO_VIDA = '5. Seguro de Vida: NENHUM banco tem valor de Seguro de Vida no mapa — NÃO
   escrevas nenhuma frase sobre o Seguro de Vida (nem valor, nem estimativa, nem
   «a confirmar»).';

    public function __construct(
        private readonly MidaProvider $provider,
    ) {
    }

    /**
     * Generate the report draft for ONE scenario of a proposal's APPROVED map.
     *
     * @param  int|null  $scenarioIndex  the scenario the client will be shown;
     *                                    null falls back to the first filled one.
     * @return array{draft: string, recommendation: ?array, scenario_index: int, model: string}
     *
     * @throws RuntimeException on empty map, missing scenario, model misbehaviour.
     */
    public function writeFor(Proposal $proposal, ?int $scenarioIndex = null): array
    {
        $scenarios = SimulationMapService::scenariosFor($proposal);
        $scenarios = array_values(array_filter($scenarios, fn ($s) => !empty($s['banks'] ?? [])));

        if (empty($scenarios)) {
            throw new RuntimeException('O mapa de simulações ainda não tem bancos preenchidos — não há nada aprovado para resumir.');
        }

        // Scope to the single scenario the client will actually see.
        $scenario = null;
        if ($scenarioIndex !== null) {
            foreach ($scenarios as $s) {
                if ((int) ($s['index'] ?? 0) === $scenarioIndex) {
                    $scenario = $s;
                    break;
                }
            }
            if ($scenario === null) {
                throw new RuntimeException('O cenário indicado não tem bancos preenchidos no mapa aprovado.');
            }
        } else {
            $scenario = $scenarios[0];
        }

        // Split the «ATUAL» pseudo-column (the client's CURRENT loan in a
        // Transferência map, LF-303) away from the proposed banks: it is a
        // comparison baseline, never a bank offer.
        [$current, $banks] = $this->splitCurrentLoan($scenario);

        if (empty($banks)) {
            throw new RuntimeException('O cenário só tem a coluna «ATUAL» preenchida — não há bancos propostos para o relatório.');
        }

        // LF-100211 (B1): uma coluna só com os valores herdados do processo
        // (aquisição / empréstimo) é um banco SEM oferta. Enviá-la ao modelo
        // deixava-o decidir se contava como «banco proposto» — a lista de
        // bancos do rascunho mudava de execução para execução (7/27 no stress
        // test de 10/09) e chegou a nomear 6 bancos para 1 oferta.
        $banks = array_values(array_filter($banks, fn (array $bank) => $this->hasOffer($bank)));
        if (empty($banks)) {
            throw new RuntimeException('Nenhum banco deste cenário tem uma oferta no mapa (prestação, prazo, taxas ou custos) — não há nada para o relatório.');
        }

        // LF-100233 — um banco cuja FINE de origem foi entretanto apagada
        // (deleteFine nunca toca no mapa: a GC pode ter corrigido valores à
        // mão) não pode seguir para o cliente como se essa FINE ainda a
        // sustentasse. As células do mapa mantêm-se; o banco é excluído deste
        // rascunho e o nome fica em $excludedBanks para o aviso na página.
        $excludedBanks = [];
        // Uma FINE expurgada (RGPD) já não sustenta nada: conta como apagada,
        // como no finesForScenario e na lista «FINEs submetidas».
        // LF-100380: e uma FINE que a GC passou para outro banco já não é a
        // desta coluna (como no finesForScenario).
        $liveFines = BankFine::where('proposal_id', $proposal->id)->whereNull('purged_at')->get(['id', 'bank_name', 'offer_label'])->keyBy('id');
        $banks = array_values(array_filter($banks, function (array $bank) use ($liveFines, &$excludedBanks) {
            $sourceId = $bank['source_bank_fine_id'] ?? null;
            if ($sourceId === null || $sourceId === '') {
                return true; // nunca teve FINE rastreada (mapa preenchido à mão) — não é um órfão
            }
            $source = $liveFines->get((int) $sourceId);
            if ($source && SimulationMapService::fineBelongsToColumn($source, (string) ($bank['bank_name'] ?? ''))) {
                return true;
            }
            $excludedBanks[] = (string) ($bank['bank_name'] ?? '');
            return false;
        }));
        if (empty($banks)) {
            throw new RuntimeException('Todos os bancos deste cenário perderam a FINE que sustentava a oferta — reveja o mapa antes de gerar o relatório.');
        }

        $isTransfer = $this->isTransfer($proposal, $current !== null);

        // Revisão M-5: o sentido de cada comparação que o prompt vai levar, para
        // a guarda do texto (assertNoSavingsClaim) saber o que o modelo PODE dizer.
        $currentPrestacao = $current ? $this->mapNumber($current['prestacao'] ?? null) : null;
        $directions = $isTransfer
            ? array_map(fn (array $bank) => $this->prestacaoDirection($currentPrestacao, $this->mapNumber($bank['prestacao'] ?? null)), $banks)
            : [];

        // Deterministic lowest-recurring-monthly-cost pick, computed WITHIN this
        // scenario over the PROPOSED banks only. Audit metadata — NEVER in the
        // draft (calibration 28/08: real reports never recommend a bank).
        $recommendation = $this->ruleBasedRecommendation($scenario, $banks);

        $userPrompt = $this->userPrompt($scenario, $banks, $current, $isTransfer);

        $response = $this->provider->chat([
            ['role' => 'system', 'content' => $this->systemPrompt($this->hasLifeInsuranceValue($banks))],
            ['role' => 'user', 'content' => $userPrompt],
        ]);

        // LF-100211 (S2): um rascunho cortado pelo limite de resposta acabava a
        // meio de uma frase e seguia como bom. Como na extração da FINE, falha.
        if (($response['finish_reason'] ?? 'stop') === 'length') {
            throw new RuntimeException('O rascunho da Mida foi cortado antes do fim (limite de resposta). Gera de novo; se voltar a acontecer, avisa a equipa técnica — limite MIDA_MAX_TOKENS.');
        }

        $modelDraft = trim((string) ($response['content'] ?? ''));
        if ($modelDraft === '') {
            throw new RuntimeException('A Mida não devolveu texto para o relatório. Tenta novamente.');
        }
        // Revisão C-3: resíduos de markdown que o prompt já proíbe.
        $modelDraft = $this->withoutMarkdownResidue($modelDraft);
        // LF-100211 (B1): o enquadramento é do sistema; um que o modelo tenha
        // escrito à mesma sai, para não ficar duplicado.
        $modelDraft = $this->withoutModelEnquadramento($modelDraft);
        // Revisão M-2: um texto que era SÓ o enquadramento fica vazio.
        if ($modelDraft === '') {
            throw new RuntimeException('A Mida não devolveu texto para o relatório. Tenta novamente.');
        }

        // Reject a draft with ANY recommendation/ranking phrasing — the real
        // reports are strictly factual; the choice is the client's.
        $this->assertNoRecommendation($modelDraft);

        // Revisão M-5: desde a T1 o valor absoluto da diferença também vai para
        // uma prestação SUPERIOR — a guarda de números aceitava «uma poupança
        // de 48,49€» sobre uma prestação mais alta. As palavras também contam.
        $this->assertNoSavingsClaim($modelDraft, $directions);

        // Staging bug 28/08 (proposal 131): every €-amount in the draft must be
        // a number we actually sent the model — a draft quoting any other value
        // (invented, summed, or lifted from a cell we deliberately withheld) is
        // rejected on the same 422 path as the recommendation guard.
        $this->assertNumericProvenance($modelDraft, $userPrompt, $isTransfer);

        // Revisão C-2: valores de aquisição diferentes → nunca um valor comum.
        if (! $isTransfer && $this->acquisitionLine($banks) === self::VALOR_AQUISICAO_DIFERE_LABEL) {
            $this->assertAcquisitionPerBank($modelDraft, $banks);
        }

        // The fixed closing (anexos, Multirriscos, "meras simulações", 30 days —
        // and the transferência process costs) is bound deterministically in
        // PHP, not trusted to the model.
        $draft = $this->enquadramento($isTransfer, $banks) . "\n\n"
            . $modelDraft
            . $this->closingBlock($isTransfer, count($banks), $this->hasOurInsurance($banks));

        return [
            'draft' => $draft,
            'recommendation' => $recommendation,
            'scenario_index' => (int) ($scenario['index'] ?? 0),
            'model' => $this->provider->name(),
            // LF-100233 — bancos excluídos por terem perdido a FINE de origem;
            // o controlador devolve isto para o aviso na página do processo.
            'excluded_banks' => $excludedBanks,
        ];
    }

    /**
     * Map cells that make a column a bank OFFER: only cells that come from THIS
     * bank's offer. The process seeds (loan_amount, valor_aquisicao), the
     * legacy valor_credito and per-column metadata do not.
     *
     * Revisão M-3: IMT/Imposto do Selo não dependem do banco e o editor tem a
     * ação «copiar para as outras colunas» nessa célula (e os mapas LF-1150
     * materializam o valor comum em todas as linhas); o seguro de vida é o
     * nosso, o multirriscos e o total não identificam uma oferta. Uma coluna só
     * com esses valores voltava a entrar no relatório como banco proposto. Por
     * isso é mais estrita do que o simColumnIsFilled do editor, que responde a
     * outra pergunta («esta coluna tem valores que a FINE vai substituir?»).
     */
    private const OFFER_FIELDS = [
        'prestacao', 'duracao', 'spread', 'euribor', 'estrutura_taxa',
        'outras_obrigacoes', 'custos_operacao',
    ];

    /**
     * LF-100211 (B1) — a column is an offer when at least one offer cell holds
     * something other than blank or zero (the editor saves empty totals as 0).
     */
    private function hasOffer(array $bank): bool
    {
        foreach (self::OFFER_FIELDS as $field) {
            $raw = $bank[$field] ?? null;
            if ($raw === null || trim((string) $raw) === '') {
                continue;
            }
            $n = $this->mapNumber($raw);
            if ($n === null) {
                // Revisão L-12: «-» ou «n/d» numa célula de número não é uma
                // oferta; texto só conta na estrutura da taxa, ou quando tem
                // algarismos («35 anos (420 meses)»).
                if ($field === 'estrutura_taxa' || preg_match('/\d/', (string) $raw)) {
                    return true;
                }
                continue;
            }
            if (abs($n) >= 0.005) {
                return true;
            }
        }

        return false;
    }

    /**
     * LF-100211 (B1) — the opening sentence of the real reports, written HERE
     * from the columns actually sent, so the list of banks is the same on every
     * generation.
     */
    private function enquadramento(bool $isTransfer, array $banks): string
    {
        $names = array_values(array_unique(array_filter(array_map(
            fn (array $bank) => $this->sanitize($bank['bank_name'] ?? '', 60),
            $banks
        ), fn (string $name) => $name !== '')));

        $list = count($names) > 1
            ? implode(', ', array_slice($names, 0, -1)) . ' e ' . end($names)
            : ($names[0] ?? '');

        $opening = $isTransfer
            ? 'No seguimento da sua solicitação de simulação para a transferência do seu crédito habitação, '
            : 'No seguimento da sua solicitação de simulação para o financiamento, ';

        if (count($names) > 1) {
            return $opening . "enviamos as FINEs, que demonstram as análises efetuadas pelos Bancos: {$list}.";
        }

        return $opening . 'enviamos a FINE, que demonstra a análise efetuada pelo Banco ' . ($list !== '' ? $list : 'proposto') . '.';
    }

    /**
     * Revisão C-3 — os rascunhos de Nova Aquisição traziam markdown que o prompt
     * proíbe: espaços no fim da linha (quebras de linha forçadas) e marcadores
     * «- Banco X:» no início da linha (e, revisão T-2, títulos, negrito e
     * backticks). Corre ANTES das guardas. No email ficam linhas simples. Um hífen a
     * meio da linha («Banco CGD - 135.000,00€») não é tocado.
     */
    private function withoutMarkdownResidue(string $draft): string
    {
        $draft = (string) preg_replace('/[ \t\x{00A0}]+$/mu', '', $draft);
        // Revisão T-2: títulos («### Banco CGD»), **negrito**, __negrito__ e
        // `código`. Um * ou _ sozinho (dentro de uma palavra) fica.
        $draft = (string) preg_replace('/^[ \t]*#{1,6}[ \t]+/mu', '', $draft);
        $draft = (string) preg_replace('/\*\*(?=\S)(.+?)(?<=\S)\*\*/u', '$1', $draft);
        $draft = (string) preg_replace('/(?<![\p{L}\p{N}_])__(?=\S)(.+?)(?<=\S)__(?![\p{L}\p{N}_])/u', '$1', $draft);
        $draft = str_replace('`', '', $draft);

        return (string) preg_replace('/^[ \t]*[-*\x{2022}][ \t]+/mu', '', $draft);
    }

    /**
     * Drop an enquadramento sentence the model wrote anyway (it is told not
     * to), when the text starts with the formula.
     *
     * Revisão M-2: a versão anterior ia, em modo /s, até ao primeiro fim de
     * frase seguido de maiúscula OU ao fim do texto — com uma lista ou uma
     * continuação em minúscula apagava os parágrafos dos bancos e o rascunho
     * passava. Agora: só a PRIMEIRA linha, até ao primeiro `.`/`!`/`?` seguido
     * de espaço (ou `:` no fim da linha, ou o fim da linha), e NUNCA por cima de
     * um algarismo — com um número antes do fim da frase não se tira nada.
     */
    private function withoutModelEnquadramento(string $draft): string
    {
        if (! preg_match('/\A\s*No seguimento da sua solicitação/u', $draft)) {
            return $draft;
        }

        $start = strlen($draft) - strlen(ltrim($draft));
        $newline = strpos($draft, "\n", $start);
        $line = substr($draft, $start, $newline === false ? null : $newline - $start);

        // Revisão R-3: o fim da primeira frase é um `.`/`!`/`?` seguido de
        // espaço (ou do fim da linha) que NÃO fecha uma abreviatura — uma letra
        // sozinha («S.A.», «n.º») ou Lda, Sr, Sra, Dr, Dra, ex, etc. Sem fim de
        // frase, conta a linha inteira (revisão R-7).
        // Revisão Q-4: `;` também fecha a frase — «enviamos a FINE da CGD; o BPI
        // ainda não respondeu…» saía inteira.
        $sentence = $line;
        if (preg_match_all('/[.!?;](?=\s|$)/u', $line, $ends, PREG_OFFSET_CAPTURE)) {
            foreach ($ends[0] as [, $offset]) {
                if (preg_match('/(?:^|[^\p{L}])(?:\p{L}|Lda|Sr|Sra|Dr|Dra|ex|etc)$/iu', substr($line, 0, $offset))) {
                    continue;
                }
                $sentence = substr($line, 0, $offset + 1);
                break;
            }
        }

        // Nunca por cima de um algarismo (revisão M-2).
        if (preg_match('/\d/', $sentence)) {
            return $draft;
        }

        // Revisão Q-4: uma frase com uma negação ou uma recusa («não enviamos a
        // FINE do BPI porque o banco recusou o crédito») é conteúdo, não a fórmula.
        if (preg_match('/(?<!\p{L})n[ãa]o(?!\p{L})|recus/u', mb_strtolower($sentence))) {
            return $draft;
        }

        // Revisão R-3: só sai a FÓRMULA — a frase que o sistema já escreve
        // («… enviamos a(s) FINE(s) …») ou uma introdução de lista terminada em
        // «:» («… seguem os valores:»). Uma primeira frase com conteúdo próprio
        // («… ambas em taxa mista e sem comissão de dossier») fica para a GC.
        $flat = $this->norm($sentence);
        $isFormula = (str_contains($flat, 'enviamos') && str_contains($flat, 'fine'))
            || str_ends_with(rtrim($sentence), ':');
        if (! $isFormula) {
            return $draft;
        }

        return ltrim(substr($draft, $start + strlen($sentence)));
    }

    /**
     * Separate the Transferência «ATUAL» pseudo-column (the client's current
     * loan) from the proposed bank columns.
     *
     * @return array{0: ?array, 1: array} [currentLoanRow|null, proposedBanks]
     */
    private function splitCurrentLoan(array $scenario): array
    {
        $current = null;
        $banks = [];

        foreach ($scenario['banks'] ?? [] as $bank) {
            if ($this->isCurrentLoanColumn($bank['bank_name'] ?? null)) {
                $current = $current ?? $bank;
                continue;
            }
            $banks[] = $bank;
        }

        return [$current, $banks];
    }

    /**
     * Whether a map column header denotes the client's CURRENT loan rather
     * than a bank offer. Exact «ATUAL» matches via the canonical pseudo-bank;
     * additionally, ANY header containing the token "atual" (review 28/08: a
     * GC renames the column to "BCP ATUAL" to note which bank holds the loan)
     * is the baseline — because BankNameMatcher canonicalizes "BCP ATUAL" to
     * the BCP bank and would turn the client's current loan into a competing
     * offer (and the savings baseline is lost).
     *
     * The rule lives in BankNameMatcher::isCurrentLoan() so the FINE
     * suggestion endpoint and the JS editor apply the exact same token test
     * (SimBankMatchParityTest pins it on both sides).
     */
    private function isCurrentLoanColumn(?string $name): bool
    {
        return BankNameMatcher::isCurrentLoan($name);
    }

    /**
     * Transferência vs aquisição variant. The process's own financing_type is
     * authoritative; the presence of the «ATUAL» column (which only Transferência
     * maps have) covers processes where the type was never filled in.
     */
    private function isTransfer(Proposal $proposal, bool $hasCurrentColumn): bool
    {
        $type = (string) ($proposal->proposalDetails?->financing_type ?? '');

        return $type === 'Transferência' || $hasCurrentColumn;
    }

    /**
     * Lowest recurring monthly cost among the PROPOSED banks, WITHIN one
     * scenario. Audit metadata only (never written into the draft). Returns
     * null when no bank has a comparable number.
     *
     * @return array{bank_name: string, scenario_index: int, scenario_label: ?string, monthly_total: float}|null
     */
    private function ruleBasedRecommendation(array $scenario, array $banks): ?array
    {
        $best = null;

        foreach ($banks as $bank) {
            $total = $this->monthlyTotal($bank);
            if ($total === null) {
                continue;
            }
            if ($best === null || $total < $best['monthly_total']) {
                $best = [
                    'bank_name' => (string) ($bank['bank_name'] ?? ''),
                    'scenario_index' => (int) ($scenario['index'] ?? 0),
                    // type_label is only present once #190 lands; fall back to name.
                    'scenario_label' => $scenario['type_label'] ?? $scenario['name'] ?? null,
                    'monthly_total' => $total,
                ];
            }
        }

        return $best;
    }

    /**
     * Comparable RECURRING monthly cost of a bank row from the approved map.
     *
     * Primary: the map's `despesas_totais`, stored as simTotalValue(...,"mensal")
     * = prestação + seguro de vida + multirriscos (recurring only) — the app's
     * own monthly total. Fallback (when that cell is empty): the same recurring
     * sum recomputed from its parts. The one-off escritura costs
     * (outras_obrigacoes = "Custos Contratuais", custos_operacao = "DPA") are
     * NEVER added — adding a one-off to a monthly total would name the wrong
     * bank. Mirrors SIM_TOTAL_KEYS in resources/js/lib/simulationMap.js.
     */
    private function monthlyTotal(array $bank): ?float
    {
        $despesas = $this->mapNumber($bank['despesas_totais'] ?? null);
        if ($despesas !== null && $despesas > 0) {
            return $despesas;
        }

        // Recurring monthly parts only — NO outras_obrigacoes / custos_operacao.
        $parts = array_map(
            fn ($key) => $this->mapNumber($bank[$key] ?? null) ?? 0.0,
            ['prestacao', 'seguro_vida', 'multirriscos'],
        );
        $sum = array_sum($parts);

        return $sum > 0 ? $sum : null;
    }

    /**
     * The strict system prompt: the structure of the REAL manual reports
     * (calibration 28/08) plus the hard rules, so a drifting model cannot
     * reintroduce the forbidden output.
     */
    public function systemPrompt(bool $hasLifeInsurance = true): string
    {
        $prompt = <<<'PROMPT'
És a Mida, a assistente da L&F Imóvida. Escreves o RASCUNHO do relatório de
simulações que segue por email ao cliente de um processo de crédito à
habitação. Português de Portugal, tom formal simples, PROSA CORRIDA de email —
sem tabelas, sem markdown, sem títulos; a única lista permitida é a dos custos
de escritura, uma linha por banco, sem marcadores. O texto é um RASCUNHO — a Gestora de Crédito
revê-o e edita-o antes de qualquer envio.

FONTE DOS DADOS — REGRA ABSOLUTA:
Recebes UM CENÁRIO do MAPA DE SIMULAÇÕES JÁ APROVADO pela Gestora de Crédito.
Usas EXCLUSIVAMENTE os valores desse cenário. NUNCA inventes, estimes ou
acrescentes números que não estejam no mapa. Se um valor não estiver no mapa,
OMITE a frase correspondente — não a substituas por estimativas nem por
espaços em branco. Não tens acesso à FINE em PDF e não deves referir-te a ela
como fonte de números — os números que valem são os que a Gestora validou no
mapa.

REGRAS OBRIGATÓRIAS (não as podes violar):
1. (D2) NADA de projeções de prestação futura em taxa variável. NUNCA calcules
   nem apresentes uma prestação futura. NUNCA somes a TAN/Euribor ao spread para
   inventar uma taxa (ex.: NÃO escrevas "3,20 + 0,90 = 4,10%"). Descreve APENAS o
   spread e a ESTRUTURA da taxa por palavras. A prestação que podes mencionar é
   só a que consta do mapa como valor atual.
2. (Linha 340) O seguro de vida da FINE do banco é IGNORADO. O seguro de vida
   do mapa é o NOSSO (simulador Real Vida / L&F) —
   é UM valor mensal, nunca o do banco.
   Usa o valor e o rótulo de seguro de vida EXATAMENTE como aparecem no
   cenário que recebes — se o rótulo disser "proveniência não confirmada", NÃO
   afirmes que é o nosso; apresenta o valor com a nota "(a confirmar pela
   Gestora de Crédito)".
3. NUNCA recomendes, aconselhes, compares qualitativamente ou ordenes bancos
   ("recomendamos", "o melhor banco", "a opção mais vantajosa"…). O relatório é
   uma apresentação FACTUAL — a escolha é do cliente.
   NÃO inventes critérios por tipo de cliente (perfil, idade, apetência ao
   risco, etc.). A única comparação permitida é, em transferência, a DIFERENÇA
   DE PRESTAÇÃO face à situação atual que o sistema já calculou.
4. Os custos marcados como "custo único" (escritura) NUNCA podem ser
   apresentados como mensais.
5. Em transferência, usa APENAS a diferença de prestação CALCULADA PELO SISTEMA
   que recebes nos dados — nunca faças tu a subtração nem outra aritmética. Essa
   diferença compara PRESTAÇÕES e mais nada: NÃO lhe chames "poupança", nem
   "poupança mensal", nem digas que o cliente passa a pagar menos X por mês. Os
   seguros não entram nela, e a coluna «ATUAL» do mapa não traz o que o cliente
   paga hoje de seguros, por isso a poupança total é desconhecida. A linha diz
   o sentido: com INFERIOR escreve "uma prestação inferior em X€", com SUPERIOR
   "uma prestação superior em X€", com IGUAL "a mesma prestação" — ou, em
   qualquer caso, "uma diferença de prestação de X€". Se a linha disser que a
   comparação NÃO foi fornecida, NÃO compares a prestação desse banco com a
   atual, nem por palavras nem com números.
6. RÓTULOS: cada valor chega numa linha com o seu rótulo e SÓ pode ser usado
   com o significado EXATO desse rótulo — NUNCA apresentes o número de uma
   linha sob outro conceito (uma prestação nunca é o montante do empréstimo,
   um seguro nunca é a prestação, e vice-versa). O montante de empréstimo de
   um banco vem SÓ da linha "Valor do empréstimo (deste banco)"; a prestação
   vem SÓ da linha "Prestação mensal (valor atual do mapa)"; o prazo vem SÓ da
   linha "Prazo / duração". Uma linha marcada "(em falta no mapa…)" significa
   que esse dado NÃO existe: OMITE por completo a parte da frase
   correspondente e reformula a frase para ficar gramaticalmente completa —
   NUNCA deixes uma cláusula pendurada (ex.: "com uma prestação mensal,") nem
   preenchas o vazio com um número de outra linha.
7. NADA DE ARITMÉTICA — NUNCA. Não somes, subtraias, multipliques nem dividas
   valores do mapa; cada número que escreves tem de ser um número que
   recebeste, copiado tal e qual. Qualquer total ou subtotal de que precises
   JÁ vem calculado pelo sistema numa linha própria. Exemplo de ERRO real que
   é sempre rejeitado: com "Custos Contratuais: 202,80€" e "DPA: 915,00€",
   escrever "1.117,80€" (a soma das duas células) — mesmo sendo a soma da
   mesma coluna, é um número que NÃO recebeste; a linha "Valor aproximado a
   pagar de Escritura" já traz esse total feito. Um rascunho com um número que
   não consta dos dados é rejeitado e tens de o escrever de novo.

ESTRUTURA DO EMAIL (segue-a por esta ordem; omite o que não tiver dados):
1. Enquadramento: NÃO o escrevas. A frase "No seguimento da sua solicitação de
   simulação…", com a lista dos bancos propostos, é posta pelo sistema antes do
   teu texto — os bancos são exatamente os que recebes em BANCOS PROPOSTOS.
2. Só em AQUISIÇÃO: o valor de aquisição. Com a linha "VALOR DE AQUISIÇÃO (igual
   em todos os bancos…)", escreve-o UMA vez ("Valor de Aquisição: 350.000€"). Com
   a linha "VALOR DE AQUISIÇÃO: DIFERENTE entre bancos…", NUNCA escrevas um valor
   de aquisição comum: indica o de cada banco no parágrafo desse banco ("No Banco
   X, com um valor de aquisição de N€, …").
3. UM parágrafo por banco proposto, fórmula fixa: o montante de empréstimo
   simulado pelo Banco X, a prestação mensal, o prazo da simulação e a
   ESTRUTURA da taxa POR EXTENSO (ex.: "com uma taxa mista, fixa durante 2 anos
   a 2,8%, passando depois a taxa variável indexada à Euribor a 6 meses com um
   spread de 0,75%").
4. Só em AQUISIÇÃO: os custos de escritura por banco, em lista curta ("O valor
   aproximado a pagar de Escritura é o seguinte:" seguido de uma linha por banco, "Banco X: N€", sem marcador),
   apenas para os bancos com valor no mapa. O N€ de cada banco é EXATAMENTE o
   valor da linha "Valor aproximado a pagar de Escritura" desse banco — já vem
   somado pelo sistema; NUNCA o calcules tu a partir das parcelas (regra 7).
   Se essa linha não existir para um banco, omite esse banco da lista. O
   rótulo dessa linha diz QUAIS as parcelas que entraram na soma: se disser
   "APENAS ...", NÃO afirmes nem sugiras que o valor cobre a outra parcela.
   Esse valor NÃO inclui IMT nem Imposto do Selo. Se constar do mapa, os
   impostos (IMT e Imposto do Selo) sobre o valor de aquisição vão numa frase
   À PARTE, como valor adicional — nunca somados ao de Escritura nem descritos
   como se já lá estivessem dentro.
__REGRA_SEGURO_VIDA__
6. Só em TRANSFERÊNCIA: a comparação com a situação atual — a prestação atual, a
   prestação proposta e a diferença de prestação calculada pelo sistema, SÓ para
   os bancos que a tenham (regra 5: é uma diferença de PRESTAÇÕES, nunca uma
   "poupança"; sem essa linha não há comparação).
   Se o nome do banco atual não constar dos dados, escreve "no banco atual".
NÃO escrevas saudação: NUNCA comeces com "Caro(a) Cliente", "Cara Cliente",
"Caros Clientes", "Exmo(a). Sr(a)." nem qualquer outro cumprimento — o modelo de
email que envia o relatório já sauda o cliente, e uma saudação no rascunho
ficaria duplicada. O teu texto começa DIRETAMENTE no ponto 2 da estrutura (em
transferência, no ponto 3) — o enquadramento já está escrito pelo sistema.
NÃO escrevas fecho, despedida, assinatura nem referências aos anexos — o fecho
(anexos, Seguro Multirriscos, validade de 30 dias) é acrescentado
automaticamente pelo sistema a seguir ao teu texto.

Devolve APENAS o texto do email, sem JSON, sem blocos de código markdown.
PROMPT;

        return str_replace('__REGRA_SEGURO_VIDA__', $hasLifeInsurance ? self::REGRA_SEGURO_VIDA : self::REGRA_SEM_SEGURO_VIDA, $prompt);
    }

    /**
     * The user turn: a compact, sanitized, faithful serialization of ONE
     * approved scenario — process type, the current-loan baseline (transfer),
     * the proposed banks, and the PRE-COMPUTED monthly savings. Every value is
     * sanitized (newlines stripped, length capped) because map cells are
     * FINE-prefilled from an uploaded PDF and a crafted value could otherwise
     * forge prompt sections (injection).
     */
    private function userPrompt(array $scenario, array $banks, ?array $current, bool $isTransfer): string
    {
        $label = $this->sanitize($scenario['type_label'] ?? $scenario['name'] ?? ('Cenário ' . (((int) ($scenario['index'] ?? 0)) + 1)), 80);
        $lines = [
            'TIPO DE PROCESSO: ' . ($isTransfer ? 'Transferência de crédito habitação' : 'Aquisição (crédito à habitação)'),
            "CENÁRIO APROVADO (fonte única dos números): {$label}",
            '',
        ];

        $currentPrestacao = $current ? $this->mapNumber($current['prestacao'] ?? null) : null;

        if ($isTransfer && $current !== null) {
            $lines[] = 'SITUAÇÃO ATUAL DO CLIENTE (coluna «ATUAL» do mapa — o empréstimo que o cliente tem hoje, NÃO é uma proposta):';
            foreach ($this->rowLines($this->rowsFor($current, includeAcquisition: false)) as $line) {
                $lines[] = $line;
            }
            $lines[] = '';
        }

        if (! $isTransfer) {
            $acquisition = $this->acquisitionLine($banks);
            if ($acquisition !== null) {
                $lines[] = $acquisition;
                $lines[] = '';
            }
        }

        $lines[] = 'BANCOS PROPOSTOS:';
        // LF-100380: duas propostas do mesmo banco («CGD» e «CGD – Aquisição +
        // obras») são duas colunas. O texto tem de dizer de qual fala, pelo
        // nome exato da coluna — senão o valor de uma parece ser da outra.
        $byBank = [];
        foreach ($banks as $bank) {
            $byBank[BankNameMatcher::canonical((string) ($bank['bank_name'] ?? ''))][] = $this->sanitize($bank['bank_name'] ?? '', 60);
        }
        foreach ($byBank as $code => $names) {
            if ($code !== '' && count($names) > 1) {
                // Sem algarismos próprios: um número na linha passava a ser um
                // número «do mapa» para o assertNumericProvenance (revisão r3 N3).
                $lines[] = 'Atenção: há mais do que uma proposta do mesmo banco (' . implode(' e ', array_map(fn ($n) => "«{$n}»", $names)) . '). Refere cada uma SEMPRE pelo nome exato da coluna.';
            }
        }
        foreach ($banks as $bank) {
            $lines[] = '- Banco: ' . $this->sanitize($bank['bank_name'] ?? 's/ nome', 60);
            foreach ($this->rowLines($this->rowsFor($bank, includeAcquisition: ! $isTransfer)) as $line) {
                $lines[] = $line;
            }

            // Pre-computed difference vs the current instalment (rule 5): the
            // model never does arithmetic. Only a real, positive one is stated.
            //
            // It is a PRESTAÇÃO-to-PRESTAÇÃO difference and the label now says
            // so. It used to be injected as "Poupança mensal", while the
            // bank-choice page the same email links to totals prestação +
            // seguro de vida + multirriscos. On this file's own canonical
            // example (ATUAL 1.051,51€, CGD 951,59€, CGD seguro de vida
            // 30,34€) the email said 99,92€/mês and the page implied
            // 69,58€/mês — two numbers, one word, no authority.
            //
            // The prestação-only definition is the one kept, because it is the
            // only one that can be computed honestly: the «ATUAL» column
            // carries the client's current instalment but NOT what they pay
            // today for life and multirisk cover, so a total-to-total saving
            // would be comparing a complete column against an incomplete one —
            // the very H1 error this batch removes. And the page no longer
            // offers the rival figure: with H1 the ATUAL column has no
            // comparable total at all while its insurance cells are blank.
            //
            // LF-100211 (T1): a linha só era enviada quando a prestação
            // proposta era MENOR. O prompt continua a pedir a comparação, por
            // isso num processo com a proposta igual ou superior (processo 263,
            // stress test 10/09) o modelo subtraía sozinho e a guarda rejeitava
            // o rascunho 3 em 3 vezes. Agora vai SEMPRE uma linha: a diferença
            // em valor absoluto com o sentido dito por extenso, ou a proibição
            // explícita quando falta uma das prestações.
            if ($isTransfer) {
                $lines[] = '    ' . $this->prestacaoComparisonLine(
                    $currentPrestacao,
                    $this->mapNumber($bank['prestacao'] ?? null),
                );
            }
        }
        $lines[] = '';
        $lines[] = 'Escreve o rascunho do email seguindo TODAS as regras e a estrutura do sistema.';

        return implode("\n", $lines);
    }

    /**
     * Revisão C-2 — a linha do Valor de Aquisição de uma aquisição: comum (com o
     * valor) quando todos os bancos que o têm têm o MESMO — um banco sem valor não
     * contradiz os outros; senão a instrução de o dar por banco. null quando
     * nenhum banco o tem.
     */
    private function acquisitionLine(array $banks): ?string
    {
        $values = array_map(fn (array $bank) => $this->mapNumber($bank['valor_aquisicao'] ?? null), $banks);
        $known = array_values(array_filter($values, fn (?float $value) => $value !== null));
        if ($known === []) {
            return null;
        }

        $distinct = array_unique(array_map(fn (float $value) => number_format($value, 2, '.', ''), $known));
        if (count($distinct) === 1) {
            foreach ($banks as $i => $bank) {
                if ($values[$i] !== null) {
                    return self::VALOR_AQUISICAO_COMUM_LABEL . ': ' . $this->sanitize($bank['valor_aquisicao'], 60);
                }
            }
        }

        return self::VALOR_AQUISICAO_DIFERE_LABEL;
    }

    /**
     * Revisão C-2 / T-1 / U-1 — com valores de aquisição diferentes, cada
     * «valor de aquisição N» do rascunho tem de ser o valor do(s) banco(s) a que
     * se refere. O banco resolve-se por esta ordem:
     *  1. os bancos da mesma frase (todos têm de bater, revisão V-3); senão um só
     *     banco na mesma linha ou no mesmo parágrafo — o parágrafo nunca vale
     *     para uma linha que é só o valor («Valor de Aquisição: N€», V-2);
     *  2. numa linha sem banco, um título logo acima («Banco CA:», ou só o nome);
     *  3. senão, os parágrafos de banco que se lhe seguem — uma linha sem banco a
     *     seguir a uma de banco é a continuação do parágrafo (V-2) — até à
     *     próxima menção do valor de aquisição, a um bloco sem banco depois de
     *     uma linha em branco, a uma linha com vários bancos ou a uma
     *     introdução «…:»; N tem de ser o valor de TODOS esses bancos;
     *  4. senão, a linha anterior com um só banco (o valor no fim do bloco).
     * Os bancos contam pelo nome da coluna ou pelos aliases do BankNameMatcher;
     * um «Caixa» sozinho não é nenhum. Sem banco, lê-se como um valor comum. Na
     * dúvida rejeita-se: a GC gera de novo, e um número errado em silêncio
     * chegava ao cliente.
     *
     * Chrome (staging ccd1ba9a9, processo 214): «Valor de Aquisição: 250.000€»
     * numa linha própria antes do parágrafo do banco. Revisão U-1: aceitar quando
     * o banco anterior OU o seguinte batia deixava passar 260.000€ por cima do
     * parágrafo do BPI (100.000€).
     */
    private function assertAcquisitionPerBank(string $modelDraft, array $banks): void
    {
        $lines = preg_split('/\R/u', $modelDraft);
        $paragraphOf = [];
        $paragraphs = [];
        foreach ($lines as $i => $line) {
            if (trim($line) === '') {
                continue;
            }
            $current = isset($paragraphOf[$i - 1]) ? $paragraphOf[$i - 1] : count($paragraphs);
            $paragraphs[$current][] = $line;
            $paragraphOf[$i] = $current;
        }

        foreach ($lines as $i => $line) {
            if (! isset($paragraphOf[$i])) {
                continue;
            }
            foreach (preg_split('/[.!?;](?=\s)/u', $line) as $sentence) {
                $amount = $this->acquisitionAmount($sentence);
                if ($amount === []) {
                    continue;
                }

                $resolved = $this->acquisitionBanks($lines, $i, $sentence, implode("\n", $paragraphs[$paragraphOf[$i]]), $banks);
                if ($resolved === null) {
                    throw new RuntimeException('A Mida escreveu um Valor de Aquisição comum, mas o valor difere entre bancos — o rascunho foi rejeitado. Gera o rascunho de novo.');
                }

                foreach ($resolved as $index) {
                    $matches = false;
                    // LF-100380: «CGD» sozinho, com duas propostas da CGD no
                    // mapa, pode ser qualquer uma delas — o valor tem de ser o
                    // de uma das colunas desse banco (nunca um valor inventado).
                    // …e, quando a mesma menção designou várias colunas do mesmo
                    // banco (todas renomeadas, «CGD» sozinho), qualquer uma delas.
                    $code = BankNameMatcher::canonical((string) ($banks[$index]['bank_name'] ?? ''));
                    $group = array_filter($resolved, fn ($i) => BankNameMatcher::canonical((string) ($banks[$i]['bank_name'] ?? '')) === $code);
                    foreach (array_unique(array_merge($this->sameBankColumns($banks, $index), count($group) > 1 ? $group : [])) as $sibling) {
                        $value = $this->mapNumber($banks[$sibling]['valor_aquisicao'] ?? null);
                        foreach ($amount as $candidate) {
                            $matches = $matches || ($value !== null && abs($value - $candidate) < 0.005);
                        }
                    }
                    if (! $matches) {
                        throw new RuntimeException('A Mida escreveu um Valor de Aquisição que não é o do Banco '
                            . $this->sanitize($banks[$index]['bank_name'] ?? '', 60)
                            . ' no mapa — o rascunho foi rejeitado. Gera o rascunho de novo.');
                    }
                }
            }
        }
    }

    /**
     * Revisão U-1 / V-2 / V-3 — os bancos cujo Valor de Aquisição a frase da
     * linha $i afirma (todos têm de bater), pela ordem de assertAcquisitionPerBank;
     * null sem banco.
     */
    private function acquisitionBanks(array $lines, int $i, string $sentence, string $paragraph, array $banks): ?array
    {
        // 1. Os bancos da mesma frase — todos (V-3: «No CA e no Bankinter, com um valor de aquisição de 250.000€»).
        $inSentence = $this->banksNamedIn($sentence, $banks);
        if ($inSentence !== []) {
            return $inSentence;
        }
        $inLine = $this->banksNamedIn($lines[$i], $banks);
        if (count($inLine) === 1) {
            return $inLine;
        }
        if ($inLine !== []) {
            return null;
        }
        // V-2: uma linha que é só o valor não herda o banco das linhas do parágrafo abaixo dela.
        if (count(preg_split('/\s+/u', trim($lines[$i]))) > 6) {
            $inParagraph = $this->banksNamedIn($paragraph, $banks);
            if (count($inParagraph) === 1) {
                return $inParagraph;
            }
        }

        $previous = null;
        for ($j = $i - 1; $j >= 0; $j--) {
            if (trim($lines[$j]) !== '') {
                $previous = $lines[$j];
                break;
            }
        }

        // 2. Um título logo acima.
        if ($previous !== null && $this->isBankHeading($previous, $banks)) {
            return $this->banksNamedIn($previous, $banks);
        }

        // 3. Os parágrafos de banco que se seguem (V-2: com ou sem linhas em branco,
        //    e com a continuação do parágrafo numa linha sem banco).
        $run = [];
        $crossedBlank = false;
        for ($j = $i + 1; $j < count($lines); $j++) {
            $trimmed = trim($lines[$j]);
            if ($trimmed === '') {
                $crossedBlank = true;
                continue;
            }
            if (preg_match('/valor\s+de\s+aquisi/iu', $lines[$j])) {
                break;
            }
            $named = $this->banksNamedIn($lines[$j], $banks);
            if (count($named) > 1 || ($named === [] && str_ends_with($trimmed, ':'))) {
                break;
            }
            if ($named === []) {
                // Continuação do parágrafo do banco; um bloco sem banco acaba a sequência.
                if ($run === [] || $crossedBlank) {
                    break;
                }
                continue;
            }
            $run[] = $named[0];
            $crossedBlank = false;
        }
        if ($run !== []) {
            return array_values(array_unique($run));
        }

        // 4. A linha anterior com um só banco.
        $named = $previous === null ? [] : $this->banksNamedIn($previous, $banks);

        return count($named) === 1 ? $named : null;
    }

    /** Revisão U-1 — «Banco CA:» ou só o nome do banco: curta, um só banco. */
    private function isBankHeading(string $line, array $banks): bool
    {
        $named = $this->banksNamedIn($line, $banks);
        $trimmed = trim($line);
        if (count($named) !== 1 || count(preg_split('/\s+/u', $trimmed)) > 8) {
            return false;
        }

        return str_ends_with($trimmed, ':')
            || in_array(BankNameMatcher::normalize($trimmed), $this->bankForms($banks[$named[0]]), true);
    }

    /**
     * Revisão C-2 / F-1 / V-1 — o valor que a frase DÁ como Valor de Aquisição
     * (as leituras do número), ou [] quando não dá nenhum:
     *  - F-1: «os impostos … sobre o valor de aquisição» (imposto, IMT, Selo ou
     *    taxa antes, na mesma oração) não é um Valor de Aquisição;
     *  - V-1: é o primeiro montante depois da frase, na mesma frase, desde que
     *    entre os dois não haja o rótulo de outro valor (prestação, montante,
     *    empréstimo, impostos, comissão, custos, seguro, TAN, spread, prazo…).
     *    Um banco pelo meio («O valor de aquisição do Banco BPI é de 250.000€»)
     *    não impede — resolve o banco. A janela «colada» da F-2 dava estas frases
     *    como «sem valor» e deixava passar números errados. «…para o mesmo valor
     *    de aquisição, com uma prestação mensal de 372,13€» continua sem valor;
     *  - ou um montante logo antes («250.000€ de valor de aquisição»).
     * Montante: um número seguido de €/EUR/euros ou com 4+ algarismos («24 meses»
     * não é).
     */
    private function acquisitionAmount(string $sentence): array
    {
        $phrase = 'valor\s+de\s+aquisi\p{L}*';
        if (! preg_match("/{$phrase}/iu", $sentence, $mention, PREG_OFFSET_CAPTURE)) {
            return [];
        }
        $clauses = preg_split('/[,;:]/u', substr($sentence, 0, $mention[0][1]));
        if (preg_match('/impost|\bimt\b|\bselo\b|\btaxa/u', $this->norm((string) end($clauses)))) {
            return [];
        }

        $number = '(?<![\p{L}\d])(?:\d{1,3}(?:[ \x{00A0}\x{202F}]\d{3})+(?:[.,]\d+)?|\d[\d.,\x{00A0}\x{202F}]*)';
        $after = substr($sentence, $mention[0][1] + strlen($mention[0][0]));
        if (preg_match_all("/{$number}(?=(\s*(?:€|EUR\b|euros?\b))?)/iu", $after, $numbers, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($numbers as $match) {
                [$raw, $offset] = $match[0];
                $isAmount = ($match[1][0] ?? '') !== '' || strlen((string) preg_replace('/\D/', '', $raw)) >= 4;
                if (! $isAmount) {
                    continue;
                }
                if (preg_match('/presta|mensalidade|montante|emprest|financiamento|impost|\bimt\b|\bselo\b|comiss|\bcustos?\b|despesa|seguro|\btan\b|\btaeg\b|spread|prazo/u', $this->norm(substr($after, 0, $offset)))) {
                    break;
                }

                return $this->numberCandidates($raw);
            }
        }

        $before = "/({$number})\s*(?:€|EUR|euros?)?\s+de\s+{$phrase}/iu";

        return preg_match($before, $sentence, $found) ? $this->numberCandidates($found[1]) : [];
    }

    /**
     * LF-100380 — as colunas que uma menção da coluna $index pode designar: ela
     * própria e, quando é a coluna PRINCIPAL de um banco com mais propostas no
     * mapa (a menção foi só «CGD»), também as outras colunas desse banco. Uma
     * coluna de proposta a mais («CGD – Obras») só responde por si.
     */
    private function sameBankColumns(array $banks, int $index): array
    {
        $name = (string) ($banks[$index]['bank_name'] ?? '');
        $code = BankNameMatcher::canonical($name);
        if ($code === '' || ! isset(BankNameMatcher::lookup()[BankNameMatcher::normalize($name)])) {
            return [$index];
        }
        $out = [];
        foreach ($banks as $i => $bank) {
            if (BankNameMatcher::canonical((string) ($bank['bank_name'] ?? '')) === $code) {
                $out[] = $i;
            }
        }

        return $out;
    }

    /** LF-100380 — o banco tem uma coluna cujo cabeçalho é SÓ o banco («CGD»)? */
    private function bankHasBareColumn(array $banks, string $code): bool
    {
        foreach ($banks as $bank) {
            $name = (string) ($bank['bank_name'] ?? '');
            if (BankNameMatcher::canonical($name) === $code && isset(BankNameMatcher::lookup()[BankNameMatcher::normalize($name)])) {
                return true;
            }
        }

        return false;
    }

    /** Revisão C-2 — o nome da coluna e os aliases do BankNameMatcher, normalizados. */
    private function bankForms(array $bank): array
    {
        $name = (string) ($bank['bank_name'] ?? '');
        $forms = [BankNameMatcher::normalize($name)];
        foreach (BankNameMatcher::ALIASES[BankNameMatcher::canonical($name)] ?? [] as $alias) {
            $forms[] = BankNameMatcher::normalize($alias);
        }

        return array_values(array_filter(array_unique($forms)));
    }

    /**
     * Revisão C-2 — índices dos bancos nomeados no texto, pelo nome da coluna ou por um alias.
     *
     * LF-100380: duas ofertas do mesmo banco são duas colunas («CGD» e «CGD –
     * Aquisição + obras») e o «cgd» da primeira está DENTRO do nome da segunda.
     * Uma menção só conta para um banco quando não faz parte de uma menção mais
     * longa de outra coluna — senão «CGD – Aquisição + obras» nomeava as duas e
     * o valor de aquisição de uma era exigido à outra.
     */
    private function banksNamedIn(string $text, array $banks): array
    {
        $flat = ' ' . BankNameMatcher::normalize($text) . ' ';
        // Uma coluna de oferta a mais («CGD – Aquisição + obras») ao lado de
        // outra do mesmo banco só responde pelo seu nome completo: «CGD» ou
        // «Caixa Geral» sozinhos são a coluna principal do banco.
        $canonicals = array_map(fn (array $bank) => BankNameMatcher::canonical((string) ($bank['bank_name'] ?? '')), $banks);
        $shared = array_count_values(array_filter($canonicals, fn ($c) => $c !== ''));
        // [índice do banco, início, fim] de cada menção encontrada.
        $spans = [];
        foreach ($banks as $index => $bank) {
            $own = BankNameMatcher::normalize((string) ($bank['bank_name'] ?? ''));
            // Só quando o banco TEM uma coluna que é só o banco («CGD»): com as
            // duas renomeadas («CGD – Aquisição» / «CGD – Aquisição + obras»),
            // «CGD» sozinho pode ser qualquer uma (revisão r10 F3).
            $isExtraOffer = ($shared[$canonicals[$index]] ?? 0) > 1 && $own !== '' && ! isset(BankNameMatcher::lookup()[$own])
                && $this->bankHasBareColumn($banks, $canonicals[$index]);
            foreach ($isExtraOffer ? [$own] : $this->bankForms($bank) as $form) {
                $needle = ' ' . $form . ' ';
                for ($at = strpos($flat, $needle); $at !== false; $at = strpos($flat, $needle, $at + 1)) {
                    $spans[] = [$index, $at, $at + strlen($needle)];
                }
            }
        }

        $found = [];
        foreach ($spans as [$index, $start, $end]) {
            if (in_array($index, $found, true)) {
                continue;
            }
            $inside = false;
            foreach ($spans as [$other, $otherStart, $otherEnd]) {
                if ($other !== $index && $otherStart <= $start && $otherEnd >= $end && ($otherEnd - $otherStart) > ($end - $start)) {
                    $inside = true;
                    break;
                }
            }
            if (! $inside) {
                $found[] = $index;
            }
        }
        sort($found);

        return $found;
    }

    /** INFERIOR / SUPERIOR / IGUAL da prestação proposta face à atual; null sem as duas. */
    private function prestacaoDirection(?float $current, ?float $proposed): ?string
    {
        if ($current === null || $proposed === null) {
            return null;
        }

        $diff = round($current - $proposed, 2);

        return match (true) {
            abs($diff) < 0.005 => 'IGUAL',
            $diff > 0 => 'INFERIOR',
            default => 'SUPERIOR',
        };
    }

    /**
     * LF-100211 (T1) — a comparação de UM banco com a prestação atual, sempre
     * calculada aqui: diferença em valor absoluto + sentido (INFERIOR, SUPERIOR
     * ou IGUAL), nunca «poupança». Sem as duas prestações, a proibição.
     */
    private function prestacaoComparisonLine(?float $current, ?float $proposed): string
    {
        if ($current === null || $proposed === null) {
            return self::SEM_COMPARACAO_LABEL;
        }

        $diff = round($current - $proposed, 2);
        $direction = $this->prestacaoDirection($current, $proposed);

        return self::DIFERENCA_PRESTACAO_LABEL . ': '
            . $this->money(abs($diff))
            . ' (de ' . $this->money($current)
            . ' para ' . $this->money($proposed) . ')'
            . " — prestação proposta {$direction} à atual";
    }

    /**
     * The FIXED-FORMULA fields of the per-bank paragraph (montante, prestação,
     * prazo). These are the fields whose ABSENCE the model must see spelled
     * out: staging 28/08 (proposal 131) proved that silently skipping a missing
     * montante makes the model absorb the nearest loan-ish number under the
     * montante label and leave the prestação clause dangling. A missing
     * formula field is emitted as an explicit "(em falta)" line instead.
     */
    private const FORMULA_LABELS = [
        'Valor do empréstimo (deste banco)',
        'Prestação mensal (valor atual do mapa)',
        'Prazo / duração',
    ];

    /** The explicit marker for a formula field with no value in the map. */
    public const EM_FALTA = '(em falta no mapa — OMITE por completo a parte correspondente da frase)';

    /**
     * Render labelled rows as prompt lines: filled values are sanitized;
     * empty FORMULA fields become explicit "(em falta)" lines (never silently
     * skipped — see FORMULA_LABELS); other empty rows are omitted.
     *
     * @param  array<string, mixed>  $rows
     * @return list<string>
     */
    private function rowLines(array $rows): array
    {
        $lines = [];
        foreach ($rows as $field => $value) {
            if ($value !== null && $value !== '') {
                $lines[] = "    {$field}: " . $this->sanitize($value, 120);
            } elseif (in_array($field, self::FORMULA_LABELS, true)) {
                $lines[] = "    {$field}: " . self::EM_FALTA;
            }
        }

        return $lines;
    }

    /**
     * The labelled rows of one map column, in the order the report uses them.
     * Acquisition-only rows (valor de aquisição, escritura, IMT/Selo) are left
     * out of transferência prompts.
     *
     * @return array<string, mixed>
     */
    private function rowsFor(array $bank, bool $includeAcquisition): array
    {
        $rows = [];

        if ($includeAcquisition) {
            $rows['Valor de aquisição'] = $bank['valor_aquisicao'] ?? null;
        }

        $rows += [
            // Per-bank loan amount (LF-303 made it per-bank), not scenario-level.
            'Valor do empréstimo (deste banco)' => $bank['loan_amount'] ?? null,
            // The legacy "valor_credito" projection (DB column `mensalidade`) is
            // DELIBERATELY not forwarded: in the wild that column holds MIXED
            // semantics — proposal 131 (staging 28/08) carried the loan amount
            // (140000.00) in four rows and the monthly INSTALMENT (495.09€) in
            // two others of the SAME map — so no label for it can be truthful.
            // The current editor cannot even write the column (no such row in
            // SIM_EXPENSE_ROWS). The montante comes ONLY from loan_amount; when
            // that is empty the montante clause is omitted, never back-filled.
            'Prestação mensal (valor atual do mapa)' => $bank['prestacao'] ?? null,
            'Prazo / duração' => $bank['duracao'] ?? null,
            'Spread' => $bank['spread'] ?? null,
            'TAN (taxa anual nominal do mapa)' => $bank['euribor'] ?? null,
            'Estrutura da taxa' => $bank['estrutura_taxa'] ?? null,
            $this->seguroVidaLabel($bank) => $bank['seguro_vida'] ?? null,
            'Multirriscos (mensal)' => $bank['multirriscos'] ?? null,
        ];

        if ($includeAcquisition) {
            $rows += [
                'Custos Contratuais (custo único, na escritura)' => $bank['outras_obrigacoes'] ?? null,
                'DPA (custo único)' => $bank['custos_operacao'] ?? null,
                // LF-1126: the real GC reports quote ONE per-bank escritura number
                // ("O valor aproximado a pagar de Escritura é o seguinte: - Banco
                // X: N€"), but the map stores it as TWO cells (Custos Contratuais
                // + DPA). Asked for a single number while holding only the parts,
                // the model summed them (202,80 + 915 = 1.117,80) — arithmetic
                // the provenance guard rightly rejects, and it repeated the same
                // sum on every regeneration, wedging the GC in a rejection loop.
                // The subtotal is therefore PRE-COMPUTED HERE and sent as its own
                // labelled input: the model quotes a provided number (rule 7),
                // and — because the guard's allowed-set is exactly the numbers in
                // this prompt — the draft passes.
                // H2: o rótulo diz o que foi REALMENTE somado. O subtotal
                // degrada graciosamente (só uma das células → é essa a soma),
                // mas o rótulo não degradava com ele: com o DPA ausente do mapa
                // o email dizia "Custos Contratuais + DPA: 202,80€" — cerca de
                // 915€ a menos do que o cliente precisa de levar ao notário,
                // apresentados como o valor completo.
                $this->escrituraTotalLabel($bank) => $this->escrituraTotal($bank),
                'Impostos IMT + Imposto do Selo (sobre o valor de aquisição — NÃO incluídos no valor de Escritura acima)' => $bank['impostos_escritura'] ?? null,
            ];
        }

        $rows['Despesas mensais totais (recorrentes)'] = $bank['despesas_totais'] ?? null;

        return $rows;
    }

    /**
     * The one per-bank escritura number the real reports quote (LF-1126). Label
     * says "calculada pelo sistema" so the model treats it like the pre-computed
     * difference: a number to quote, never to derive.
     *
     * The label is BUILT PER COLUMN (escrituraTotalLabel), because the subtotal
     * degrades: with only one of the two cells in the map, the sum is that one
     * cell, and a label naming both would overstate what the number covers.
     */
    private const ESCRITURA_TOTAL_PREFIX = 'Valor aproximado a pagar de Escritura (custo único — ';

    /** Excluded from this subtotal on purpose — see escrituraTotalLabel(). */
    private const ESCRITURA_TOTAL_SUFFIX = '; NÃO inclui IMT nem Imposto do Selo, que vão na sua própria linha)';

    /** Backwards-compatible name for the both-components label. */
    public const ESCRITURA_TOTAL_LABEL = self::ESCRITURA_TOTAL_PREFIX
        . 'Custos Contratuais + DPA, JÁ SOMADO pelo sistema'
        . self::ESCRITURA_TOTAL_SUFFIX;

    /**
     * The label that describes what was ACTUALLY summed for this column.
     *
     * Two things it now says that it did not:
     *  - H2: which components went in. escrituraTotal() degrades to whatever
     *    exists (a deliberate behaviour, pinned by
     *    FineReportWriterTest::test_lf1126_escritura_subtotal_single_component_and_absence),
     *    but the label always claimed "Custos Contratuais + DPA". With the DPA
     *    missing from the map the email said "Escritura: 202,80€" while the
     *    client actually needs ~915€ more at the notary.
     *  - Scope: this subtotal EXCLUDES IMT/Imposto do Selo, while the client
     *    page's "Custos de escritura, impostos incluídos (uma vez)" includes
     *    them. On CC 202,80 + DPA 915,00 + IMT/Selo 8.500,00 that is 1.117,80€
     *    in the email and 9.617,80€ on the page — both defensible, nothing
     *    reconciling them. Each side now names its own scope.
     */
    private function escrituraTotalLabel(array $bank): string
    {
        $hasCustos = $this->mapNumber($bank['outras_obrigacoes'] ?? null) !== null;
        $hasDpa = $this->mapNumber($bank['custos_operacao'] ?? null) !== null;

        $components = match (true) {
            $hasCustos && $hasDpa => 'Custos Contratuais + DPA, JÁ SOMADO pelo sistema',
            $hasCustos => 'APENAS Custos Contratuais; o DPA não consta do mapa, por isso NÃO está incluído',
            $hasDpa => 'APENAS o DPA; os Custos Contratuais não constam do mapa, por isso NÃO estão incluídos',
            // Sem nenhuma das células escrituraTotal() devolve null e a linha
            // nem sequer é emitida; o rótulo completo é o valor por omissão.
            default => 'Custos Contratuais + DPA, JÁ SOMADO pelo sistema',
        };

        return self::ESCRITURA_TOTAL_PREFIX . $components . self::ESCRITURA_TOTAL_SUFFIX;
    }

    /**
     * Pre-computed per-column escritura subtotal: Custos Contratuais
     * (outras_obrigacoes) + DPA (custos_operacao). Both are one-off costs paid
     * at the escritura; the IMT/Selo taxes stay on their own line because they
     * do not depend on the bank. Null when neither cell has a value OR when the
     * cells sum to zero, so the line is simply omitted — a "0,00€ de Escritura"
     * claim would be as fabricated as an invented number.
     */
    private function escrituraTotal(array $bank): ?string
    {
        $custos = $this->mapNumber($bank['outras_obrigacoes'] ?? null);
        $dpa = $this->mapNumber($bank['custos_operacao'] ?? null);

        if ($custos === null && $dpa === null) {
            return null;
        }

        $total = ($custos ?? 0.0) + ($dpa ?? 0.0);

        return $total > 0.0 ? $this->money($total) : null;
    }

    /**
     * THE parser for a map cell inside this writer. One parser, not two.
     *
     * FineFieldMapper::parseNumber alone reads a dot-only-grouped hand-typed
     * cell ("1.500") as the EN decimal 1.5. This adds numberCandidates'
     * thousands heuristic: a dot-only separator matching the PT grouping
     * pattern (optionally with a trailing €) is grouped thousands, never a
     * decimal. The heuristic exists because such cells are real — the GCs type
     * them (PR #233 review F1) — so it is kept, not dropped.
     *
     * It used to apply ONLY to the escritura subtotal, which meant that inside
     * ONE document the escritura and the prestação were parsed by different
     * rules: a "1.500" cell was 1.500,00€ on the escritura line and 1,50€ on
     * the monthly total. Every map cell this writer turns into a number now
     * goes through here.
     *
     * Still divergent, deliberately, and reported rather than changed:
     * FineFieldMapper::parseNumber keeps the plain reading, because in the FINE
     * EXTRACTION path the ambiguity is resolved upstream by numberCandidates
     * over the PDF text, and changing it would move numbers in the extractor.
     */
    private function mapNumber($raw): ?float
    {
        if (is_string($raw) && preg_match('/^\s*(\d{1,3}(?:\.\d{3})+)\s*€?\s*$/u', $raw, $m)) {
            return (float) str_replace('.', '', $m[1]);
        }

        return FineFieldMapper::parseNumber($raw);
    }

    /**
     * Row-340 conditional label for the seguro de vida line: only claim it is
     * ours when the map's provenance confirms it. On main (no provenance column)
     * this is always "proveniência não confirmada" rather than a false claim.
     * Public so the row-340 labelling is behaviourally testable on both paths.
     */
    public function seguroVidaLabel(array $bank): string
    {
        $fonte = $this->sanitize($bank['seguro_vida_fonte'] ?? '', 40);

        // LF-1145: o valor é o prémio ESTIMADO do 1.º ano (a Real Vida recalcula
        // todos os anos) — o relatório ao cliente tem de o dizer.
        return $fonte === self::SEGURO_VIDA_OURS
            ? 'Seguro de vida (nosso — Real Vida, mensal, estimado — prémio do 1.º ano)'
            : 'Seguro de vida (proveniência não confirmada, mensal)';
    }

    /**
     * The fixed closing of the real reports, appended deterministically in PHP
     * so it is always present and always exact: anexos, Multirriscos junto da
     * Instituição, "meras simulações", validade de 30 dias — and, in a
     * transferência, the two process costs the GCs always quote.
     */
    /**
     * O cenário tem pelo menos um Seguro de Vida calculado pelo NOSSO simulador?
     * É o mesmo sinal que faz o envio do relatório anexar o PDF da simulação do
     * Seguro de Vida (LF-1099) — a frase "enviamos em anexo a simulação do
     * Seguro de Vida" só entra no fecho quando o anexo vai mesmo existir.
     */
    /** Revisão C-1: algum banco enviado ao modelo tem valor de Seguro de Vida no mapa? */
    private function hasLifeInsuranceValue(array $banks): bool
    {
        foreach ($banks as $bank) {
            $value = $this->mapNumber($bank['seguro_vida'] ?? null);
            if ($value !== null && abs($value) >= 0.005) {
                return true;
            }
        }

        return false;
    }

    private function hasOurInsurance(array $banks): bool
    {
        foreach ($banks as $bank) {
            if (
                $this->sanitize($bank['seguro_vida_fonte'] ?? '', 40) === self::SEGURO_VIDA_OURS
                && trim((string) ($bank['seguro_vida'] ?? '')) !== ''
            ) {
                return true;
            }
        }

        return false;
    }

    private function closingBlock(bool $isTransfer, int $bankCount, bool $hasOurInsurance = false): string
    {
        $paragraphs = [];

        if ($isTransfer) {
            $paragraphs[] = 'A nível da transferência do crédito habitação, as despesas que terá com o processo são '
                . 'o pagamento da Certidão Permanente, no valor de ' . self::CUSTO_CERTIDAO_PERMANENTE
                . ', e o levantamento da hipoteca junto do banco atual, com um custo aproximado de '
                . self::CUSTO_LEVANTAMENTO_HIPOTECA . '.';
            // Revisão L-11: com mais do que um banco o enquadramento já fala em
            // «FINEs» — o fecho concorda em número.
            $paragraphs[] = $bankCount > 1
                ? 'Em anexo seguem as FINEs com as simulações, para que possa verificar todos os pormenores.'
                : 'Em anexo segue a FINE com a simulação, para que possa verificar todos os pormenores.';
        } else {
            $paragraphs[] = ($bankCount > 1
                    ? 'Em anexo seguem as FINEs das simulações, para que possa verificar todos os pormenores'
                    : 'Em anexo segue a FINE da simulação, para que possa verificar todos os pormenores')
                . ' e, ainda, os valores necessários para a aquisição; quanto a emolumentos e impostos, '
                . 'queira sempre confirmar os valores junto das entidades competentes.';
            // Só quando a simulação do Seguro de Vida segue mesmo em anexo
            // (LF-1099): prometer um anexo que não existe é pior do que omiti-lo.
            if ($hasOurInsurance) {
                $paragraphs[] = 'Enviamos, ainda, em anexo a simulação do Seguro de Vida, que será efetuado connosco.';
            }
        }

        $paragraphs[] = 'Quanto ao Seguro Multirriscos, será efetuado junto da Instituição. '
            . 'Caso não o pretenda fazer na Instituição, teremos de ser avisados previamente.';

        $paragraphs[] = $isTransfer
            ? 'Informamos que se trata de meras simulações.'
            : 'Informamos que se trata de meras simulações; para aprovação é necessário ter o imóvel.';

        $paragraphs[] = 'Enviamos o presente e-mail para a sua melhor análise e aguardamos uma resposta da sua parte. '
            . 'As simulações têm uma validade de 30 dias, após o que, não havendo feedback da sua parte, '
            . 'descontinuamos o processo.';

        $paragraphs[] = 'Com os melhores cumprimentos.';

        return "\n\n" . implode("\n\n", $paragraphs);
    }

    /**
     * Reject a draft carrying ANY recommendation/ranking phrasing, anywhere in
     * the document — the calibrated reports are strictly factual, so the draft
     * must NEVER contain such prose, whether or not the sentence names a bank
     * (review 28/08: "a primeira proposta apresentada", "o banco com as
     * melhores condições" and friends recommend without naming anyone).
     *
     * Runs on the ASCII-flattened lowercase form (norm), so accents and casing
     * are irrelevant. The factual sentences of the three real GC reports
     * ("prestação mensal de 951,59€", "diferença de prestação de 99,92€", "para a sua
     * melhor análise", "Com os melhores cumprimentos") must all pass — the
     * curated patterns below deliberately avoid them.
     */
    private function assertNoRecommendation(string $draft): void
    {
        $flat = $this->norm($draft);

        $patterns = [
            // recomendar / recomendação / aconselhar / aconselhável…
            '/recomend|aconselh/',
            // sugiro / sugere / sugerimos / sugerir / sugestão…
            '/\bsug(?:iro|ere|erimos|erir|eria|est)/',
            // opte / opta / optar / optamos / optando pelo|pela|por…
            '/\bopt(?:e|a|ar|amos|ando|aria)\s+(?:pel|por\b)/',
            // melhor banco / melhor(es) opção|condições|escolha|proposta|solução|oferta|alternativa
            // (NOT bare "melhor": "para a sua melhor análise" and "melhores
            // cumprimentos" are real-report boilerplate).
            '/\bmelhor(?:es)?\s+(?:banco|opcao|opcoes|escolha|proposta|solucao|oferta|alternativa|condicao|condicoes)/',
            // mais económica / mais vantajosa / mais barata / mais favorável / mais competitiva / mais atrativa
            '/\bmais\s+(?:economic|vantajos|barat|favorav|competitiv|atrativ)/',
            // vantajosa/vantajoso in any comparative garb
            '/\bvantajos/',
            // preferível / preferimos / preferência / prefira…
            '/\bprefer|\bprefir/',
            // escolha/opção "ideal"
            '/\bideal\b/',
            // positional ranking: "primeira opção", "em primeiro lugar",
            // "o primeiro banco", "apresentado em primeiro"
            '/\bprimeir[ao]s?\s+(?:opcao|opcoes|escolha|posicao|lugar|banco)/',
            '/apresentad\w*\s+em\s+primeiro/',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern . 'u', $flat)) {
                throw new RuntimeException('A Mida escreveu uma recomendação de banco — o relatório tem de ser factual. Gera o rascunho de novo.');
            }
        }
    }

    /**
     * Revisão M-5 — a diferença de prestação nunca é uma «poupança» (os seguros
     * que o cliente paga hoje não constam do mapa; regra 5 do prompt), e quando
     * NENHUM banco tem prestação inferior à atual o rascunho não pode dizer que
     * alguma é mais baixa. Com sentidos misturados (um INFERIOR e outro
     * SUPERIOR) as palavras não se atribuem a um banco sem ler as frases, por
     * isso aí só vale a regra da «poupança».
     *
     * @param  list<?string>  $directions  one per proposed bank (transfer only)
     */
    private function assertNoSavingsClaim(string $draft, array $directions): void
    {
        $flat = $this->norm($draft);

        // Revisão R-1: nomes de produtos («conta poupança», «Plano Poupança
        // Reforma») que a GC escreve na estrutura da taxa não são uma poupança.
        $withoutProducts = preg_replace('/\b(?:contas?|planos?|depositos?|seguros?)\s+(?:de\s+)?poupanca(?:\s+reforma)?\b|\bpoupanca\s+reforma\b/u', ' ', $flat);
        if (preg_match('/poupan|\bpoupa(?:r|m|mos|ra)?\b/u', (string) $withoutProducts)) {
            throw new RuntimeException('A Mida chamou «poupança» à diferença de prestação — o relatório compara só prestações (os seguros atuais não constam do mapa). Gera o rascunho de novo.');
        }

        // Revisão N-1: as palavras só contam quando falam da PRESTAÇÃO (ou do
        // que o cliente paga). «Um spread inferior de 0,65%», «mais ou menos
        // 50,00€» e «ao menos» são factos — rejeitá-los recriava o ciclo da T1.
        // Entre a prestação e a palavra: no máximo 3 palavras, e nunca spread,
        // TAN, taxa, Euribor ou comissão.
        $known = array_values(array_filter($directions));
        if ($known !== [] && ! in_array('INFERIOR', $known, true)) {
            // Revisão Q-1: outro atributo como sujeito — «TAN inferior», «um
            // prazo menor», «comissão de dossier inferior», «o custo da avaliação
            // é mais barato», «paga menos de spread» — é um facto, não a prestação.
            $other = '(?:spread|tan|taxas?|euribor|prazos?|comiss\w*|custos?|avalia\w*)\b';
            // Dentro da oração: nunca por cima de `,` `;` `.` (a prestação só
            // continua depois de uma vírgula num «, que …»).
            $sep = '[^\w,;.]+';
            $sepPrestacao = '(?:[^\w,;.]+|,\s*(?=que\b))+';
            $gap = fn (string $separator) => "(?:(?!{$other})\\w+{$separator}){0,3}?";
            $lowerPrestacao = [
                // a prestação … inferior / mais baixa / menor
                "/\\b(?:presta\\w*|mensalidade\\w*){$sepPrestacao}{$gap($sepPrestacao)}(?:inferior|mais\\s+baix|menor)/u" => false,
                // inferior / mais baixa / menor … prestação: o sujeito da oração conta
                "/\\b(?:inferior|mais\\s+baix\\w*|menor){$sep}{$gap($sep)}(?:presta|mensalidade)/u" => true,
                // pagar menos — mas não «paga menos de spread»
                "/\\bpag\\w*\\s+(?:\\w+\\s+){0,2}?menos\\b(?!\\s+de\\s+{$other})/u" => false,
                // prestação … mais barata, ou mais barata … prestação (sem «custo»)
                "/\\b(?:presta\\w*|mensalidade\\w*){$sep}{$gap($sep)}mais\\s+barat|\\bmais\\s+barat\\w*{$sep}{$gap($sep)}(?:presta|mensalidade)/u" => false,
            ];
            foreach ($lowerPrestacao as $pattern => $subjectCounts) {
                if (! preg_match_all($pattern, $flat, $matches, PREG_OFFSET_CAPTURE)) {
                    continue;
                }
                foreach ($matches[0] as [, $offset]) {
                    if ($subjectCounts) {
                        $clauses = preg_split('/[,;.]/u', substr($flat, 0, $offset));
                        if (preg_match("/\\b{$other}/u", (string) end($clauses))) {
                            continue;
                        }
                    }
                    throw new RuntimeException('A Mida escreveu que a prestação proposta é mais baixa, mas nenhuma é inferior à atual — o rascunho foi rejeitado. Gera o rascunho de novo.');
                }
            }
        }
    }

    /**
     * Numeric-provenance guard (staging bug 28/08, proposal 131): every
     * €-amount in the model's draft must be a number we actually SENT it — a
     * value from the forwarded scenario lines (the user prompt is exactly that
     * set) or one of the deterministic closing constants the real reports also
     * quote mid-body. Anything else — invented, model-summed, or lifted from a
     * cell we deliberately withheld (the ambiguous legacy valor_credito) — is
     * rejected, reaching the GC as the same 422 the recommendation guard uses.
     *
     * Matching is numeric, not textual: the model reformats ("140000.00" →
     * "140.000,00€"), so each token is parsed into its plausible PT/EN
     * interpretations (numberCandidates) on BOTH sides and compared with a
     * cent tolerance.
     */
    private function assertNumericProvenance(string $modelDraft, string $userPrompt, bool $isTransfer = false): void
    {
        $allowed = [];
        preg_match_all('/\d[\d.,]*/u', $userPrompt, $promptTokens);
        foreach ($promptTokens[0] as $token) {
            foreach ($this->numberCandidates($token) as $n) {
                $allowed[] = $n;
            }
        }
        // Revisão C-1: os custos do processo de transferência (Certidão
        // Permanente 15,00€, levantamento da hipoteca 50,00€) eram permitidos
        // sempre — num processo de Nova Aquisição sem Seguro de Vida deixaram
        // passar «Seguro de Vida … 50€/mês». Só valem numa TRANSFERÊNCIA e na
        // frase que fala da certidão, do levantamento ou da hipoteca.
        $processCosts = [];
        foreach ([self::CUSTO_CERTIDAO_PERMANENTE, self::CUSTO_LEVANTAMENTO_HIPOTECA] as $constant) {
            foreach ($this->numberCandidates($constant) as $n) {
                $processCosts[] = $n;
            }
        }
        $isProcessCost = function (string $raw, int $offset) use ($isTransfer, $processCosts, $modelDraft): bool {
            if (! $isTransfer) {
                return false;
            }
            $isCost = false;
            foreach ($this->numberCandidates($raw) as $candidate) {
                foreach ($processCosts as $cost) {
                    $isCost = $isCost || abs($cost - $candidate) < 0.005;
                }
            }

            return $isCost && preg_match('/certid|levantamento|hipotec/u', $this->norm($this->sentenceAt($modelDraft, $offset))) === 1;
        };

        // LF-100211 (O3): um número é UM grupo — milhares com espaço
        // ("350 000") só em grupos de 3 algarismos, para números vizinhos não
        // se juntarem; NBSP/espaço fino como antes.
        $number = '\d{1,3}(?:[ \x{00A0}\x{202F}]\d{3})+(?:[.,]\d+)?|\d[\d.,\x{00A0}\x{202F}]*';

        $isAllowed = function (string $raw) use ($allowed): bool {
            foreach ($this->numberCandidates($raw) as $candidate) {
                foreach ($allowed as $a) {
                    if (abs($a - $candidate) < 0.005) {
                        return true;
                    }
                }
            }

            return false;
        };

        // Revisão L-16: «951,6€» por 951,59€ — um valor permitido arredondado a
        // uma casa decimal (só quando o número escrito tem UMA casa).
        $isRounded = function (string $raw) use ($allowed): bool {
            if (! preg_match('/\d[.,]\d$/', trim($raw))) {
                return false;
            }
            foreach ($this->numberCandidates($raw) as $candidate) {
                foreach ($allowed as $a) {
                    if (abs(round($a, 1) - $candidate) < 0.005) {
                        return true;
                    }
                }
            }

            return false;
        };

        // Revisão L-16: a conversão meses → anos só vale para os meses das
        // linhas de prazo e de estrutura da taxa, e só para anos INTEIROS — o
        // ×12 genérico deixava passar «0,5 anos» com qualquer «6» e «2 anos»
        // com qualquer «24».
        $termMonths = [];
        foreach (explode("\n", $userPrompt) as $line) {
            if (preg_match('/^\s*(?:Prazo \/ duração|Estrutura da taxa):/u', $line)) {
                preg_match_all('/(\d+)\s*mes(?:es)?\b/iu', $line, $monthTokens);
                foreach ($monthTokens[1] as $months) {
                    $termMonths[] = (float) $months;
                }
            }
        }
        $isYearsOfTermMonths = function (string $raw) use ($termMonths): bool {
            foreach ($this->numberCandidates($raw) as $candidate) {
                if (abs($candidate - round($candidate)) < 0.001 && in_array($candidate * 12, $termMonths)) {
                    return true;
                }
            }

            return false;
        };

        // €-amounts: the number before € / EUR / euros, or after € / EUR
        // (antes só «dígitos€» — «€ 999,99», «999,99 euros» e «999,99 EUR»
        // passavam sem verificação).
        preg_match_all("/(?:€|\bEUR\b)\s*({$number})|({$number})\s*(?:€|\bEUR\b|\beuros?\b)/iu", $modelDraft, $money, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($money as $match) {
            [$raw, $offset] = isset($match[1]) && $match[1][1] >= 0 ? $match[1] : $match[2];
            if (! $isAllowed($raw) && ! $isRounded($raw) && ! $isProcessCost($raw, $offset)) {
                throw new RuntimeException(
                    'A Mida escreveu um valor (' . trim($raw, " .,") . '€) que não consta do cenário aprovado do mapa — o rascunho foi rejeitado. Gera o rascunho de novo.'
                );
            }
        }

        // Taxas: uma percentagem inventada (TAN, spread) é tão grave como um €.
        preg_match_all("/({$number})\s*%/u", $modelDraft, $percents);
        // Revisão L-16: «100% do capital», e as taxas legais do Imposto do Selo
        // (0,6% sobre o crédito, 0,8% sobre a aquisição) quando o cenário traz a
        // linha dos impostos/escritura, não são números do mapa mas são factos.
        $standardRates = str_contains($userPrompt, 'Imposto do Selo') ? [100.0, 0.6, 0.8] : [100.0];
        $isStandardRate = function (string $raw) use ($standardRates): bool {
            foreach ($this->numberCandidates($raw) as $candidate) {
                foreach ($standardRates as $rate) {
                    if (abs($candidate - $rate) < 0.0001) {
                        return true;
                    }
                }
            }

            return false;
        };
        foreach ($percents[1] as $raw) {
            if (! $isAllowed($raw) && ! $isStandardRate($raw)) {
                throw new RuntimeException(
                    'A Mida escreveu uma taxa (' . trim($raw, " .,") . '%) que não consta do cenário aprovado do mapa — o rascunho foi rejeitado. Gera o rascunho de novo.'
                );
            }
        }

        // Prazos em anos: o número de anos do mapa, ou meses do mapa escritos
        // em anos ("Fixa 24 meses" → "fixa durante 2 anos" — conversão de
        // unidade que o próprio prompt exemplifica, não aritmética inventada).
        preg_match_all("/({$number})\s*anos?\b/iu", $modelDraft, $years, PREG_OFFSET_CAPTURE);
        foreach ($years[1] as [$raw, $offset]) {
            // Revisão L-16: uma IDADE («titular com 35 anos», «35 anos de
            // idade») não é um prazo.
            // Revisão P-2: só com uma pista EXPLÍCITA de idade. «com»/«tem»
            // sozinhos deixavam passar prazos inventados («um crédito com 40
            // anos de prazo», «o empréstimo tem 45 anos»); e a oração que fala
            // de prazo, empréstimo, crédito ou taxa continua a ser verificada.
            // O offset do regex está sempre numa fronteira de carácter; o
            // mb_strcut recuava o início para uma e deixava cair o espaço final.
            $before = mb_strtolower(mb_substr(substr($modelDraft, 0, $offset), -40));
            $after = mb_strtolower(mb_substr(substr($modelDraft, $offset + strlen($raw)), 0, 64));
            $clauseAfter = preg_split('/[.,;:!?\n]/u', $after)[0];
            $isAge = preg_match('/^\s*anos?\s+de\s+idade/u', $after)
                || (preg_match('/(?:\bidade\s+(?:de\s+)?|\b(?:titular|cliente|proponente)(?:e?s)?\s+(?:com|tem)\s*)$/u', $before)
                    && ! preg_match('/prazo|empr[eé]stimo|cr[eé]dito|taxa|dura[cç][aã]o/u', $clauseAfter));
            if ($isAge) {
                continue;
            }
            if (! $isAllowed($raw) && ! $isYearsOfTermMonths($raw)) {
                throw new RuntimeException(
                    'A Mida escreveu um prazo (' . trim($raw, " .,") . ' anos) que não consta do cenário aprovado do mapa — o rascunho foi rejeitado. Gera o rascunho de novo.'
                );
            }
        }
    }

    /**
     * Plausible numeric readings of one formatted token. Unambiguous forms give
     * one candidate; a dot-only or comma-only separator that LOOKS like a
     * thousands grouping ("135.000") additionally yields the grouped reading,
     * because the GCs' hand-typed cells and the model's prose use both
     * conventions. Used on both sides of the provenance comparison.
     *
     * @return list<float>
     */
    private function numberCandidates(string $raw): array
    {
        $s = preg_replace('/[€%\s\x{00A0}\x{202F}]+/u', '', $raw);
        $s = trim((string) $s, '.,');
        if ($s === '' || ! preg_match('/^\d[\d.,]*$/', $s)) {
            return [];
        }

        $hasComma = str_contains($s, ',');
        $hasDot = str_contains($s, '.');
        $out = [];

        if ($hasComma && $hasDot) {
            // The LAST separator is the decimal one ("1.051,51" PT / "1,051.51" EN).
            if (strrpos($s, ',') > strrpos($s, '.')) {
                $out[] = (float) str_replace(',', '.', str_replace('.', '', $s));
            } else {
                $out[] = (float) str_replace(',', '', $s);
            }
        } elseif ($hasComma) {
            if (preg_match('/^\d{1,3}(,\d{3})+$/', $s)) {
                $out[] = (float) str_replace(',', '', $s); // EN thousands
            }
            $out[] = (float) str_replace(',', '.', $s);    // PT decimal
        } elseif ($hasDot) {
            if (preg_match('/^\d{1,3}(\.\d{3})+$/', $s)) {
                $out[] = (float) str_replace('.', '', $s); // PT thousands
            }
            if (substr_count($s, '.') === 1) {
                $out[] = (float) $s;                       // EN decimal
            }
        } else {
            $out[] = (float) $s;
        }

        return $out;
    }

    /**
     * PT money for the pre-computed savings line, WITH the thousands separator
     * ("1.051,51€") — the hand-typed map cells use it, so the model sees one
     * format. Local on purpose: FineFieldMapper::formatMoneyPt mirrors the
     * frontend's simFmtMoney (no separator) so prefilled cells keep matching
     * hand-typed ones, and must not change here.
     */
    private function money(float $n): string
    {
        return number_format(round($n * 100) / 100, 2, ',', '.') . '€';
    }

    /** Lowercase ASCII-flattened form for tolerant substring matching. */
    /** Revisão C-1: a frase do texto que contém o byte $offset (fins: `.`/`!`/`?`/`;` + espaço, ou mudança de linha). */
    private function sentenceAt(string $text, int $offset): string
    {
        $before = substr($text, 0, $offset);
        $start = 0;
        if (preg_match_all('/[.!?;](?=\s)|\n/u', $before, $ends, PREG_OFFSET_CAPTURE)) {
            $last = end($ends[0]);
            $start = $last[1] + strlen($last[0]);
        }
        $after = substr($text, $offset);
        $end = preg_match('/[.!?;](?=\s|$)|\n/u', $after, $next, PREG_OFFSET_CAPTURE) ? $next[0][1] : strlen($after);

        return substr($before, $start) . substr($after, 0, $end);
    }

    private function norm(?string $text): string
    {
        $s = mb_strtolower(trim((string) $text));
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
        if ($ascii !== false) {
            $s = mb_strtolower($ascii);
        }

        return trim(preg_replace('/\s+/', ' ', $s));
    }

    /** Strip newlines/control chars and cap length — anti prompt-injection. */
    private function sanitize($value, int $max): string
    {
        $s = (string) $value;
        $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s); // drop CR/LF/control
        $s = trim(preg_replace('/\s+/', ' ', $s));
        if (mb_strlen($s) > $max) {
            $s = mb_substr($s, 0, $max) . '…';
        }

        return $s;
    }
}

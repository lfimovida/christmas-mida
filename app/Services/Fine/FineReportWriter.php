<?php

namespace App\Services\Fine;

use App\Models\Proposal;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\SimulationMapService;
use RuntimeException;

/**
 * LF-100091 — Mida WRITES the FINE report (successor to LF-232, which shipped
 * only the container in PR #149).
 *
 * Produces a short per-bank summary + a recommendation for the credit process's
 * client report. The Gestora de Crédito reviews and edits it before it ever
 * reaches the client: the output lands in `proposal_client_reports.ai_draft`,
 * NEVER over `body`, and nothing is sent from here — the existing draft/"Enviar"
 * pair stays the sole human approval gate (requirement F2 of the 20/08 meeting).
 *
 * CRUCIAL SOURCE OF TRUTH: this reads the GC-APPROVED simulation map
 * (SimulationMapService::scenariosFor), NOT the FINE PDF. The numbers that go to
 * the client are the ones the GC validated in the map, not what the extraction
 * guessed from the document.
 *
 * SCENARIO-SCOPED: the report is written for ONE scenario — the one the client
 * will actually be shown on the bank-choice page — and the recommendation is
 * computed WITHIN that scenario. Comparing a fixed-rate bank against a
 * variable-rate bank on this month's instalment (which crossing scenarios would
 * do) is itself the D2 error in rule form, so we never cross scenario lines.
 *
 * The prompt restates the two rules Mida currently violates (L1 of the 20/08
 * meeting — she gives excessive or incorrect information):
 *  - D2: NO projected future variable-rate instalment; describe the spread and
 *    the rate STRUCTURE only. The rate line is labelled TAN (the map column),
 *    never "Euribor + spread", which would invite the model to sum them.
 *  - Excel row 340 / LF-100079: the FINE's own life-insurance is IGNORED; OUR
 *    life insurance (Real Vida) is what applies. The seguro de vida is labelled
 *    "nosso — Real Vida" ONLY when the map's provenance confirms it
 *    (seguro_vida_fonte === 'simulador_lf'); otherwise it is flagged as
 *    unconfirmed rather than mislabelled as ours.
 *
 * The recommendation-by-CLIENT-TYPE half is blocked on LF-100104 (Liliana's
 * written criteria). Until that lands, the recommendation is RULE-BASED — a
 * deterministic "lowest recurring monthly cost" pick computed here in PHP,
 * BOUND to the draft in PHP after generation (not left to the model), and
 * LABELLED as such. A draft in which the model recommends a DIFFERENT bank is
 * rejected.
 */
class FineReportWriter
{
    /** Human-readable label the bound recommendation carries. */
    public const RULE_LABEL = 'Recomendação automática (regra de menor custo mensal total — a validar pela Gestora de Crédito)';

    /**
     * Provenance value that means the seguro de vida came from OUR Real Vida
     * simulator (RealVidaHabitacaoSimulator::SOURCE, introduced by #190). Kept
     * as a literal so this composes on main where that class does not yet exist.
     */
    private const SEGURO_VIDA_OURS = 'simulador_lf';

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

        // Deterministic, rule-based recommendation computed WITHIN this scenario,
        // before the model is called.
        $recommendation = $this->ruleBasedRecommendation($scenario);
        $bankNames = array_map(fn ($b) => (string) ($b['bank_name'] ?? ''), $scenario['banks'] ?? []);

        $response = $this->provider->chat([
            ['role' => 'system', 'content' => $this->systemPrompt()],
            ['role' => 'user', 'content' => $this->userPrompt($scenario, $recommendation)],
        ]);

        $modelDraft = trim((string) ($response['content'] ?? ''));
        if ($modelDraft === '') {
            throw new RuntimeException('A Mida não devolveu texto para o relatório. Tenta novamente.');
        }

        // Reject a draft in which the model picked a bank other than the computed
        // one — the recommendation must never be the model's invention.
        $this->assertNoConflictingRecommendation($modelDraft, $recommendation['bank_name'] ?? null, $bankNames);

        // Bind the recommendation in PHP: the label + bank + computed total are
        // appended deterministically, not trusted to the model.
        $draft = $modelDraft . $this->recommendationBlock($recommendation, $scenario);

        return [
            'draft' => $draft,
            'recommendation' => $recommendation,
            'scenario_index' => (int) ($scenario['index'] ?? 0),
            'model' => $this->provider->name(),
        ];
    }

    /**
     * Lowest recurring monthly cost wins, WITHIN one scenario. Returns null when
     * no bank has a comparable number.
     *
     * @return array{bank_name: string, scenario_index: int, scenario_label: ?string, monthly_total: float}|null
     */
    private function ruleBasedRecommendation(array $scenario): ?array
    {
        $best = null;

        foreach ($scenario['banks'] ?? [] as $bank) {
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
        $despesas = FineFieldMapper::parseNumber($bank['despesas_totais'] ?? null);
        if ($despesas !== null && $despesas > 0) {
            return $despesas;
        }

        // Recurring monthly parts only — NO outras_obrigacoes / custos_operacao.
        $parts = array_map(
            fn ($key) => FineFieldMapper::parseNumber($bank[$key] ?? null) ?? 0.0,
            ['prestacao', 'seguro_vida', 'multirriscos'],
        );
        $sum = array_sum($parts);

        return $sum > 0 ? $sum : null;
    }

    /**
     * The strict system prompt. Restates the hard rules so a drifting model
     * cannot reintroduce the forbidden output, and tells the model NOT to pick a
     * best bank — the recommendation is appended by the system.
     */
    public function systemPrompt(): string
    {
        return <<<'PROMPT'
És a Mida, a assistente da L&F Imóvida. Escreves o RESUMO POR BANCO do relatório
ao cliente de um processo de crédito à habitação, em português de Portugal, tom
profissional e claro. O texto é um RASCUNHO — a Gestora de Crédito revê-o e
edita-o antes de qualquer envio.

FONTE DOS DADOS — REGRA ABSOLUTA:
Recebes UM CENÁRIO do MAPA DE SIMULAÇÕES JÁ APROVADO pela Gestora de Crédito.
Usas EXCLUSIVAMENTE os valores desse cenário. NUNCA inventes, estimes ou
acrescentes números que não estejam no mapa. Se um valor não estiver no mapa,
não o menciones. Não tens acesso à FINE em PDF e não deves referir-te a ela como
fonte de números — os números que valem são os que a Gestora validou no mapa.

REGRAS OBRIGATÓRIAS (não as podes violar):
1. (D2) NADA de projeções de prestação futura em taxa variável. NUNCA calcules
   nem apresentes uma prestação futura. NUNCA somes a TAN/Euribor ao spread para
   inventar uma taxa (ex.: NÃO escrevas "3,20 + 0,90 = 4,10%"). Descreve APENAS o
   spread e a ESTRUTURA da taxa por palavras. A prestação que podes mencionar é
   só a que consta do mapa como valor atual.
2. (Linha 340) O seguro de vida da FINE do banco é IGNORADO. O seguro de vida do
   mapa é o NOSSO (simulador Real Vida). Usa o valor e o rótulo de seguro de vida
   EXATAMENTE como aparecem no cenário que recebes — se o rótulo disser
   "proveniência não confirmada", NÃO afirmes que é o nosso.
3. NÃO escolhas o melhor banco nem escrevas uma recomendação. A recomendação é
   acrescentada automaticamente pelo sistema, com uma regra objetiva. Limita-te
   ao resumo por banco. NÃO inventes critérios por tipo de cliente (perfil,
   idade, apetência ao risco, etc.).
4. Os custos marcados como "custo único" (escritura) NUNCA podem ser
   apresentados como mensais.

ESTRUTURA DO TEXTO:
- Uma frase de abertura curta.
- Um parágrafo (ou bullet) por banco: nome do banco, valor do empréstimo e
  prestação do mapa, spread + estrutura da taxa, os seguros (com o rótulo tal
  como recebes), e os custos relevantes do mapa (distinguindo mensais de únicos).
- NÃO acrescentes uma secção de recomendação.

Devolve APENAS o texto do resumo, sem JSON, sem blocos de código markdown.
PROMPT;
    }

    /**
     * The user turn: a compact, sanitized, faithful serialization of ONE
     * approved scenario. Every value is sanitized (newlines stripped, length
     * capped) because map cells are FINE-prefilled from an uploaded PDF and a
     * crafted value could otherwise forge prompt sections (injection).
     */
    private function userPrompt(array $scenario, ?array $recommendation): string
    {
        $label = $this->sanitize($scenario['type_label'] ?? $scenario['name'] ?? ('Cenário ' . (((int) ($scenario['index'] ?? 0)) + 1)), 80);
        $lines = ["CENÁRIO APROVADO (fonte única dos números): {$label}", ''];

        foreach ($scenario['banks'] ?? [] as $bank) {
            $lines[] = '- Banco: ' . $this->sanitize($bank['bank_name'] ?? 's/ nome', 60);
            $rows = [
                // Per-bank loan amount (LF-303 made it per-bank), not scenario-level.
                'Valor do empréstimo (deste banco)' => $bank['loan_amount'] ?? null,
                'Valor do crédito' => $bank['valor_credito'] ?? null,
                'Prestação (valor atual do mapa)' => $bank['prestacao'] ?? null,
                'Duração' => $bank['duracao'] ?? null,
                'Spread' => $bank['spread'] ?? null,
                'TAN (taxa anual nominal do mapa)' => $bank['euribor'] ?? null,
                'Estrutura da taxa' => $bank['estrutura_taxa'] ?? null,
                $this->seguroVidaLabel($bank) => $bank['seguro_vida'] ?? null,
                'Multirriscos (mensal)' => $bank['multirriscos'] ?? null,
                'Custos Contratuais (custo único, na escritura)' => $bank['outras_obrigacoes'] ?? null,
                'DPA (custo único)' => $bank['custos_operacao'] ?? null,
                'Despesas mensais totais (recorrentes)' => $bank['despesas_totais'] ?? null,
            ];
            foreach ($rows as $field => $value) {
                if ($value !== null && $value !== '') {
                    $lines[] = "    {$field}: " . $this->sanitize($value, 120);
                }
            }
        }
        $lines[] = '';

        if ($recommendation) {
            $lines[] = 'NOTA (não escrevas isto no texto): o sistema vai acrescentar a recomendação '
                . 'automática (menor custo mensal total) no fim. Não escrevas tu a recomendação.';
        } else {
            $lines[] = 'NOTA: não há dados suficientes no cenário para uma recomendação automática por custo.';
        }

        $lines[] = '';
        $lines[] = 'Escreve o resumo por banco seguindo TODAS as regras do sistema.';

        return implode("\n", $lines);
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

        return $fonte === self::SEGURO_VIDA_OURS
            ? 'Seguro de vida (nosso — Real Vida, mensal)'
            : 'Seguro de vida (proveniência não confirmada, mensal)';
    }

    /** The deterministic recommendation block appended in PHP after generation. */
    private function recommendationBlock(?array $recommendation, array $scenario): string
    {
        if (! $recommendation) {
            return "\n\n" . self::RULE_LABEL
                . "\nSem dados de custo suficientes no cenário — a recomendação fica ao critério da Gestora de Crédito.";
        }

        $bank = $recommendation['bank_name'] !== '' ? $recommendation['bank_name'] : 'banco s/ nome';
        $total = FineFieldMapper::formatMoneyPt((float) $recommendation['monthly_total']);
        $scenarioLabel = $recommendation['scenario_label'] ?? $scenario['type_label'] ?? $scenario['name'] ?? null;
        $where = $scenarioLabel ? " (cenário «{$scenarioLabel}»)" : '';

        return "\n\n" . self::RULE_LABEL
            . "\nBanco com menor custo mensal total no mapa{$where}: {$bank} — {$total}/mês.";
    }

    /**
     * Reject a draft whose model-authored recommendation names a bank other than
     * the computed one. Only recommendation-flavoured sentences are inspected.
     */
    private function assertNoConflictingRecommendation(string $draft, ?string $recommendedBank, array $bankNames): void
    {
        if ($recommendedBank === null || $recommendedBank === '') {
            return;
        }

        $recNorm = $this->norm($recommendedBank);
        $names = array_values(array_filter(array_map(fn ($n) => $this->norm($n), $bankNames), fn ($n) => $n !== ''));
        $sentences = preg_split('/(?<=[.!?\n])/u', $draft) ?: [];
        $keyword = '/recomend|aconselh|sugere|melhor\s+(banco|op[cç][aã]o|escolha|solu)|opta[r]?\s+pel/iu';

        foreach ($sentences as $sentence) {
            if (! preg_match($keyword, $sentence)) {
                continue;
            }
            $flat = $this->norm($sentence);
            $mentioned = array_values(array_filter($names, fn ($n) => str_contains($flat, $n)));
            if (! empty($mentioned) && ! in_array($recNorm, $mentioned, true)) {
                throw new RuntimeException('A Mida recomendou um banco diferente do cálculo por menor custo. Gera o rascunho de novo.');
            }
        }
    }

    /** Lowercase ASCII-flattened form for tolerant substring matching. */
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

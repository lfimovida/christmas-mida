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
 * guessed from the document — which kills off the whole class of error where the
 * report says one thing and the map says another.
 *
 * The prompt restates the two rules Mida currently violates (L1 of the 20/08
 * meeting — she gives excessive or incorrect information):
 *  - D2: NO projected future variable-rate instalment; describe the spread and
 *    the rate STRUCTURE only.
 *  - Excel row 340 / LF-100079: the FINE's own life-insurance is IGNORED; OUR
 *    life insurance (Real Vida simulator) is what applies. The map already
 *    carries our value in `seguro_vida` — the writer only ever sees the map.
 *
 * The recommendation-by-CLIENT-TYPE half is blocked on LF-100104 (Liliana's
 * written criteria). Until that lands, the recommendation is RULE-BASED — a
 * deterministic "lowest total monthly cost" pick computed here in PHP — and is
 * LABELLED as such in the output. The model is told to explain that rule, never
 * to invent client-type advice.
 */
class FineReportWriter
{
    /**
     * Human-readable label the output uses for the automatic recommendation.
     * Kept as a constant so the test can assert the draft is labelled rule-based.
     */
    public const RULE_LABEL = 'Recomendação automática (regra de menor custo mensal total — a validar pela Gestora de Crédito)';

    public function __construct(
        private readonly MidaProvider $provider,
    ) {
    }

    /**
     * Generate the report draft for a proposal from its APPROVED simulation map.
     *
     * @return array{draft: string, recommendation: ?array, scenarios: array}
     *
     * @throws RuntimeException when the map is empty or the model misbehaves.
     */
    public function writeFor(Proposal $proposal): array
    {
        $scenarios = SimulationMapService::scenariosFor($proposal);
        $scenarios = array_values(array_filter($scenarios, fn ($s) => !empty($s['banks'] ?? [])));

        if (empty($scenarios)) {
            throw new RuntimeException('O mapa de simulações ainda não tem bancos preenchidos — não há nada aprovado para resumir.');
        }

        // Deterministic, rule-based recommendation computed BEFORE the model is
        // called, so the advice half never depends on the LLM inventing it.
        $recommendation = $this->ruleBasedRecommendation($scenarios);

        $response = $this->provider->chat([
            ['role' => 'system', 'content' => $this->systemPrompt()],
            ['role' => 'user', 'content' => $this->userPrompt($scenarios, $recommendation)],
        ]);

        $draft = trim((string) ($response['content'] ?? ''));
        if ($draft === '') {
            throw new RuntimeException('A Mida não devolveu texto para o relatório. Tenta novamente.');
        }

        return [
            'draft' => $draft,
            'recommendation' => $recommendation,
            'scenarios' => $scenarios,
        ];
    }

    /**
     * Lowest total monthly cost wins. Reads only the APPROVED map's numbers:
     * `despesas_totais` when the GC filled it, otherwise the sum of the monthly
     * lines (prestação + seguro de vida + multirriscos + outras obrigações).
     * Returns null when no bank has a comparable number.
     *
     * @param array<int, array> $scenarios
     * @return array{bank_name: string, scenario_index: int, scenario_label: ?string, monthly_total: float}|null
     */
    private function ruleBasedRecommendation(array $scenarios): ?array
    {
        $best = null;

        foreach ($scenarios as $scenario) {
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
        }

        return $best;
    }

    /** Comparable monthly cost of a bank row from the approved map, or null. */
    private function monthlyTotal(array $bank): ?float
    {
        $despesas = FineFieldMapper::parseNumber($bank['despesas_totais'] ?? null);
        if ($despesas !== null && $despesas > 0) {
            return $despesas;
        }

        $parts = array_map(
            fn ($key) => FineFieldMapper::parseNumber($bank[$key] ?? null) ?? 0.0,
            ['prestacao', 'seguro_vida', 'multirriscos', 'outras_obrigacoes'],
        );
        $sum = array_sum($parts);

        return $sum > 0 ? $sum : null;
    }

    /**
     * The strict system prompt. Restates the hard rules so a drifting model
     * cannot reintroduce the forbidden output. Kept as an addressable method so
     * the test can assert the rules are literally present.
     */
    public function systemPrompt(): string
    {
        return <<<'PROMPT'
És a Mida, a assistente da L&F Imóvida. Escreves o RELATÓRIO AO CLIENTE de um
processo de crédito à habitação: um RESUMO CURTO POR BANCO e uma RECOMENDAÇÃO,
em português de Portugal, tom profissional e claro. O texto é um RASCUNHO — a
Gestora de Crédito revê-o e edita-o antes de qualquer envio.

FONTE DOS DADOS — REGRA ABSOLUTA:
Recebes o MAPA DE SIMULAÇÕES JÁ APROVADO pela Gestora de Crédito. Usas
EXCLUSIVAMENTE os valores desse mapa. NUNCA inventes, estimes ou acrescentes
números que não estejam no mapa. Se um valor não estiver no mapa, não o
menciones. Não tens acesso à FINE em PDF e não deves referir-te a ela como fonte
de números — os números que valem são os que a Gestora validou no mapa.

REGRAS OBRIGATÓRIAS (não as podes violar):
1. (D2) NADA de projeções de prestação futura em taxa variável. NUNCA calcules
   nem apresentes uma prestação futura estimada com base na Euribor de hoje.
   Descreve APENAS o spread e a ESTRUTURA da taxa por palavras (ex.: "taxa fixa
   nos primeiros 24 meses, depois Euribor 6M + spread"). A prestação que podes
   mencionar é só a que consta do mapa como valor atual.
2. (Linha 340) O seguro de vida da FINE do banco é IGNORADO. O seguro de vida
   que se aplica é o NOSSO (simulador Real Vida), que já está no mapa. Usa o
   valor do seguro de vida tal como está no mapa e não o atribuas ao banco.
3. RECOMENDAÇÃO: é fornecida uma recomendação AUTOMÁTICA baseada numa regra
   objetiva (menor custo mensal total). Apresenta essa recomendação e explica a
   regra em que assenta. LABELIZA-A claramente como recomendação automática a
   validar pela Gestora. NÃO inventes critérios por tipo de cliente (perfil,
   idade, apetência ao risco, etc.) — esses critérios ainda não estão definidos.

ESTRUTURA DO TEXTO:
- Uma frase de abertura curta.
- Um parágrafo (ou bullet) por banco: nome do banco, valor do crédito/prestação
  do mapa, spread + estrutura da taxa, seguros (o nosso seguro de vida +
  multirriscos), e custos relevantes do mapa.
- Uma secção final "Recomendação" com o texto rotulado como automático.

Devolve APENAS o texto do relatório, sem JSON, sem blocos de código markdown.
PROMPT;
    }

    /**
     * The user turn: a compact, faithful serialization of the APPROVED map plus
     * the pre-computed rule-based recommendation for the model to explain.
     *
     * @param array<int, array> $scenarios
     * @param array|null        $recommendation
     */
    private function userPrompt(array $scenarios, ?array $recommendation): string
    {
        $lines = ["MAPA DE SIMULAÇÕES APROVADO (fonte única dos números):", ''];

        foreach ($scenarios as $scenario) {
            $label = $scenario['type_label'] ?? $scenario['name'] ?? ('Cenário ' . (($scenario['index'] ?? 0) + 1));
            $lines[] = "== {$label} ==";
            if (!empty($scenario['loan_amount'])) {
                $lines[] = "Valor do empréstimo do cenário: {$scenario['loan_amount']}";
            }

            foreach ($scenario['banks'] ?? [] as $bank) {
                $lines[] = '- Banco: ' . ($bank['bank_name'] ?? 's/ nome');
                foreach ([
                    'Valor do crédito' => $bank['valor_credito'] ?? null,
                    'Prestação (valor atual do mapa)' => $bank['prestacao'] ?? null,
                    'Duração' => $bank['duracao'] ?? null,
                    'Spread' => $bank['spread'] ?? null,
                    'Euribor/indexante' => $bank['euribor'] ?? null,
                    'Estrutura da taxa' => $bank['estrutura_taxa'] ?? null,
                    'Seguro de vida (o NOSSO — Real Vida)' => $bank['seguro_vida'] ?? null,
                    'Multirriscos' => $bank['multirriscos'] ?? null,
                    'Outras obrigações' => $bank['outras_obrigacoes'] ?? null,
                    'Custos da operação' => $bank['custos_operacao'] ?? null,
                    'Despesas totais' => $bank['despesas_totais'] ?? null,
                ] as $field => $value) {
                    if ($value !== null && $value !== '') {
                        $lines[] = "    {$field}: {$value}";
                    }
                }
            }
            $lines[] = '';
        }

        if ($recommendation) {
            $lines[] = 'RECOMENDAÇÃO AUTOMÁTICA (regra objetiva — menor custo mensal total):';
            $lines[] = sprintf(
                'Banco com menor custo mensal total no mapa: %s (%s). Apresenta-a como "%s".',
                $recommendation['bank_name'] ?: 's/ nome',
                $recommendation['scenario_label'] ?: 'cenário único',
                self::RULE_LABEL,
            );
        } else {
            $lines[] = 'Não há dados suficientes no mapa para uma recomendação automática por custo; '
                . 'faz apenas o resumo por banco e assinala que a recomendação fica para a Gestora de Crédito.';
        }

        $lines[] = '';
        $lines[] = 'Escreve o relatório seguindo TODAS as regras do sistema.';

        return implode("\n", $lines);
    }
}

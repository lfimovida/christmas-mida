<?php

namespace Tests\Unit;

use App\Services\Fine\FineReportWriter;
use App\Services\Mida\Contracts\MidaProvider;
use PHPUnit\Framework\TestCase;

/**
 * LF-100091 — the FineReportWriter system prompt must restate the exact rules
 * Mida currently violates AND the structure of the real manual reports the GCs
 * write today (calibration 28/08 against the three /root/Shared examples).
 * This locks the prompt so a refactor cannot silently drop them. No DB, no AI
 * call: a pure assertion on the instructions we send.
 */
class FineReportWriterPromptTest extends TestCase
{
    private function writer(): FineReportWriter
    {
        // A provider that is never called — systemPrompt() is pure.
        $provider = new class implements MidaProvider {
            public function chat(array $messages, array $tools = []): array
            {
                throw new \LogicException('provider must not be called for the prompt test');
            }

            public function name(): string
            {
                return 'unused';
            }
        };

        return new FineReportWriter($provider);
    }

    public function test_prompt_reads_from_the_approved_map_not_the_fine_pdf(): void
    {
        $prompt = $this->writer()->systemPrompt();

        $this->assertStringContainsString('MAPA DE SIMULAÇÕES JÁ APROVADO', $prompt);
        // The model is told the PDF is not a source of numbers.
        $this->assertStringContainsString('Não tens acesso à FINE em PDF', $prompt);
        // Missing values mean the sentence is omitted — never invented.
        $this->assertStringContainsString('OMITE a frase correspondente', $prompt);
    }

    public function test_prompt_forbids_future_variable_rate_projections_D2(): void
    {
        $prompt = $this->writer()->systemPrompt();

        $this->assertStringContainsString('(D2)', $prompt);
        $this->assertStringContainsString('NADA de projeções de prestação futura em taxa variável', $prompt);
        $this->assertStringContainsString('spread', $prompt);
        $this->assertStringContainsString('ESTRUTURA da taxa', $prompt);
    }

    public function test_prompt_ignores_the_fines_own_life_insurance_row_340(): void
    {
        $prompt = $this->writer()->systemPrompt();

        $this->assertStringContainsString('(Linha 340)', $prompt);
        $this->assertStringContainsString('seguro de vida da FINE do banco é IGNORADO', $prompt);
        $this->assertStringContainsString('NOSSO', $prompt);
        // Calibration: one monthly value, never the bank's.
        $this->assertStringContainsString('UM valor mensal, nunca o do banco', $prompt);
    }

    /**
     * Calibration 28/08: the real reports NEVER recommend or rank banks — the
     * draft is a factual presentation and the choice is the client's. The old
     * system-appended recommendation block is gone.
     */
    public function test_prompt_forbids_any_bank_recommendation_or_ranking(): void
    {
        $prompt = $this->writer()->systemPrompt();

        $this->assertStringContainsString('NUNCA recomendes', $prompt);
        $this->assertStringContainsString('apresentação FACTUAL', $prompt);
        // …and explicitly told NOT to invent client-type criteria (LF-100104 blocked).
        $this->assertStringContainsString('NÃO inventes critérios por tipo de cliente', $prompt);
    }

    /**
     * Calibration 28/08: the prompt prescribes the structure of the real
     * manual reports — enquadramento, valor de aquisição (aquisição only),
     * fixed per-bank formula, escritura costs + IMT/Selo note, one Seguro de
     * Vida sentence, transferência comparison, and no model-written closing
     * (the boilerplate is appended in PHP). Product decision (Francisco
     * 28/08): NO saudação — client-report.blade.php already greets the
     * client, so the draft must start directly at the enquadramento line.
     */
    public function test_prompt_prescribes_the_real_report_structure(): void
    {
        $prompt = $this->writer()->systemPrompt();

        // The saudação is forbidden, not prescribed (it would duplicate the
        // greeting the sending email template already renders).
        $this->assertStringNotContainsString('Saudação:', $prompt);
        $this->assertStringContainsString('NÃO escrevas saudação', $prompt);
        // LF-100211 (B1): o enquadramento (com a lista de bancos) é escrito
        // pelo sistema; o modelo começa a seguir a ele.
        $this->assertStringContainsString('começa DIRETAMENTE no ponto 2 da estrutura', $prompt);
        $this->assertStringContainsString('Enquadramento: NÃO o escrevas', $prompt);
        $this->assertStringContainsString('No seguimento da sua solicitação', $prompt);
        $this->assertStringContainsString('Valor de Aquisição', $prompt);
        $this->assertStringContainsString('UM parágrafo por banco', $prompt);
        $this->assertStringContainsString('Escritura', $prompt);
        $this->assertStringContainsString('IMT e Imposto do Selo', $prompt);
        $this->assertStringContainsString('Seguro de Vida', $prompt);
        $this->assertStringContainsString('PROSA CORRIDA', $prompt);
        // Transferência: only the system-computed saving, no model arithmetic.
        $this->assertStringContainsString('CALCULADA PELO SISTEMA', $prompt);
        $this->assertStringContainsString('nunca faças tu a subtração', $prompt);
        // The closing boilerplate is bound in PHP, not written by the model.
        $this->assertStringContainsString('NÃO escrevas fecho', $prompt);
    }

    /**
     * Staging 28/08 (proposal 131): the draft relabelled a misfiled instalment
     * as the loan amount and left the prestação clause dangling. The prompt now
     * binds every number to its OWN label, names the exact source line of each
     * formula field, and explains the "(em falta)" marker — omit the clause
     * completely, never back-fill it with another line's number.
     */
    public function test_prompt_binds_each_number_to_its_own_label(): void
    {
        $prompt = $this->writer()->systemPrompt();

        $this->assertStringContainsString('RÓTULOS', $prompt);
        $this->assertStringContainsString('significado EXATO desse rótulo', $prompt);
        $this->assertStringContainsString('uma prestação nunca é o montante do empréstimo', $prompt);
        // The formula fields name their exact source lines.
        $this->assertStringContainsString('SÓ da linha "Valor do empréstimo (deste banco)"', $prompt);
        $this->assertStringContainsString('SÓ da linha "Prestação mensal (valor atual do mapa)"', $prompt);
        $this->assertStringContainsString('linha "Prazo / duração"', $prompt);
        // The "(em falta)" marker: omit the whole clause, keep the sentence whole.
        $this->assertStringContainsString('(em falta no mapa', $prompt);
        $this->assertStringContainsString('gramaticalmente completa', $prompt);
        $this->assertStringContainsString('preenchas o vazio com um número de outra linha', $prompt);
    }

    /**
     * LF-1126 (Francisco 28/08): asked for one per-bank escritura number while
     * holding only its two parts, the model summed them (202,80 + 915 =
     * 1.117,80€) and the provenance guard rejected every regeneration — a loop.
     * The prompt now forbids ALL arithmetic, shows that exact failure as the
     * negative example, and points the escritura list at the system-computed
     * subtotal line instead of the parts.
     */
    public function test_prompt_forbids_all_arithmetic_and_points_at_the_precomputed_escritura_total(): void
    {
        $prompt = $this->writer()->systemPrompt();

        $this->assertStringContainsString('NADA DE ARITMÉTICA', $prompt);
        $this->assertStringContainsString('cada número que escreves tem de ser um número que', $prompt);
        // The exact real-world failure, spelled out as the negative example.
        $this->assertStringContainsString('202,80€', $prompt);
        $this->assertStringContainsString('915,00€', $prompt);
        $this->assertStringContainsString('1.117,80€', $prompt);
        // Structure item 4 uses the pre-computed line, never the parts.
        $this->assertStringContainsString('Valor aproximado a pagar de Escritura', $prompt);
        $this->assertStringContainsString('NUNCA o calcules tu a partir das parcelas', $prompt);
    }

    /**
     * Row-340, behavioural: the seguro-de-vida line is labelled "nosso — Real
     * Vida" ONLY when the map's provenance confirms it. Any other provenance
     * (including the null of a pre-#190 map) must NOT claim it is ours — that
     * mislabel is the worst inversion of the acceptance criteria.
     */
    public function test_seguro_vida_is_only_labelled_ours_when_provenance_confirms(): void
    {
        $writer = $this->writer();

        $ours = $writer->seguroVidaLabel(['seguro_vida_fonte' => 'simulador_lf']);
        $this->assertStringContainsString('nosso — Real Vida', $ours);

        foreach ([['seguro_vida_fonte' => null], ['seguro_vida_fonte' => 'manual'], []] as $bank) {
            $label = $writer->seguroVidaLabel($bank);
            $this->assertStringContainsString('proveniência não confirmada', $label);
            $this->assertStringNotContainsString('nosso — Real Vida', $label);
        }
    }
}

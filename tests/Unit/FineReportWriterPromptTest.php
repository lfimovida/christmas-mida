<?php

namespace Tests\Unit;

use App\Services\Fine\FineReportWriter;
use App\Services\Mida\Contracts\MidaProvider;
use PHPUnit\Framework\TestCase;

/**
 * LF-100091 — the FineReportWriter system prompt must restate the exact rules
 * Mida currently violates. This locks the prompt so a refactor cannot silently
 * drop them. No DB, no AI call: a pure assertion on the instructions we send.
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
    }

    public function test_recommendation_is_rule_based_and_never_invents_client_type_criteria(): void
    {
        $prompt = $this->writer()->systemPrompt();

        // The model is told NOT to pick the best bank — the rule appends it…
        $this->assertStringContainsString('NÃO escolhas o melhor banco', $prompt);
        // …and explicitly told NOT to invent client-type criteria (LF-100104 blocked).
        $this->assertStringContainsString('NÃO inventes critérios por tipo de cliente', $prompt);

        // The public label constant advertises the rule-based nature too.
        $this->assertStringContainsString('regra de menor custo', FineReportWriter::RULE_LABEL);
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

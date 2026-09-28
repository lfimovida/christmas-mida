<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * LF-100211 (Chrome parte B, C-5) — depois de um «Gerar de novo» rejeitado, o
 * rascunho anterior continuava à vista e inserível debaixo da mensagem a
 * vermelho, igual a um rascunho novo. Guarda de fonte sobre Detail.jsx (sem
 * harness JS para o painel), como SimMapFinePrefillTest.
 */
class FineReportDraftPanelTest extends TestCase
{
    private function detailSource(): string
    {
        return file_get_contents(base_path('resources/js/Pages/ProcessManagement/Detail.jsx'));
    }

    public function test_a_failed_regeneration_marks_the_visible_draft_as_the_previous_one(): void
    {
        $src = $this->detailSource();
        $start = strpos($src, 'const generateAiDraft = async () => {');
        $end = strpos($src, 'const insertAiDraft = () => {', (int) $start);
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $generate = substr($src, $start, $end - $start);

        // Um rascunho novo limpa a marca; as duas falhas (resposta sem sucesso, 4xx/rede) põem-na.
        $this->assertMatchesRegularExpression('/setAiDraft\(data\.ai_draft \|\| ""\);\s*setAiDraftIsPrevious\(false\);/', $generate);
        $this->assertSame(2, substr_count($generate, 'setAiDraftIsPrevious(true);'));

        $this->assertStringContainsString('data-testid="ai-draft-previous"', $src);
        $this->assertStringContainsString('Rascunho anterior — a nova geração falhou, este não é um rascunho novo.', $src);
        $this->assertStringContainsString("{aiDraftIsPrevious ? 'Inserir o rascunho anterior' : 'Inserir no relatório'}", $src);
    }
}

<?php

namespace Tests\Feature\Mida;

use App\Models\User;
use App\Services\Mida\MidaSystemPrompt;
use App\Services\Mida\MidaToolRegistry;
use App\Services\Mida\MidaWriteGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-1594 — a Mida mostra a prioridade como «Baixa/Média/Alta/Urgente» (o valor
 * gravado não muda) e a pré-visualização aparece uma só vez, no bloco
 * «Ação por confirmar», não também resumida no texto do modelo.
 */
class MidaPriorityLabelAndPreviewOnceTest extends TestCase
{
    use RefreshDatabase;

    public function test_priority_values_read_as_labels(): void
    {
        $this->assertSame('Baixa', MidaToolRegistry::priorityLabel('baixa'));
        $this->assertSame('Média', MidaToolRegistry::priorityLabel('media'));
        $this->assertSame('Alta', MidaToolRegistry::priorityLabel('alta'));
        $this->assertSame('Urgente', MidaToolRegistry::priorityLabel('urgente'));
        $this->assertNull(MidaToolRegistry::priorityLabel(null));
        $this->assertSame('outra', MidaToolRegistry::priorityLabel('outra'));
    }

    public function test_the_confirmation_block_shows_the_label_not_the_raw_value(): void
    {
        $block = MidaWriteGate::block('update_process_priority', 'M-AB12', [
            'process' => 'LFS.10.001',
            'from' => MidaToolRegistry::priorityLabel('media'),
            'to' => MidaToolRegistry::priorityLabel('alta'),
        ]);

        $this->assertStringContainsString('- De: Média', $block);
        $this->assertStringNotContainsString('media', $block);
        $this->assertStringContainsString('Nada foi alterado.', $block);
        $this->assertStringContainsString('«Confirmar»', $block);
    }

    public function test_the_prompt_tells_the_model_not_to_repeat_the_preview(): void
    {
        $prompt = MidaSystemPrompt::build(User::factory()->create(), ['update_process_priority']);

        $this->assertStringNotContainsString('Resuma a pré-visualização', $prompt);
        $this->assertStringNotContainsString('lista curta de "vai acontecer isto"', $prompt);
        $this->assertStringContainsString('NÃO repita nem resuma a pré-visualização', $prompt);
    }
}

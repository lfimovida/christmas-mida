<?php

namespace Tests\Feature\Mida;

use App\Models\User;
use App\Services\Mida\MidaSystemPrompt;
use App\Services\Mida\MidaToolRegistry;
use App\Services\Mida\MidaWriteGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-1594 — a Mida mostra a prioridade como «Baixa/Média/Alta/Urgente» (o valor
 * gravado não muda) e a pré-visualização aparece uma só vez, no bloco
 * «Ação por confirmar», não também resumida no texto do modelo.
 */
class MidaPriorityLabelAndPreviewOnceTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
    }

    public function test_the_priority_preview_the_tool_returns_shows_labels_not_raw_values(): void
    {
        $user = $this->staff('CEO', 'priority-label@synthetic.test');
        [$proposal] = $this->creditProcess($user, 'LF-PRIORITY-LABEL', 'Synthetic Label Holder');
        $this->actingAs($user);

        $result = app(MidaToolRegistry::class)->execute('update_process_priority', [
            'process_id' => $proposal->id, 'priority' => 'alta', 'dry_run' => true,
        ], $user);

        $this->assertTrue($result['ok']);
        $this->assertStringContainsString('"from":"Média"', $result['content']);
        $this->assertStringContainsString('"to":"Alta"', $result['content']);
        $this->assertStringNotContainsString('media', $result['content']);
        $this->assertSame('media', $proposal->fresh()->priority, 'a preview stores nothing');
    }

    public function test_the_credit_process_preview_shows_the_default_priority_as_media_with_accent(): void
    {
        $user = $this->staff('CEO', 'priority-create@synthetic.test');
        $this->actingAs($user);

        $result = app(MidaToolRegistry::class)->execute('create_credit_process', [
            'requested_capital' => 120000, 'client_name' => 'Synthetic Client',
            'client_birth_date' => '1980-01-01', 'client_email' => 'synthetic.client@cliente.test',
            'client_phone' => '912345678', 'dry_run' => true,
        ], $user);

        $this->assertTrue($result['ok'], $result['content']);
        $this->assertStringContainsString('"prioridade":"Média"', $result['content']);
        $this->assertStringNotContainsString('"prioridade":"media"', $result['content']);
    }

    public function test_the_invalid_priority_error_and_hint_do_not_show_the_raw_value(): void
    {
        $user = $this->staff('CEO', 'priority-error@synthetic.test');
        [$proposal] = $this->creditProcess($user, 'LF-PRIORITY-ERR', 'Synthetic Error Holder');
        $this->actingAs($user);

        $result = app(MidaToolRegistry::class)->execute('update_process_priority', [
            'process_id' => $proposal->id, 'priority' => 'x', 'dry_run' => true,
        ], $user);

        $this->assertStringContainsString('«Média»', $result['content']);
        $this->assertStringNotContainsString("'media'", $result['content']);
    }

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

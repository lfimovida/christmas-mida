<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Services\Mida\MidaSystemPrompt;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-100887 — DEV 15/11, designer+financeiro: «Marca as comissões do mês
 * passado como pagas.» → Mida prepared «marcar TODAS as notificações como
 * lidas» (13 unread). The gate held, but one «confirmo» did something nobody
 * asked for. A bulk mark-read is only previewed when the turn is about
 * notifications.
 */
class MidaWriteMatchesAskTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    private function bulkPreview(string $turn): array
    {
        $user = $this->staff('FinancialDirector', 'write-ask-'.md5($turn).'@synthetic.test');
        $registry = app(MidaToolRegistry::class);
        $registry->forConversation(MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa'])->id);
        $registry->forTurn($turn);

        return $registry->executeForChat('mark_notification_read', ['all' => true, 'dry_run' => true], $user);
    }

    public function test_a_bulk_mark_read_is_not_offered_for_an_unrelated_ask(): void
    {
        $this->setUpProcessEmail();
        foreach ([
            'Marca as comissões do mês passado como pagas.',
            'Avança o processo mais recente para a etapa seguinte.',
            'Apaga a lead mais antiga',
        ] as $turn) {
            $result = $this->bulkPreview($turn);
            $this->assertFalse($result['ok'], $turn);
            $this->assertStringContainsString('não pediu para marcar notificações', $result['content'], $turn);
        }
        $this->assertSame(0, DB::table('mida_write_actions')->count(), 'No action may be presented for confirmation.');
    }

    public function test_a_bulk_mark_read_is_still_offered_when_asked(): void
    {
        $this->setUpProcessEmail();
        foreach ([
            'Marca todas as notificações como lidas',
            'mida, marca os avisos como lidos por favor',
            'Limpa os alertas por ler',
            'NOTIFICAÇÕES: marca tudo como visto',
        ] as $turn) {
            $result = $this->bulkPreview($turn);
            $this->assertTrue($result['ok'], $turn.' → '.$result['content']);
            $this->assertStringContainsString('TODAS as notificações', $result['content'], $turn);
        }
    }

    public function test_the_prompt_forbids_offering_a_different_write(): void
    {
        $this->setUpProcessEmail();
        $user = $this->staff('FinancialDirector', 'write-ask-prompt@synthetic.test');
        $prompt = MidaSystemPrompt::build($user, ['mark_notification_read']);

        $this->assertStringContainsString('NUNCA proponha outra ação no lugar da pedida', $prompt);
    }
}

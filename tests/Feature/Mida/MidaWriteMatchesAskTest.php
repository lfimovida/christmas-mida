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
            'limpa o sino',
        ] as $turn) {
            $result = $this->bulkPreview($turn);
            $this->assertTrue($result['ok'], $turn.' → '.$result['content']);
            $this->assertStringContainsString('TODAS as notificações', $result['content'], $turn);
        }
    }

    /** t3z review #1224: the ask often spans two turns. Only the person's own words count. */
    public function test_a_bulk_mark_read_follows_the_persons_previous_turn_or_the_notifications_page(): void
    {
        $this->setUpProcessEmail();
        $user = $this->staff('FinancialDirector', 'write-ask-two-turns@synthetic.test');
        $registry = app(MidaToolRegistry::class);
        $preview = fn () => $registry->executeForChat('mark_notification_read', ['all' => true, 'dry_run' => true], $user);

        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $chat->messages()->create(['role' => 'user', 'content' => 'Tenho notificações por ler?']);
        $chat->messages()->create(['role' => 'assistant', 'content' => 'Tem 13 por ler.']);
        $chat->messages()->create(['role' => 'user', 'content' => 'sim, marca todas']);
        $registry->forConversation($chat->id);
        $registry->forTurn('sim, marca todas');
        $this->assertTrue($preview()['ok'], 'two-turn ask');

        // The model's or a tool's words never open it: only an assistant turn mentions notifications.
        $other = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $other->messages()->create(['role' => 'user', 'content' => 'Marca as comissões como pagas']);
        $other->messages()->create(['role' => 'assistant', 'content' => 'Posso marcar as notificações como lidas.']);
        $other->messages()->create(['role' => 'user', 'content' => 'sim']);
        $registry->forConversation($other->id);
        $registry->forTurn('sim');
        $this->assertFalse($preview()['ok'], 'assistant words do not count');

        $registry->forTurn('marca tudo', ['page' => ['path' => '/notificacoes', 'record' => null]]);
        $this->assertTrue($preview()['ok'], 'notifications page');
        $registry->forTurn('marca tudo', ['page' => ['path' => '/notificacoes-falsas', 'record' => null]]);
        $this->assertFalse($preview()['ok'], 'look-alike path');

        $registry->forTurn('Do ponto de vista fiscal, marca as comissões como pagas');
        $this->assertFalse($preview()['ok'], '«ponto de vista» is not about notifications');
    }

    public function test_the_prompt_forbids_offering_a_different_write(): void
    {
        $this->setUpProcessEmail();
        $user = $this->staff('FinancialDirector', 'write-ask-prompt@synthetic.test');
        $prompt = MidaSystemPrompt::build($user, ['mark_notification_read']);

        $this->assertStringContainsString('NUNCA proponha outra ação no lugar da pedida', $prompt);
    }
}

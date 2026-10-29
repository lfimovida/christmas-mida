<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

/**
 * Benchmark 27/10 (lf-staging-mida): a pré-visualização de uma escrita num
 * processo (nota, etapa, prioridade) gravava a resposta como «Removido». A
 * validação do recibo voltava a correr a pré-visualização com o lock do
 * utilizador já tomado, e o snapshot do processo pedia o lock do processo fora
 * da ordem documentada (processos antes de utilizadores). O «sim, confirma»
 * seguinte chegava sem contexto e a nota nunca era gravada.
 */
class MidaProcessWritePreviewConfirmTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        config(['process_email.enabled' => false]);
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Storage::fake('private');
        Storage::fake('public');
    }

    public function test_a_process_note_preview_survives_and_the_confirmation_writes_the_note(): void
    {
        $user = $this->staff('CEO', 'preview-confirm@synthetic.test');
        [$proposal] = $this->creditProcess($user, 'LF-PREVIEW-CONFIRM', 'Synthetic Confirm Holder');
        $note = 'SYNTHETIC_CONFIRMED_NOTE';
        $provider = (new MidaFakeProvider)
            ->willCallTool('add_process_note', ['process_id' => $proposal->id, 'note' => $note, 'dry_run' => true])
            ->willAnswer('PREVIEW_ASKS_CONFIRMATION')
            ->willCallTool('add_process_note', ['process_id' => $proposal->id, 'note' => $note, 'dry_run' => false], 'call_2')
            ->willAnswer('NOTE_WRITTEN');
        $this->app->instance(MidaProvider::class, $provider);
        // The write runs the platform controller as the signed-in user.
        $this->actingAs($user);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $service = app(MidaChatService::class);

        $preview = $service->send($chat, $user, 'Adiciona uma nota interna ao processo.');

        $this->assertStringStartsWith('PREVIEW_ASKS_CONFIRMATION', $preview->content);
        $this->assertStringStartsWith('PREVIEW_ASKS_CONFIRMATION', $preview->fresh()->content);
        $this->assertStringContainsString('Ação por confirmar', $preview->fresh()->content);
        $this->assertNotSame('Removido', $chat->fresh()->title);
        $this->assertSame(0, DB::table('process_notes')->where('proposal_id', $proposal->id)->where('note', $note)->count());

        $reference = DB::table('mida_write_actions')->where('conversation_id', $chat->id)->value('reference');
        $confirmed = $service->send($chat->fresh(), $user, 'sim, confirma '.$reference);

        // The confirmation turn must carry the preview as history.
        $history = json_encode($provider->requests[2]['messages'] ?? [], JSON_UNESCAPED_UNICODE);
        $this->assertTrue(str_contains($history, 'PREVIEW_ASKS_CONFIRMATION'), 'The confirmation reached the model without the preview.');
        // The server's own record of the write (B1), then what the model said.
        $this->assertSame('Ação '.$reference.' executada: Adicionar nota ao processo.'."\n\n".'NOTE_WRITTEN', $confirmed->content);
        $this->assertSame(1, DB::table('process_notes')->where('proposal_id', $proposal->id)->where('note', $note)->count());
        $this->assertStringStartsWith('PREVIEW_ASKS_CONFIRMATION', $preview->fresh()->content);
        $this->assertStringContainsString('Ação por confirmar', $preview->fresh()->content);
        $this->assertNotSame('Removido', $chat->fresh()->title);
    }

    public static function processChanges(): array
    {
        return [
            'priority' => ['update_process_priority', ['priority' => 'alta'], 'priority', 'alta'],
            'stage' => ['update_process_stage', ['stage' => 'Novo'], 'stage', 'Novo'],
        ];
    }

    /**
     * The confirmed write changes what its own preview showed («de: média»). That
     * preview was consumed by the write, not revoked: the turn must finish and
     * both turns must stay in the history.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('processChanges')]
    public function test_a_confirmed_change_consumes_its_own_preview_without_erasing_it(string $tool, array $change, string $column, string $expected): void
    {
        $user = $this->staff('CEO', $tool.'-confirm@synthetic.test');
        [$proposal] = $this->creditProcess($user, 'LF-'.strtoupper($column).'-CONFIRM', 'Synthetic Change Holder');
        $before = $proposal->{$column};
        $args = ['process_id' => $proposal->id] + $change;
        $provider = (new MidaFakeProvider)
            ->willCallTool($tool, $args + ['dry_run' => true])
            ->willAnswer('CHANGE_PREVIEW')
            ->willCallTool($tool, $args + ['dry_run' => false], 'call_2')
            ->willAnswer('CHANGE_WRITTEN');
        $this->app->instance(MidaProvider::class, $provider);
        $this->actingAs($user);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $service = app(MidaChatService::class);

        $preview = $service->send($chat, $user, 'Muda o processo, por favor.');
        $this->assertStringStartsWith('CHANGE_PREVIEW', $preview->fresh()->content);
        $this->assertSame($before, $proposal->fresh()->{$column});

        $reference = DB::table('mida_write_actions')->where('conversation_id', $chat->id)->value('reference');
        $error = null;
        try {
            $confirmed = $service->send($chat->fresh(), $user, 'sim, confirma '.$reference);
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }

        $this->assertSame($expected, $proposal->fresh()->{$column}, 'The confirmed write must happen.');
        $this->assertNull($error, 'The confirmation turn must finish normally.');
        $this->assertStringStartsWith('Ação '.$reference.' executada: ', $confirmed->fresh()->content);
        $this->assertStringEndsWith("\n\nCHANGE_WRITTEN", $confirmed->fresh()->content);
        $this->assertCount(4, $provider->requests);
        $this->assertSame(
            ['Muda o processo, por favor.', 'CHANGE_PREVIEW', 'sim, confirma '.$reference, strtok((string) $confirmed->fresh()->content, "\n")],
            $chat->fresh()->messages()->orderBy('id')->get()->map(fn ($m) => strtok((string) $m->content, "\n"))->all(),
        );
        $this->assertNotSame('Removido', $chat->fresh()->title);
    }

    /** A real withdrawal between preview and confirmation still wins. */
    public function test_a_withdrawal_between_preview_and_confirmation_blocks_the_write_and_erases_the_preview(): void
    {
        $user = $this->staff('CEO', 'withdrawn-confirm@synthetic.test');
        [$proposal, , $consent] = $this->creditProcess($user, 'LF-WITHDRAWN-CONFIRM', 'Synthetic Withdrawn Holder');
        $args = ['process_id' => $proposal->id, 'priority' => 'alta'];
        $provider = (new MidaFakeProvider)
            ->willCallTool('update_process_priority', $args + ['dry_run' => true])
            ->willAnswer('WITHDRAWN_PREVIEW')
            ->willCallTool('update_process_priority', $args + ['dry_run' => false], 'call_2')
            ->willAnswer('MUST_NOT_BE_WRITTEN');
        $this->app->instance(MidaProvider::class, $provider);
        $this->actingAs($user);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $service = app(MidaChatService::class);
        $preview = $service->send($chat, $user, 'Muda a prioridade, por favor.');
        $this->assertStringStartsWith('WITHDRAWN_PREVIEW', $preview->fresh()->content);

        RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));

        try {
            $service->send($chat->fresh(), $user, 'sim, confirma '.DB::table('mida_write_actions')->where('conversation_id', $chat->id)->value('reference'));
        } catch (\Throwable) {
            // Refusing the turn is an acceptable outcome; writing is not.
        }
        $this->assertSame('media', $proposal->fresh()->priority);
        $this->assertNotSame('WITHDRAWN_PREVIEW', $preview->fresh()->content);
        $this->assertFalse(DB::table('mida_message_fragments')->where('content', 'like', '%WITHDRAWN_PREVIEW%')->exists());
    }
}

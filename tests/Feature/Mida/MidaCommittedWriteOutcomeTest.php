<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Models\ProcessNote;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaToolRegistry;
use App\Services\Mida\MidaWriteGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

/**
 * B1 (Francisco's final audit, 28/10): on staging a confirmed synthetic note
 * WAS saved, yet the user saw a timeout. Once a confirmed write commits, the
 * turn must end with the server's own record of it («Ação M-XXXX executada:
 * …»), persisted, whatever fails afterwards: never «Tente novamente», which
 * invites a duplicate. A retry of the same reference is refused anyway.
 *
 * F2: a message that is not a confirmation cancels the pending previews, and
 * the answer now says so.
 */
class MidaCommittedWriteOutcomeTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    private const NOTE = 'SYNTHETIC_COMMITTED_NOTE';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        config(['process_email.enabled' => false, 'services.mida.enabled' => true, 'services.mida.timeout_seconds' => 90]);
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Storage::fake('private');
        Storage::fake('public');
    }

    public static function failures(): array
    {
        return [
            'provider fails, send' => ['provider', false],
            'provider fails, stream' => ['provider', true],
            'deadline passes, send' => ['deadline', false],
            'deadline passes, stream' => ['deadline', true],
            'bookkeeping throws, send' => ['bookkeeping', false],
            'bookkeeping throws, stream' => ['bookkeeping', true],
        ];
    }

    #[DataProvider('failures')]
    public function test_a_failure_after_the_commit_still_reports_the_executed_write(string $failure, bool $stream): void
    {
        [$user, $proposal, $chat] = $this->fixture($failure.($stream ? '-s' : '-n'));
        $provider = $this->provider()
            ->willCallTool('add_process_note', $this->noteArgs($proposal, true))
            ->willAnswer('PREVIEW');
        app(MidaChatService::class)->send($chat, $user, 'Adiciona a nota.');
        $reference = DB::table('mida_write_actions')->where('conversation_id', $chat->id)->value('reference');
        $executed = 'Ação '.$reference.' executada: Adicionar nota ao processo.';

        $provider->willCallTool('add_process_note', $this->noteArgs($proposal, false), 'call_2');
        match ($failure) {
            // Nothing scripted after the tool: the provider throws on the final call.
            'provider' => null,
            'deadline' => $this->deadlinePassesDuringTheWrite($provider),
            'bookkeeping' => $this->bookkeepingThrowsAfterTheCommit($provider),
        };

        $shown = $this->turn($chat, 'confirmo '.$reference, $stream);

        $this->assertSame(1, $this->notes($proposal), 'The write committed.');
        $this->assertStringContainsString($executed, $shown);
        $this->assertStringNotContainsString('Tente novamente', $shown);
        $this->assertStringContainsString($executed, $this->reloaded($chat), 'A reload shows the executed line.');

        // The retry of the same reference is refused: consumed already.
        config(['services.mida.timeout_seconds' => 90]);
        $retry = $this->provider()
            ->willCallTool('add_process_note', $this->noteArgs($proposal, false), 'call_3')
            ->willAnswer('RETRIED');
        $this->turn($chat, 'confirmo '.$reference, $stream);

        $this->assertSame(1, $this->notes($proposal));
        $last = end($retry->requests)['messages'];
        $this->assertSame(MidaWriteGate::ALREADY_USED, json_decode(end($last)['content'], true)['error'] ?? null);
    }

    public function test_a_disconnect_after_the_commit_still_persists_the_executed_write(): void
    {
        [$user, $proposal, $chat] = $this->fixture('disconnect');
        $provider = $this->provider()
            ->willCallTool('add_process_note', $this->noteArgs($proposal, true))
            ->willAnswer('PREVIEW')
            ->willCallTool('add_process_note', $this->noteArgs($proposal, false), 'call_2')
            ->willAnswer('NEVER_SEEN');
        $service = app(MidaChatService::class);
        $service->send($chat, $user, 'Adiciona a nota.');
        $reference = DB::table('mida_write_actions')->where('conversation_id', $chat->id)->value('reference');

        $answer = $service->stream($chat->fresh(), $user, 'confirmo '.$reference, function (string $event): void {
            if ($event === 'delta') {
                // What the controller's emitter throws once the browser is gone.
                throw new RuntimeException('A conversa já não está disponível.');
            }
        });

        $this->assertSame(1, $this->notes($proposal));
        $this->assertStringContainsString('Ação '.$reference.' executada: Adicionar nota ao processo.', (string) $answer->fresh()->content);
        $this->assertStringContainsString('Ação '.$reference.' executada', $this->reloaded($chat));
    }

    public function test_a_confirmed_write_that_finishes_shows_the_server_line_and_the_model_text(): void
    {
        [$user, $proposal, $chat] = $this->fixture('finished');
        $this->provider()
            ->willCallTool('add_process_note', $this->noteArgs($proposal, true))
            ->willAnswer('PREVIEW')
            ->willCallTool('add_process_note', $this->noteArgs($proposal, false), 'call_2')
            ->willAnswer('NOTA_REGISTADA');
        app(MidaChatService::class)->send($chat, $user, 'Adiciona a nota.');
        $reference = DB::table('mida_write_actions')->where('conversation_id', $chat->id)->value('reference');

        $shown = $this->turn($chat, 'confirmo '.$reference, false);

        $this->assertSame(1, $this->notes($proposal));
        $this->assertStringStartsWith('Ação '.$reference.' executada: Adicionar nota ao processo.', $shown);
        $this->assertStringContainsString('NOTA_REGISTADA', $shown);
    }

    #[DataProvider('modes')]
    public function test_a_non_confirmation_says_which_shown_preview_it_cancelled(bool $stream): void
    {
        [$user, $proposal, $chat] = $this->fixture('cancel'.($stream ? '-s' : '-n'));
        $this->provider()
            ->willCallTool('add_process_note', $this->noteArgs($proposal, true))
            ->willAnswer('PREVIEW')
            ->willAnswer('COMBINADO')
            ->willAnswer('OLA');
        app(MidaChatService::class)->send($chat, $user, 'Adiciona a nota.');
        $reference = DB::table('mida_write_actions')->where('conversation_id', $chat->id)->value('reference');

        $shown = $this->turn($chat, 'Não, deixa estar.', $stream);

        $this->assertStringContainsString('A ação '.$reference.' por confirmar foi cancelada.', $shown);
        $this->assertStringContainsString('COMBINADO', $shown);
        $this->assertStringContainsString('A ação '.$reference.' por confirmar foi cancelada.', $this->reloaded($chat));
        $this->assertNotNull(DB::table('mida_write_actions')->where('reference', $reference)->value('superseded_at'));

        // Nothing pending any more: the next answer carries no notice.
        $next = $this->turn($chat, 'Olá.', $stream);
        $this->assertStringNotContainsString('por confirmar foi cancelada', $next);
    }

    public static function fenceBreaks(): array
    {
        return [
            'actor deactivated, send' => ['deactivated', false],
            'actor deactivated, stream' => ['deactivated', true],
            'conversation transferred, send' => ['transferred', false],
            'conversation transferred, stream' => ['transferred', true],
        ];
    }

    /**
     * R1 (Francisco's review): the post-commit record must go through the same
     * owner fence as any answer. An actor deactivated, or a conversation
     * handed to someone else, after the commit sees nothing and nothing is
     * persisted for them; the write stays committed.
     */
    #[DataProvider('fenceBreaks')]
    public function test_the_executed_record_is_withheld_when_the_owner_fence_fails_after_the_commit(string $break, bool $stream): void
    {
        [$user, $proposal, $chat] = $this->fixture('fence-'.$break.($stream ? '-s' : '-n'));
        $provider = $this->provider()
            ->willCallTool('add_process_note', $this->noteArgs($proposal, true))
            ->willAnswer('PREVIEW');
        app(MidaChatService::class)->send($chat, $user, 'Adiciona a nota.');
        $reference = DB::table('mida_write_actions')->where('conversation_id', $chat->id)->value('reference');
        $before = (int) DB::table('mida_messages')->where('conversation_id', $chat->id)->max('id');
        $other = $this->staff('CEO', 'fence-heir-'.$break.($stream ? '-s' : '-n').'@synthetic.test');
        $this->afterTheCommit(function () use ($break, $user, $chat, $other): void {
            if ($break === 'deactivated') {
                Role::findOrCreate('Inactive', 'web');
                User::find($user->id)->assignRole('Inactive');
            } else {
                DB::table('mida_conversations')->where('id', $chat->id)->update(['user_id' => $other->id]);
            }
        }, throw: false);
        $provider->willCallTool('add_process_note', $this->noteArgs($proposal, false), 'call_2')->willAnswer('AFTER_FENCE');

        $shown = $this->rawTurn($chat, 'confirmo '.$reference, $stream);

        $this->assertSame(1, $this->notes($proposal), 'The write committed.');
        $this->assertStringNotContainsString('executada', $shown);
        $this->assertStringNotContainsString('AFTER_FENCE', $shown);
        $this->assertFalse(DB::table('mida_messages')->where('conversation_id', $chat->id)->where('id', '>', $before)
            ->where('role', 'assistant')->exists(), 'No answer persisted for an actor outside the fence.');
    }

    /** R4: a cancellation is acknowledged, durably, even when the model then fails. */
    #[DataProvider('modes')]
    public function test_a_cancellation_is_acknowledged_when_the_provider_then_fails(bool $stream): void
    {
        [$user, $proposal, $chat] = $this->fixture('cancel-fail'.($stream ? '-s' : '-n'));
        $this->provider()
            ->willCallTool('add_process_note', $this->noteArgs($proposal, true))
            ->willAnswer('PREVIEW');
        app(MidaChatService::class)->send($chat, $user, 'Adiciona a nota.');
        $reference = DB::table('mida_write_actions')->where('conversation_id', $chat->id)->value('reference');

        // Nothing scripted: the provider fails on this turn.
        $shown = $this->turn($chat, 'Não, deixa estar.', $stream);

        $notice = 'A ação '.$reference.' por confirmar foi cancelada.';
        $this->assertStringContainsString($notice, $shown);
        $this->assertStringContainsString('Não foi possível concluir o pedido da Mida.', $shown);
        $this->assertStringContainsString($notice, $this->reloaded($chat));
        $this->assertNotNull(DB::table('mida_write_actions')->where('reference', $reference)->value('superseded_at'));
    }

    public static function modes(): array
    {
        return ['send' => [false], 'stream' => [true]];
    }

    public function test_the_cancelled_notice_names_every_reference(): void
    {
        $this->assertNull(MidaWriteGate::cancelledNotice([]));
        $this->assertSame('As ações M-AAAA, M-CCCC e M-DDDD por confirmar foram canceladas.',
            MidaWriteGate::cancelledNotice(['M-AAAA', 'M-CCCC', 'M-DDDD']));
    }

    // ------------------------------------------------------------- helpers --

    /** The write sleeps past a one-second turn budget; the next step of the turn times out. */
    private function deadlinePassesDuringTheWrite(MidaFakeProvider $provider): void
    {
        config(['services.mida.timeout_seconds' => 1]);
        ProcessNote::created(function (ProcessNote $note): void {
            if ($note->note === self::NOTE) {
                usleep(1_200_000);
            }
        });
        $provider->willAnswer('TOO_LATE');
    }

    /** Post-commit bookkeeping throws once the confirmed write has returned. */
    private function bookkeepingThrowsAfterTheCommit(MidaFakeProvider $provider): void
    {
        $this->afterTheCommit(static fn () => null, throw: true);
        $provider->willAnswer('AFTER_BOOKKEEPING');
    }

    /** Run $hook once the confirmed note write has returned (committed), then optionally throw. */
    private function afterTheCommit(\Closure $hook, bool $throw): void
    {
        $registry = new class(...$this->registryArguments()) extends MidaToolRegistry
        {
            public ?\Closure $hook = null;

            public bool $throw = false;

            public function executeForChat(string $name, #[\SensitiveParameter] array $args, User $user): array
            {
                $result = parent::executeForChat($name, $args, $user);
                if ($this->hook !== null && $name === 'add_process_note' && ($args['dry_run'] ?? true) === false) {
                    ($this->hook)();
                    $this->hook = null;
                    if ($this->throw) {
                        throw new \LogicException('SYNTHETIC_BOOKKEEPING_FAILURE');
                    }
                }

                return $result;
            }
        };
        $registry->hook = $hook;
        $registry->throw = $throw;
        $this->app->instance(MidaToolRegistry::class, $registry);
    }

    /** Everything the user is shown for a turn, whatever its status or events. */
    private function rawTurn(MidaConversation $chat, string $message, bool $stream): string
    {
        if (! $stream) {
            return (string) $this->postJson("/web-api/mida/conversations/{$chat->id}/messages", ['message' => $message, 'shown_message_id' => null])->getContent();
        }

        return (string) $this->post("/web-api/mida/conversations/{$chat->id}/messages/stream", ['message' => $message, 'shown_message_id' => null])->streamedContent();
    }

    private function registryArguments(): array
    {
        $constructor = (new \ReflectionClass(MidaToolRegistry::class))->getConstructor();

        return $constructor === null ? [] : array_map(
            fn (\ReflectionParameter $parameter) => $this->app->make($parameter->getType()->getName()),
            $constructor->getParameters(),
        );
    }

    /** One turn through the HTTP endpoint the widget uses; returns what the user is shown. */
    private function turn(MidaConversation $chat, string $message, bool $stream): string
    {
        if (! $stream) {
            $response = $this->postJson("/web-api/mida/conversations/{$chat->id}/messages", ['message' => $message, 'shown_message_id' => null]);
            $this->assertSame(200, $response->status(), (string) $response->getContent());

            return (string) $response->json('message.content');
        }
        $response = $this->post("/web-api/mida/conversations/{$chat->id}/messages/stream", ['message' => $message, 'shown_message_id' => null]);
        $response->assertOk();
        $events = [];
        foreach (preg_split("/\n\n+/", trim($response->streamedContent())) as $frame) {
            $event = null;
            $data = null;
            foreach (explode("\n", $frame) as $line) {
                if (str_starts_with($line, 'event: ')) {
                    $event = substr($line, 7);
                }
                if (str_starts_with($line, 'data: ')) {
                    $data = json_decode(substr($line, 6), true);
                }
            }
            $events[] = ['event' => $event, 'data' => $data];
        }
        $this->assertSame([], array_values(array_filter($events, fn ($e) => $e['event'] === 'error')), 'No error event after a committed write.');
        $done = array_values(array_filter($events, fn ($e) => $e['event'] === 'done'));
        $this->assertCount(1, $done);

        return (string) $done[0]['data']['content'];
    }

    /** The last assistant message as a reload of the conversation shows it. */
    private function reloaded(MidaConversation $chat): string
    {
        $messages = $this->getJson("/web-api/mida/conversations/{$chat->id}")->assertOk()->json('messages');
        $assistant = array_values(array_filter($messages, fn ($m) => $m['role'] === 'assistant'));

        return (string) end($assistant)['content'];
    }

    private function fixture(string $tag): array
    {
        $user = $this->staff('CEO', $tag.'-committed@synthetic.test');
        [$proposal] = $this->creditProcess($user, 'LF-COMMIT-'.strtoupper($tag), 'Synthetic Committed Holder');
        $this->actingAs($user);

        return [$user, $proposal, MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa'])];
    }

    private function provider(): MidaFakeProvider
    {
        $provider = new MidaFakeProvider;
        $this->app->instance(MidaProvider::class, $provider);

        return $provider;
    }

    private function noteArgs($proposal, bool $dryRun): array
    {
        return ['process_id' => $proposal->id, 'note' => self::NOTE, 'dry_run' => $dryRun];
    }

    private function notes($proposal): int
    {
        return DB::table('process_notes')->where('proposal_id', $proposal->id)->where('note', self::NOTE)->count();
    }
}

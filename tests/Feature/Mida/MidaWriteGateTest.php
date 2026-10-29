<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaWriteGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

/**
 * P1 (27/10): the backend let the chat run a write tool with dry_run=false
 * without any preview shown to, or confirmation from, the user. Only the
 * model's behaviour prevented it, so a prompt injection could write. A write
 * now runs only by consuming a preview presented to this user in this
 * conversation, for the same tool and arguments, unexpired and unconsumed,
 * re-validated at confirm time and confirmed by the user's own message.
 */
class MidaWriteGateTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    private const NOTE = 'SYNTHETIC_GATE_NOTE';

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

    public function test_a_write_without_a_preview_is_refused(): void
    {
        [$user, $proposal, $chat] = $this->fixture('no-preview');
        $provider = $this->provider()
            ->willCallTool('add_process_note', $this->noteArgs($proposal, false))
            ->willAnswer('INJECTED_WRITE');

        app(MidaChatService::class)->send($chat, $user, 'sim, confirma');

        $this->assertSame(0, $this->notes($proposal));
        $this->assertToolResult($provider, 1, MidaWriteGate::NO_PREVIEW);
    }

    public function test_a_preview_and_its_write_in_the_same_turn_are_refused(): void
    {
        [$user, $proposal, $chat] = $this->fixture('same-turn');
        $provider = $this->provider()
            ->willCallTool('add_process_note', $this->noteArgs($proposal, true))
            ->willCallTool('add_process_note', $this->noteArgs($proposal, false), 'call_2')
            ->willAnswer('SAME_TURN');

        app(MidaChatService::class)->send($chat, $user, 'sim, adiciona a nota');

        $this->assertSame(0, $this->notes($proposal));
        $this->assertToolResult($provider, 2, MidaWriteGate::NO_PREVIEW);
    }

    public function test_a_confirm_with_altered_arguments_is_refused(): void
    {
        [$user, $proposal, $chat] = $this->fixture('altered');
        $provider = $this->previewThen($user, $proposal, $chat, ['process_id' => $proposal->id, 'note' => 'OUTRA NOTA', 'dry_run' => false]);

        $this->assertSame(0, DB::table('process_notes')->where('proposal_id', $proposal->id)->count());
        $this->assertToolResult($provider, 3, MidaWriteGate::CHANGED_ARGUMENTS);
    }

    /** DEV 29/10: one «adiciona uma nota» gave two pending previews (M-2K9D, M-7PP9) in the same turn. */
    public function test_two_identical_previews_in_one_turn_give_one_pending_action(): void
    {
        [$user, $proposal, $chat] = $this->fixture('duplicate');
        $provider = $this->provider()
            ->willCallTool('add_process_note', $this->noteArgs($proposal, true))
            ->willCallTool('add_process_note', ['note' => self::NOTE, 'dry_run' => true, 'process_id' => $proposal->id], 'call_2')
            ->willAnswer('PREVIEW')
            ->willCallTool('add_process_note', $this->noteArgs($proposal, false), 'call_3')
            ->willAnswer('WRITTEN');
        $service = app(MidaChatService::class);
        $service->send($chat, $user, 'Adiciona a nota.');

        $actions = DB::table('mida_write_actions')->where('conversation_id', $chat->id)->get();
        $this->assertCount(1, $actions);
        $reference = (string) $actions[0]->reference;
        // Presented: the one server block reached the answer the user sees.
        $this->assertNotNull($actions[0]->presented_at);
        $this->assertSame([$reference], app(MidaWriteGate::class)->pendingReferences($chat->id, $user));

        // A bare «sim» still never confirms; the reference does, once.
        $service->send($chat->fresh(), $user, 'sim, confirma '.$reference);
        $this->assertSame(1, $this->notes($proposal));
    }

    public function test_a_different_argument_or_another_turn_is_a_new_preview(): void
    {
        [$user, $proposal, $chat] = $this->fixture('distinct');
        $this->provider()
            ->willCallTool('add_process_note', $this->noteArgs($proposal, true))
            ->willCallTool('add_process_note', ['process_id' => $proposal->id, 'note' => 'OUTRA NOTA', 'dry_run' => true], 'call_2')
            ->willAnswer('TWO_PREVIEWS')
            ->willCallTool('add_process_note', $this->noteArgs($proposal, true), 'call_3')
            ->willAnswer('NEXT_TURN');
        $service = app(MidaChatService::class);
        $service->send($chat, $user, 'Adiciona as duas notas.');
        $first = DB::table('mida_write_actions')->where('conversation_id', $chat->id)->orderBy('id')->pluck('reference')->all();
        $this->assertCount(2, array_unique($first));

        $service->send($chat->fresh(), $user, 'Afinal só a primeira, mostra outra vez.');
        $rows = DB::table('mida_write_actions')->where('conversation_id', $chat->id)->orderBy('id')->get();
        $this->assertCount(3, $rows);
        $this->assertNotContains($rows[2]->reference, $first);
        $this->assertNotNull($rows[0]->superseded_at);
        $this->assertNull($rows[2]->superseded_at);
    }

    public function test_an_expired_preview_is_refused(): void
    {
        [$user, $proposal, $chat] = $this->fixture('expired');
        $provider = $this->previewThen($user, $proposal, $chat, $this->noteArgs($proposal, false),
            fn () => $this->travel(MidaWriteGate::TTL_MINUTES + 1)->minutes());

        $this->assertSame(0, $this->notes($proposal));
        $this->assertToolResult($provider, 3, MidaWriteGate::EXPIRED);
    }

    public function test_a_turn_the_user_did_not_confirm_is_refused(): void
    {
        [$user, $proposal, $chat] = $this->fixture('unconfirmed');
        $provider = $this->previewThen($user, $proposal, $chat, $this->noteArgs($proposal, false), null, 'Mostra-me antes as notas.');

        $this->assertSame(0, $this->notes($proposal));
        $this->assertToolResult($provider, 3, MidaWriteGate::NOT_CONFIRMED);
    }

    public function test_a_double_confirm_writes_once(): void
    {
        [$user, $proposal, $chat] = $this->fixture('double');
        $provider = $this->provider()
            ->willCallTool('add_process_note', $this->noteArgs($proposal, true))
            ->willAnswer('PREVIEW')
            ->willCallTool('add_process_note', $this->noteArgs($proposal, false), 'call_2')
            ->willCallTool('add_process_note', $this->noteArgs($proposal, false), 'call_3')
            ->willAnswer('WRITTEN')
            ->willCallTool('add_process_note', $this->noteArgs($proposal, false), 'call_4')
            ->willAnswer('RETRIED');
        $service = app(MidaChatService::class);
        $service->send($chat, $user, 'Adiciona a nota.');
        $reference = DB::table('mida_write_actions')->where('conversation_id', $chat->id)->value('reference');
        $service->send($chat->fresh(), $user, 'sim, confirma '.$reference);
        $service->send($chat->fresh(), $user, 'sim, confirma outra vez '.$reference);

        $this->assertSame(1, $this->notes($proposal));
        $this->assertToolResult($provider, 4, MidaWriteGate::ALREADY_USED);
        $this->assertToolResult($provider, 6, MidaWriteGate::ALREADY_USED);
    }

    public function test_a_preview_can_be_consumed_only_once(): void
    {
        [$user, $proposal, $chat] = $this->fixture('atomic');
        $this->provider()->willCallTool('add_process_note', $this->noteArgs($proposal, true))->willAnswer('PREVIEW');
        app(MidaChatService::class)->send($chat, $user, 'Adiciona a nota.');
        $action = DB::table('mida_write_actions')->where('conversation_id', $chat->id)->first();
        $this->assertNotNull($action->presented_at);
        $gate = app(MidaWriteGate::class);

        $this->assertTrue($gate->consume($action));
        $this->assertFalse($gate->consume($action));
    }

    public function test_the_gate_stores_no_arguments_or_preview_text(): void
    {
        [$user, $proposal, $chat] = $this->fixture('no-text');
        $this->provider()->willCallTool('add_process_note', $this->noteArgs($proposal, true))->willAnswer('PREVIEW');
        app(MidaChatService::class)->send($chat, $user, 'Adiciona a nota.');

        $row = (array) DB::table('mida_write_actions')->where('conversation_id', $chat->id)->first();
        $this->assertStringNotContainsString(self::NOTE, json_encode($row));
        $this->assertStringNotContainsString('LF-GATE', json_encode($row));

        $chat->delete();
        $this->assertSame(0, DB::table('mida_write_actions')->count());
    }

    public function test_the_scheduled_prune_deletes_expired_previews_and_orphans_only(): void
    {
        [$user, $proposal, $chat] = $this->fixture('prune');
        $this->provider()->willCallTool('add_process_note', $this->noteArgs($proposal, true))->willAnswer('PREVIEW');
        app(MidaChatService::class)->send($chat, $user, 'Adiciona a nota.');
        $kept = DB::table('mida_write_actions')->where('conversation_id', $chat->id)->value('id');
        $base = (array) DB::table('mida_write_actions')->where('id', $kept)->first();
        unset($base['id']);
        $expired = DB::table('mida_write_actions')->insertGetId(['expires_at' => now()->subDays(2)] + $base);
        $orphan = DB::table('mida_write_actions')->insertGetId(['conversation_id' => $chat->id + 1000] + $base);

        $this->artisan('mida:prune-write-actions')->assertSuccessful();

        $remaining = DB::table('mida_write_actions')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertSame([(int) $kept], $remaining, 'expired '.$expired.' and orphan '.$orphan.' must be gone');
    }

    /** Francisco's review: actions created before the targets table get targets by backfill and are purged. */
    public function test_a_legacy_action_without_targets_is_purged_after_the_upgrade(): void
    {
        [$user, $proposal, $chat] = $this->fixture('legacy-targets');
        $this->provider()->willCallTool('add_process_note', $this->noteArgs($proposal, true))->willAnswer('PREVIEW');
        app(MidaChatService::class)->send($chat, $user, 'Adiciona a nota.');
        DB::table('mida_write_action_targets')->delete();

        (require base_path('database/migrations/2026_10_27_130000_create_mida_write_action_targets_table.php'))->up();
        app(MidaWriteGate::class)->purgeProcess($proposal->id);

        $this->assertFalse(DB::table('mida_write_actions')->where('conversation_id', $chat->id)->exists());
    }

    private function fixture(string $tag): array
    {
        $user = $this->staff('CEO', $tag.'-gate@synthetic.test');
        [$proposal] = $this->creditProcess($user, 'LF-GATE-'.strtoupper($tag), 'Synthetic Gate Holder');
        $this->actingAs($user);

        return [$user, $proposal, MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa'])];
    }

    private function provider(): MidaFakeProvider
    {
        $provider = new MidaFakeProvider;
        $this->app->instance(MidaProvider::class, $provider);

        return $provider;
    }

    private function previewThen($user, $proposal, MidaConversation $chat, array $confirmArgs, ?\Closure $between = null, ?string $confirmText = null): MidaFakeProvider
    {
        $provider = $this->provider()
            ->willCallTool('add_process_note', $this->noteArgs($proposal, true))
            ->willAnswer('PREVIEW')
            ->willCallTool('add_process_note', $confirmArgs, 'call_2')
            ->willAnswer('AFTER_CONFIRM');
        $service = app(MidaChatService::class);
        $service->send($chat, $user, 'Adiciona a nota.');
        // A bare «sim» never executes: the confirmation names the reference.
        $reference = DB::table('mida_write_actions')->where('conversation_id', $chat->id)->value('reference');
        if ($between) {
            $between();
        }
        $service->send($chat->fresh(), $user, $confirmText ?? 'sim, confirma '.$reference);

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

    /** The tool result the model received in request $index (0-based). */
    private function assertToolResult(MidaFakeProvider $provider, int $index, string $expected): void
    {
        $messages = $provider->requests[$index]['messages'] ?? [];
        $last = end($messages);
        $this->assertSame('tool', $last['role'] ?? null);
        $this->assertSame($expected, json_decode($last['content'], true)['error'] ?? null);
    }
}

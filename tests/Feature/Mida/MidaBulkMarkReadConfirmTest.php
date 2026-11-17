<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Models\User;
use App\Notifications\AcademyContractReadyNotification;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

/**
 * LF-100887 follow-up (deploy 15 review, 16/11): the intent guard of #1224 ran
 * again when the preview was re-checked (MidaWriteGate::authorize and
 * MidaToolEvidence replay it on a fresh, context-free registry), so a
 * legitimate «marca todas as notificações como lidas» could never be
 * confirmed. The guard belongs to the turn that issues the preview; the
 * confirmation keeps every gate check.
 */
class MidaBulkMarkReadConfirmTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    private const ASK = 'Marca todas as notificações como lidas';

    private const BULK_PREVIEW = ['all' => true, 'dry_run' => true];

    private const BULK_WRITE = ['all' => true, 'dry_run' => false];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        config(['process_email.enabled' => false]);
        Http::preventStrayRequests();
        Mail::fake();
        Storage::fake('private');
        Storage::fake('public');
    }

    public function test_a_legitimate_ask_is_previewed_changes_nothing_and_runs_once_confirmed(): void
    {
        [$user, $chat] = $this->fixture('legit');
        $this->provider()
            ->willCallTool('mark_notification_read', self::BULK_PREVIEW)->willAnswer('PREVIEW')
            ->willCallTool('mark_notification_read', self::BULK_WRITE, 'call_2')->willAnswer('DONE');
        $service = app(MidaChatService::class);

        $service->send($chat, $user, self::ASK);
        $this->assertNotSame('', $this->ref($chat), 'the preview was presented');
        $this->assertSame(3, $this->unread($user), 'nothing changes before the confirmation');

        $service->send($chat->fresh(), $user, 'confirmo '.$this->ref($chat));
        $this->assertSame(0, $this->unread($user), 'the confirmed bulk mark-read runs');
    }

    public function test_an_unrelated_ask_gets_no_bulk_mark_read_to_confirm(): void
    {
        [$user, $chat] = $this->fixture('unrelated');
        $this->provider()
            ->willCallTool('mark_notification_read', self::BULK_PREVIEW)->willAnswer('PREVIEW')
            ->willCallTool('mark_notification_read', self::BULK_WRITE, 'call_2')->willAnswer('DONE');
        $service = app(MidaChatService::class);

        $service->send($chat, $user, 'Marca as comissões do mês passado como pagas.');
        $this->assertSame(0, DB::table('mida_write_actions')->where('conversation_id', $chat->id)->count());
        $service->send($chat->fresh(), $user, 'confirmo');
        $this->assertSame(3, $this->unread($user));
    }

    public function test_a_write_without_a_presented_preview_is_refused(): void
    {
        [$user, $chat] = $this->fixture('no-preview');
        $this->provider()->willCallTool('mark_notification_read', self::BULK_WRITE)->willAnswer('DONE');

        app(MidaChatService::class)->send($chat, $user, 'Marca todas as notificações como lidas, já, confirmo M-AAAA');
        $this->assertSame(3, $this->unread($user));
    }

    public function test_arguments_changed_after_the_preview_are_refused(): void
    {
        [$user, $chat] = $this->fixture('changed');
        $one = (string) DB::table('notifications')->where('notifiable_id', $user->id)->value('id');
        $this->provider()
            ->willCallTool('mark_notification_read', self::BULK_PREVIEW)->willAnswer('PREVIEW')
            ->willCallTool('mark_notification_read', ['notification_id' => $one, 'dry_run' => false], 'call_2')->willAnswer('DONE');
        $service = app(MidaChatService::class);

        $service->send($chat, $user, self::ASK);
        $service->send($chat->fresh(), $user, 'confirmo '.$this->ref($chat));
        $this->assertSame(3, $this->unread($user));
    }

    public function test_a_used_confirmation_is_not_used_again(): void
    {
        [$user, $chat] = $this->fixture('reuse');
        $this->provider()
            ->willCallTool('mark_notification_read', self::BULK_PREVIEW)->willAnswer('PREVIEW')
            ->willCallTool('mark_notification_read', self::BULK_WRITE, 'call_2')->willAnswer('DONE')
            ->willCallTool('mark_notification_read', self::BULK_WRITE, 'call_3')->willAnswer('AGAIN');
        $service = app(MidaChatService::class);

        $service->send($chat, $user, self::ASK);
        $reference = $this->ref($chat);
        $service->send($chat->fresh(), $user, 'confirmo '.$reference);
        $this->assertSame(0, $this->unread($user));

        $this->notify($user, 2);
        $service->send($chat->fresh(), $user, 'confirmo '.$reference);
        $this->assertSame(2, $this->unread($user), 'a consumed confirmation runs nothing');
    }

    public function test_an_expired_confirmation_is_refused(): void
    {
        [$user, $chat] = $this->fixture('expired');
        $this->provider()
            ->willCallTool('mark_notification_read', self::BULK_PREVIEW)->willAnswer('PREVIEW')
            ->willCallTool('mark_notification_read', self::BULK_WRITE, 'call_2')->willAnswer('DONE');
        $service = app(MidaChatService::class);

        $service->send($chat, $user, self::ASK);
        $reference = $this->ref($chat);
        $this->travel(11)->minutes();
        $service->send($chat->fresh(), $user, 'confirmo '.$reference);
        $this->assertSame(3, $this->unread($user));
    }

    public function test_another_user_cannot_confirm_the_preview(): void
    {
        [$owner, $chat] = $this->fixture('owner');
        $this->provider()
            ->willCallTool('mark_notification_read', self::BULK_PREVIEW)->willAnswer('PREVIEW')
            ->willCallTool('mark_notification_read', self::BULK_WRITE, 'call_2')->willAnswer('DONE');
        $service = app(MidaChatService::class);
        $service->send($chat, $owner, self::ASK);
        $reference = $this->ref($chat);

        [$intruder, $theirs] = $this->fixture('intruder');
        $service->send($theirs, $intruder, 'confirmo '.$reference);

        $this->assertSame(3, $this->unread($owner));
        $this->assertSame(3, $this->unread($intruder));
        $this->assertNull(DB::table('mida_write_actions')->where('reference', $reference)->value('consumed_at'));
    }

    /** @return array{0: User, 1: MidaConversation} */
    private function fixture(string $tag): array
    {
        $user = $this->staff('FinancialDirector', 'bulk-'.$tag.'@synthetic.test');
        $this->notify($user, 3);
        $this->actingAs($user);

        return [$user, MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa'])];
    }

    private function notify(User $user, int $count): void
    {
        foreach (range(1, $count) as $i) {
            DB::table('notifications')->insert([
                'id' => (string) Str::uuid(), 'type' => AcademyContractReadyNotification::class,
                'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id,
                'data' => json_encode(['message' => 'Sintética '.$i]), 'read_at' => null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function unread(User $user): int
    {
        return $user->unreadNotifications()->count();
    }

    private function ref(MidaConversation $chat): string
    {
        return (string) DB::table('mida_write_actions')->where('conversation_id', $chat->id)->whereNull('consumed_at')
            ->whereNull('superseded_at')->whereNotNull('presented_at')->orderByDesc('id')->value('reference');
    }

    private function provider(): MidaFakeProvider
    {
        $provider = new MidaFakeProvider;
        $this->app->instance(MidaProvider::class, $provider);

        return $provider;
    }
}

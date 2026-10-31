<?php

namespace Tests\Feature\Mida;

use App\Models\MidaMeeting;
use App\Models\User;
use App\Services\MidaMeet\MeetingAuthority;
use App\Services\MidaMeet\MeetingInformation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * André 29/10: a declaração do organizador na criação da reunião é a
 * autoridade para a Mida entrar e captar. O worker pergunta em
 * POST /api/mida-meet/{uuid}/authority (callback_token + HMAC do
 * MIDA_MEET_WORKER_TOKEN) e só aceita respostas assinadas.
 */
final class MidaMeetAuthorityTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'worker-secret-for-authority-tests';

    private User $ceo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Mail::fake();
        Storage::fake('local');
        Role::findOrCreate('CEO', 'web');
        $this->ceo = User::factory()->create(['email' => 'ceo@example.test', 'email_verified_at' => now()]);
        $this->ceo->assignRole('CEO');
        config(['services.mida_meet.worker_url' => 'http://worker.test', 'services.mida_meet.worker_token' => self::KEY]);
    }

    private function meeting(array $extra = [], bool $ticked = true, bool $informed = true): MidaMeeting
    {
        $meeting = new MidaMeeting(array_merge([
            'uuid' => (string) Str::uuid(), 'generation' => (string) Str::uuid(),
            'title' => 'Reunião autorizada', 'platform' => 'zoom',
            'join_url' => 'https://zoom.us/j/123', 'variant' => 'web_4_core',
            'requested_by' => $this->ceo->id, 'status' => MidaMeeting::STATUS_JOINING,
            'muted' => false, 'suggestions_enabled' => true,
            'callback_token_hash' => hash('sha256', 'callback'),
        ], $extra));
        if ($ticked) {
            MeetingAuthority::record($meeting, $this->ceo);
        }
        // The notices precede Mida's entry (prepare refuses a meeting that already has a bot).
        $late = array_intersect_key($meeting->getAttributes(), array_flip(['bot_id', 'started_at']));
        if ($informed && $late) {
            $meeting->forceFill(array_fill_keys(array_keys($late), null));
        }
        $meeting->save();
        if ($informed) {
            \Tests\Fixtures\MidaMeetingNotificationFake::install();
            MeetingInformation::prepare($meeting, $this->ceo, [$this->ceo->email], true);
            if ($late) {
                $meeting->refresh()->forceFill($late)->save();
            }
        }

        return $meeting->refresh();
    }

    /** @return array{0: TestResponse, 1: string} */
    private function ask(MidaMeeting $meeting, array $body = [], ?string $token = 'callback', ?string $key = self::KEY, ?string $raw = null): array
    {
        $body = array_merge(['operation' => 'join', 'uuid' => $meeting->uuid, 'generation' => $meeting->generation,
            'bot_id' => null, 'phase' => 'live', 'nonce' => 'nonce-'.Str::random(24)], $body);
        $raw ??= json_encode($body);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        if ($token !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        }
        if ($key !== null) {
            $server['HTTP_X_MIDA_MEET_SIGNATURE'] = hash_hmac('sha256', $raw, $key);
        }

        return [$this->call('POST', "/api/mida-meet/{$meeting->uuid}/authority", [], [], [], $server, $raw), $body['nonce']];
    }

    private function assertSigned(TestResponse $response, string $nonce): void
    {
        $this->assertSame(hash_hmac('sha256', $nonce.'.'.$response->getContent(), self::KEY), $response->headers->get('X-Mida-Meet-Signature'),
            'a resposta tem de vir assinada sobre <nonce>.<corpo>');
    }

    private function denied(MidaMeeting $meeting, array $body, string $reason): void
    {
        [$response, $nonce] = $this->ask($meeting, $body);
        $response->assertStatus(423)->assertJson(['verified' => false, 'reason' => $reason]);
        $this->assertSigned($response, $nonce);
    }

    private function storePayload(array $extra = []): array
    {
        return array_merge([
            'title' => 'Reunião com declaração', 'platform' => 'zoom',
            'join_url' => 'https://zoom.us/j/987', 'variant' => 'web_4_core', 'suggestions_enabled' => true,
            'information_confirmed' => true, 'information_version' => MeetingInformation::VERSION,
            'authority_confirmed' => true, 'authority_version' => MeetingAuthority::VERSION,
            'invitee_emails' => [],
        ], $extra);
    }

    // ── a declaração no formulário ───────────────────────────────────────

    public function test_the_organizer_tick_is_required_server_side(): void
    {
        Http::fake();
        $absent = $this->storePayload();
        unset($absent['authority_confirmed']);
        $this->actingAs($this->ceo)->postJson(route('mida-meetings.store'), $absent)
            ->assertStatus(422)->assertJsonValidationErrors('authority_confirmed');
        $this->actingAs($this->ceo)->post(route('mida-meetings.store'), $this->storePayload(['authority_confirmed' => false]))
            ->assertSessionHasErrors('authority_confirmed');
        $this->actingAs($this->ceo)->post(route('mida-meetings.store'), $this->storePayload(['authority_version' => 'old']))
            ->assertSessionHasErrors('authority_version');
        $this->assertDatabaseCount('mida_meetings', 0);
        Http::assertNothingSent();
    }

    public function test_the_tick_records_who_when_and_the_text_version(): void
    {
        Http::fake(fn (HttpRequest $r) => Http::response(['bot_id' => 'bot-1', 'avatar_url' => 'https://worker.test/a'], 201));
        $this->travelTo(now()->startOfMinute());
        $this->actingAs($this->ceo)->post(route('mida-meetings.store'), $this->storePayload())->assertSessionHasNoErrors()->assertRedirect();

        $meeting = MidaMeeting::firstOrFail();
        $this->assertSame($this->ceo->id, $meeting->organizer_authority_by);
        $this->assertTrue($meeting->organizer_authority_at->equalTo(now()));
        $this->assertSame(MeetingAuthority::VERSION, $meeting->organizer_authority_version);
        $this->assertNull($meeting->organizer_authority_revoked_at);
        $this->assertTrue(MeetingAuthority::present($meeting));
    }

    public function test_the_create_page_shows_the_authority_text(): void
    {
        $this->actingAs($this->ceo)->get(route('mida-meetings.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('authorityNotice.version', MeetingAuthority::VERSION)
                ->where('authorityNotice.text', MeetingAuthority::TEXT));
    }

    // ── o endpoint do worker ─────────────────────────────────────────────

    public function test_a_ticked_meeting_is_verified_for_join_with_a_signed_proof(): void
    {
        $meeting = $this->meeting();
        [$response, $nonce] = $this->ask($meeting);

        $response->assertOk()->assertJson([
            'verified' => true, 'operation' => 'join', 'uuid' => $meeting->uuid, 'generation' => $meeting->generation,
            'botId' => null, 'nonce' => $nonce, 'participantIds' => [], 'zoomConfUserIds' => [],
            'admissionsControlled' => false, 'postProcessingAllowed' => true,
            'noticeVersion' => MeetingAuthority::VERSION, 'policyVersion' => MeetingAuthority::POLICY_VERSION,
            'organiserAttestation' => ['procedure' => MeetingAuthority::PROCEDURE, 'evidenceHash' => MeetingAuthority::evidenceHash($meeting)],
        ]);
        $this->assertSigned($response, $nonce);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $response->json('evidenceHash'));
        $expires = strtotime($response->json('expiresAt'));
        $this->assertGreaterThan(time(), $expires);
        $this->assertLessThanOrEqual(time() + MeetingAuthority::TTL_SECONDS + 1, $expires);
    }

    public function test_a_meeting_without_the_tick_is_never_authorised(): void
    {
        $this->denied($this->meeting([], false), [], 'organizer_authority_missing');

        // A declaration by someone other than the organiser is not the organiser's.
        $other = User::factory()->create();
        $meeting = $this->meeting([], false);
        MeetingAuthority::record($meeting, $other);
        $meeting->save();
        $this->denied($meeting, [], 'organizer_authority_missing');

        $stale = $this->meeting();
        $stale->forceFill(['organizer_authority_version' => 'mida-organizer-authority-v0'])->save();
        $this->denied($stale, [], 'organizer_authority_missing');
    }

    public function test_generation_and_bot_binding(): void
    {
        $meeting = $this->meeting(['bot_id' => 'bot-1', 'status' => MidaMeeting::STATUS_LIVE]);
        $this->denied($meeting, ['operation' => 'capture', 'bot_id' => 'bot-1', 'generation' => (string) Str::uuid()], 'generation_mismatch');
        $this->denied($meeting, ['operation' => 'capture', 'bot_id' => 'bot-2'], 'bot_mismatch');
        $this->denied($meeting, ['operation' => 'capture', 'bot_id' => null], 'bot_mismatch');
        // A join for a meeting whose bot already exists is a second bot.
        $this->denied($meeting, ['operation' => 'join', 'bot_id' => null], 'bot_mismatch');

        [$ok, $nonce] = $this->ask($meeting, ['operation' => 'capture', 'bot_id' => 'bot-1']);
        $ok->assertOk()->assertJson(['verified' => true, 'operation' => 'capture', 'botId' => 'bot-1']);
        $this->assertSigned($ok, $nonce);
        $this->ask($meeting, ['operation' => 'lease', 'bot_id' => 'bot-1'])[0]->assertOk();

        // Capture needs the bot the platform recorded.
        $unbound = $this->meeting();
        $this->denied($unbound, ['operation' => 'capture', 'bot_id' => 'bot-9'], 'bot_not_recorded');
        $this->denied($unbound, ['operation' => 'awaiting', 'bot_id' => null], 'bot_required');
        $this->ask($unbound, ['operation' => 'awaiting', 'bot_id' => 'bot-9'])[0]->assertOk();
    }

    /** André 30/10: the worker starts capture by itself, so the check «Pedir verificação» made lives here. */
    public function test_capture_needs_the_participant_notices_the_button_required(): void
    {
        $meeting = $this->meeting(['bot_id' => 'bot-1', 'status' => MidaMeeting::STATUS_LIVE], true, false);
        $this->assertFalse(MeetingInformation::ready($meeting));
        $this->denied($meeting, ['operation' => 'capture', 'bot_id' => 'bot-1'], 'information_not_ready');
        // Joining and waiting in the room do not capture, so they are not held by it.
        $this->ask($meeting, ['operation' => 'awaiting', 'bot_id' => 'bot-1'])[0]->assertOk();

        $informed = $this->meeting(['bot_id' => 'bot-1', 'status' => MidaMeeting::STATUS_LIVE]);
        $this->assertTrue(MeetingInformation::ready($informed));
        $this->ask($informed, ['operation' => 'capture', 'bot_id' => 'bot-1'])[0]->assertOk()->assertJson(['verified' => true]);
    }

    public function test_ended_failed_purged_and_deleted_meetings_are_refused(): void
    {
        $ended = $this->meeting(['bot_id' => 'bot-1', 'status' => MidaMeeting::STATUS_ENDED]);
        $this->denied($ended, ['operation' => 'capture', 'bot_id' => 'bot-1'], 'meeting_not_active');
        $this->denied($ended, ['operation' => 'lease', 'bot_id' => 'bot-1', 'phase' => 'live'], 'meeting_not_active');
        // After the call only the minutes of what was captured stay authorised.
        $this->ask($ended, ['operation' => 'lease', 'bot_id' => 'bot-1', 'phase' => 'post'])[0]->assertOk();

        $failed = $this->meeting(['bot_id' => 'bot-1', 'status' => MidaMeeting::STATUS_FAILED]);
        $this->denied($failed, ['operation' => 'lease', 'bot_id' => 'bot-1', 'phase' => 'post'], 'meeting_not_active');

        $purged = $this->meeting(['bot_id' => 'bot-1', 'status' => MidaMeeting::STATUS_LIVE]);
        $purged->forceFill(['data_purged_at' => now()])->save();
        $this->denied($purged, ['operation' => 'lease', 'bot_id' => 'bot-1'], 'meeting_gone');

        $deleted = $this->meeting(['bot_id' => 'bot-1', 'status' => MidaMeeting::STATUS_LIVE]);
        $copy = clone $deleted;
        $deleted->delete();
        [$response, $nonce] = $this->ask($copy, ['operation' => 'lease', 'bot_id' => 'bot-1']);
        $response->assertStatus(410)->assertJson(['verified' => false, 'reason' => 'meeting_gone']);
        $this->assertSigned($response, $nonce);
    }

    public function test_removing_mida_revokes_live_authority(): void
    {
        Http::fake(['*' => Http::response(['ok' => true], 200)]);
        $meeting = $this->meeting(['bot_id' => 'bot-1', 'status' => MidaMeeting::STATUS_LIVE]);
        $this->ask($meeting, ['operation' => 'lease', 'bot_id' => 'bot-1'])[0]->assertOk();

        $this->actingAs($this->ceo)->post(route('mida-meetings.action', $meeting->uuid), ['action' => 'leave'])->assertRedirect();
        $meeting->refresh();
        $this->assertNotNull($meeting->organizer_authority_revoked_at);

        $this->denied($meeting, ['operation' => 'lease', 'bot_id' => 'bot-1'], 'authority_revoked');
        $this->denied($meeting, ['operation' => 'capture', 'bot_id' => 'bot-1'], 'authority_revoked');
        $this->denied($meeting, ['operation' => 'awaiting', 'bot_id' => 'bot-1'], 'authority_revoked');
        // The minutes of what was captured before the removal can still be produced.
        $this->ask($meeting, ['operation' => 'lease', 'bot_id' => 'bot-1', 'phase' => 'post'])[0]->assertOk();
    }

    public function test_the_time_window_around_the_declaration(): void
    {
        $meeting = $this->meeting();
        $this->travel(MeetingAuthority::JOIN_WINDOW_MINUTES + 1)->minutes();
        $this->denied($meeting, ['operation' => 'join'], 'join_window_expired');

        $live = $this->meeting(['bot_id' => 'bot-1', 'status' => MidaMeeting::STATUS_LIVE]);
        $this->ask($live, ['operation' => 'lease', 'bot_id' => 'bot-1'])[0]->assertOk();
        $this->travel(MeetingAuthority::SESSION_HOURS)->hours();
        $this->travel(1)->minutes();
        $this->denied($live, ['operation' => 'lease', 'bot_id' => 'bot-1'], 'outside_window');
    }

    public function test_the_proof_never_outlives_the_session_window(): void
    {
        $live = $this->meeting(['bot_id' => 'bot-1', 'status' => MidaMeeting::STATUS_LIVE]);
        $this->travel(MeetingAuthority::SESSION_HOURS * 60 - 1)->minutes();
        [$response] = $this->ask($live, ['operation' => 'lease', 'bot_id' => 'bot-1']);
        $response->assertOk();
        $this->assertLessThanOrEqual($live->organizer_authority_at->copy()->addHours(MeetingAuthority::SESSION_HOURS)->timestamp, strtotime($response->json('expiresAt')));
    }

    public function test_requests_without_both_secrets_are_rejected(): void
    {
        $meeting = $this->meeting();

        // No signature / wrong key / tampered body: 401, unsigned.
        foreach ([[null, null], ['wrong-key-xxxxxxxxxxxxxxxx', null]] as [$key]) {
            [$response] = $this->ask($meeting, [], 'callback', $key);
            $response->assertStatus(401);
            $this->assertNull($response->headers->get('X-Mida-Meet-Signature'));
        }
        $body = json_encode(['operation' => 'join', 'uuid' => $meeting->uuid, 'generation' => $meeting->generation, 'bot_id' => null, 'nonce' => 'nonce-'.Str::random(24)]);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer callback',
            'HTTP_X_MIDA_MEET_SIGNATURE' => hash_hmac('sha256', $body, self::KEY)];
        $this->call('POST', "/api/mida-meet/{$meeting->uuid}/authority", [], [], [], $server, str_replace('"join"', '"capture"', $body))->assertStatus(401);

        // Valid HMAC but another meeting's (or no) callback token.
        $this->ask($meeting, [], 'not-this-meetings-token')[0]->assertStatus(401);
        $this->ask($meeting, [], null)[0]->assertStatus(401);

        // A body for another meeting under this meeting's URL.
        [$other] = $this->ask($meeting, ['uuid' => (string) Str::uuid()]);
        $other->assertStatus(422)->assertJson(['verified' => false]);

        // Unknown operation.
        $this->ask($meeting, ['operation' => 'grant'])[0]->assertStatus(422);

        // Without a worker token the endpoint is closed.
        config(['services.mida_meet.worker_token' => '']);
        $this->ask($meeting, [], 'callback', '')[0]->assertStatus(503);
    }
}

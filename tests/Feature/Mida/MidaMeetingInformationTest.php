<?php

namespace Tests\Feature\Mida;

use App\Models\MidaMeeting;
use App\Models\User;
use App\Notifications\MidaMeetingInformationNotification;
use App\Services\MidaMeet\MeetingInformation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class MidaMeetingInformationTest extends TestCase
{
    use RefreshDatabase;

    private User $organizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        Mail::fake();
        Role::findOrCreate('CEO', 'web');
        $this->organizer = User::factory()->create(['email' => 'organizer@example.test', 'email_verified_at' => now()]);
        $this->organizer->assignRole('CEO');
        config(['services.mida_meet.worker_url' => 'http://worker.test', 'services.mida_meet.worker_token' => 'test-token']);
    }

    private function meeting(): MidaMeeting
    {
        return MidaMeeting::create([
            'uuid' => (string) Str::uuid(), 'generation' => (string) Str::uuid(),
            'title' => 'Ensaio de informação', 'platform' => 'zoom',
            'join_url' => 'https://zoom.us/j/123', 'variant' => 'web_4_core',
            'requested_by' => $this->organizer->id, 'status' => MidaMeeting::STATUS_JOINING,
            'muted' => false, 'suggestions_enabled' => true,
            'callback_token_hash' => hash('sha256', 'callback'),
        ]);
    }

    private function createPayload(array $extra = []): array
    {
        return array_merge([
            'title' => 'Ensaio de informação', 'platform' => 'zoom',
            'join_url' => 'https://zoom.us/j/123', 'variant' => 'web_4_core',
            'suggestions_enabled' => true, 'information_confirmed' => true,
            'information_version' => MeetingInformation::VERSION,
            'authority_confirmed' => true, 'authority_version' => \App\Services\MidaMeet\MeetingAuthority::VERSION,
            'invitee_emails' => [],
        ], $extra);
    }

    public function test_checkbox_is_required_and_stale_version_is_rejected(): void
    {
        $absent = $this->createPayload();
        unset($absent['information_confirmed']);
        $this->actingAs($this->organizer)->post(route('mida-meetings.store'), $absent)->assertSessionHasErrors('information_confirmed');
        $this->actingAs($this->organizer)->post(route('mida-meetings.store'), $this->createPayload(['information_confirmed' => false]))
            ->assertSessionHasErrors('information_confirmed');
        $this->actingAs($this->organizer)->post(route('mida-meetings.store'), $this->createPayload(['information_version' => 'old']))
            ->assertSessionHasErrors('information_version');
        $this->assertDatabaseCount('mida_meetings', 0);
    }

    public function test_internal_notice_is_database_only_and_audit_is_idempotent(): void
    {
        $meeting = $this->meeting();
        $result = MeetingInformation::prepare($meeting, $this->organizer, [$this->organizer->email], true);
        $again = MeetingInformation::prepare($meeting, $this->organizer, [$this->organizer->email], true);

        $this->assertTrue($result['ready']);
        $this->assertTrue($again['ready']);
        $this->assertSame(1, DB::table('notifications')->where('type', MidaMeetingInformationNotification::class)->count());
        $this->assertSame(1, $meeting->events()->where('text', 'like', '%meeting_information%')->count());
        $audit = json_decode((string) $meeting->events()->latest('id')->value('text'), true);
        $this->assertSame($meeting->generation, $audit['generation']);
        $this->assertSame($this->organizer->id, $audit['organizer_id']);
        $this->assertSame(MeetingInformation::VERSION, $audit['version']);
        $this->assertSame(MeetingInformation::TEXT, $audit['text']);
        $this->assertNotEmpty($audit['confirmed_at']);
        $this->assertSame($meeting->uuid, $audit['meeting_uuid']);
        $this->assertNotEmpty($audit['recipients'][0]['sent_at']);
        $this->assertSame(['database'], (new MidaMeetingInformationNotification([]))->via($this->organizer));
        Mail::assertNothingSent();
    }

    public function test_external_address_is_covered_by_the_organizer_declaration(): void
    {
        Queue::fake();
        $response = $this->actingAs($this->organizer)->post(route('mida-meetings.store'), $this->createPayload(['invitee_emails' => ['external@example.net']]));
        $response->assertRedirect();
        $meeting = MidaMeeting::latest('id')->first();
        $this->assertNotNull($meeting);
        $this->assertNotSame(MidaMeeting::STATUS_FAILED, $meeting->status);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertTrue(MeetingInformation::ready($meeting));
        $summary = MeetingInformation::summary($meeting);
        $this->assertSame(['external@example.net'], $summary['external']);
        $this->assertStringContainsString('O áudio será processado', $summary['external_notice']);
    }

    public function test_external_address_without_organizer_declaration_keeps_the_meeting_held(): void
    {
        Queue::fake();
        $this->actingAs($this->organizer)->post(route('mida-meetings.store'), $this->createPayload(['invitee_emails' => ['external@example.net']]));
        $meeting = MidaMeeting::latest('id')->first();
        $meeting->forceFill(['organizer_authority_by' => null, 'organizer_authority_at' => null])->save();
        $this->assertFalse(MeetingInformation::ready($meeting->fresh()));
    }

    public function test_another_user_or_unconfirmed_declaration_cannot_create_audit(): void
    {
        $meeting = $this->meeting();
        foreach ([[$this->organizer, false], [User::factory()->create(), true]] as [$actor, $confirmed]) {
            try {
                MeetingInformation::prepare($meeting, $actor, [], $confirmed);
                $this->fail('Invalid organizer declaration was accepted');
            } catch (\InvalidArgumentException) {
                $this->assertSame(0, $meeting->events()->count());
            }
        }
    }

    public function test_internal_invitees_get_private_notice_but_no_meeting_access(): void
    {
        Role::findOrCreate('Consultant', 'web');
        $invitee = User::factory()->create();
        $invitee->assignRole('Consultant');
        $meeting = $this->meeting();
        $summary = MeetingInformation::prepare($meeting, $this->organizer, [strtoupper($invitee->email), $invitee->email], true);
        $this->assertTrue($summary['ready']);
        $this->assertSame(2, $summary['sent_count']);
        $notice = $invitee->notifications()->firstOrFail();
        $this->assertSame(route('privacy-policy'), $notice->data['url']);
        $this->assertArrayNotHasKey('join_url', $notice->data);
        $this->actingAs($invitee)->get(route('notifications.index'))->assertOk();
        $this->actingAs($invitee)->get(route('mida-meetings.show', $meeting->uuid))->assertForbidden();
        $this->actingAs($invitee)->post(route('mida-meetings.store'), $this->createPayload())->assertForbidden();
    }

    public function test_deleted_or_failed_notification_blocks_worker_without_external_calls(): void
    {
        $meeting = $this->meeting();
        MeetingInformation::prepare($meeting, $this->organizer, [], true);
        $this->organizer->notifications()->delete();
        $this->assertFalse(MeetingInformation::ready($meeting));
        try {
            (new \App\Services\MidaMeet\WorkerClient)->action($meeting, 'start_capture', null, 'attempt');
            $this->fail('Missing notification allowed capture request');
        } catch (\App\Services\MidaMeet\WorkerUnavailable $error) {
            $this->assertSame(423, $error->httpStatus);
        }
        Http::assertNothingSent();
        Notification::fake();
        $held = $this->meeting();
        $this->assertFalse(MeetingInformation::prepare($held, $this->organizer, [], true)['ready']);
        $this->assertSame(0, $this->organizer->notifications()->count());
    }

    public function test_worker_callback_cannot_forge_organizer_declaration_and_new_generation_does_not_inherit_it(): void
    {
        $meeting = $this->meeting();
        MeetingInformation::prepare($meeting, $this->organizer, [], true);
        $event = $meeting->events()->firstOrFail();
        $event->forceFill(['seq' => 10])->save();
        $this->assertFalse(MeetingInformation::ready($meeting));
        $event->forceFill(['seq' => null])->save();
        $this->assertTrue(MeetingInformation::ready($meeting));
        $meeting->forceFill(['generation' => (string) Str::uuid()])->save();
        $this->assertFalse(MeetingInformation::ready($meeting));
    }

    public function test_authenticated_worker_cannot_write_organizer_audit_even_without_sequence(): void
    {
        $meeting = $this->meeting();
        $token = $meeting->issueCallbackToken();
        $meeting->save();
        MeetingInformation::prepare($meeting, $this->organizer, [], true);
        $event = $meeting->events()->firstOrFail();
        $text = $event->text;
        $event->delete();
        foreach ([$text, str_replace('meeting_information', 'MEETING_INFORMATION', $text)] as $forgery) {
            $payload = ['generation' => $meeting->generation, 'events' => [['kind' => 'state', 'text' => $forgery]]];
            $this->postJson('/api/mida-meet/'.$meeting->uuid.'/events', $payload, ['Authorization' => 'Bearer '.$token])
                ->assertOk()->assertJsonPath('stored', 0);
        }
        $this->assertFalse(MeetingInformation::ready($meeting));
    }

    public function test_information_must_precede_bot_entry_and_cannot_be_rewritten(): void
    {
        $meeting = $this->meeting();
        $meeting->forceFill(['bot_id' => 'already-entered'])->save();
        try {
            MeetingInformation::prepare($meeting, $this->organizer, [], true);
            $this->fail('A declaration was backdated after bot entry');
        } catch (\InvalidArgumentException) {
            $this->assertSame(0, $meeting->events()->count());
        }
        $meeting->forceFill(['bot_id' => null])->save();
        MeetingInformation::prepare($meeting, $this->organizer, [], true);
        try {
            MeetingInformation::prepare($meeting, $this->organizer, ['another@example.test'], true);
            $this->fail('An existing declaration was silently changed');
        } catch (\InvalidArgumentException) {
            $this->assertTrue(MeetingInformation::ready($meeting));
            $this->assertSame(1, $meeting->events()->count());
        }
        $meeting->forceFill(['started_at' => now()->subMinute()])->save();
        $this->assertFalse(MeetingInformation::ready($meeting));
    }
}

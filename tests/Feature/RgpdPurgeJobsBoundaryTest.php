<?php

namespace Tests\Feature;

use App\Models\InternalCreditSimulation;
use App\Models\ProposalDraft;
use App\Models\User;
use App\Models\WhatsAppUnmatchedMessage;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * LF-100934 (audit round 6) — the edges of the RGPD purge jobs: what sits
 * exactly on a retention boundary, and the floors that keep a bad window from
 * deleting everything. Each test was seen failing with its mutant applied.
 */
class RgpdPurgeJobsBoundaryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-06-15 12:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function held(string $wamid, Carbon $at): WhatsAppUnmatchedMessage
    {
        return WhatsAppUnmatchedMessage::create([
            'wa_message_id' => $wamid,
            'phone' => '+351960000000',
            'message_type' => 'text',
            'body' => 'Quem fala?',
            'reason' => 'unmatched_phone',
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    /** W1: a message exactly 90 days old is still inside the window; one second older is not. */
    public function test_whatsapp_message_on_the_boundary_is_kept(): void
    {
        config(['services.whatsapp.unmatched_retention_days' => 90]);
        $this->held('wamid.EDGE', now()->subDays(90));
        $this->held('wamid.PAST', now()->subDays(90)->subSecond());

        $this->artisan('whatsapp:purge-unmatched')->assertSuccessful();

        $this->assertSame(['wamid.EDGE'], WhatsAppUnmatchedMessage::pluck('wa_message_id')->all());
    }

    /** W2: --days=0 is floored at one day, never "delete everything held". */
    public function test_whatsapp_zero_days_on_the_run_is_floored_at_one_day(): void
    {
        $this->held('wamid.HOURS', now()->subHours(12));
        $this->held('wamid.DAYS', now()->subDays(2));

        $this->artisan('whatsapp:purge-unmatched', ['--days' => 0])->assertSuccessful();

        $this->assertSame(['wamid.HOURS'], WhatsAppUnmatchedMessage::pluck('wa_message_id')->all());
    }

    /** W4: the scope itself floors a 0-day window at one day. */
    public function test_whatsapp_scope_floors_a_zero_day_window(): void
    {
        $this->held('wamid.HOURS', now()->subHours(12));
        $this->held('wamid.DAYS', now()->subDays(2));

        $this->assertSame(['wamid.DAYS'], WhatsAppUnmatchedMessage::beyondRetention(0)->pluck('wa_message_id')->all());
    }

    /** D1: a draft expiring in an hour is not expired yet; the purge keeps it. */
    public function test_a_draft_about_to_expire_is_kept(): void
    {
        $owner = User::factory()->create();
        $soon = ProposalDraft::saveFor($owner->id, ['steps' => []]);
        $soon->forceFill(['expires_at' => now()->addHour()])->save();
        $gone = ProposalDraft::saveFor($owner->id, ['steps' => []]);
        $gone->forceFill(['expires_at' => now()])->save();

        $this->artisan('proposals:purge-expired-drafts')->assertSuccessful();

        $this->assertNotNull($soon->fresh());
        $this->assertNull($gone->fresh());
    }

    /** U1: a wizard upload 23.5 h old is inside the 24 h window and stays. */
    public function test_a_wizard_upload_just_inside_the_window_is_kept(): void
    {
        Storage::fake('local');
        config(['session.lifetime' => 120]);
        $disk = Storage::disk('local');
        foreach (['recent.jpg' => 23.5, 'old.jpg' => 24.5] as $name => $hours) {
            $disk->put("temp/identity-documents/{$name}", 'CC');
            touch($disk->path("temp/identity-documents/{$name}"), now()->subMinutes((int) ($hours * 60))->getTimestamp());
        }

        $this->artisan('proposals:purge-abandoned-uploads')->assertSuccessful();

        $this->assertTrue($disk->exists('temp/identity-documents/recent.jpg'));
        $this->assertFalse($disk->exists('temp/identity-documents/old.jpg'));
    }

    /** S2: a negative retention passed to the scope selects nothing (never "every row older than next month"). */
    public function test_internal_simulation_scope_refuses_a_negative_window(): void
    {
        $user = User::factory()->create();
        $sim = InternalCreditSimulation::create([
            'user_id' => $user->id, 'financing_type' => 'aquisicao', 'loan_amount' => 100000, 'term_years' => 30,
        ]);
        $sim->forceFill(['created_at' => now()->subYears(3)])->save();

        $this->assertSame(0, InternalCreditSimulation::query()->retentionDue(-1)->count());
        $this->assertSame(0, InternalCreditSimulation::query()->retentionDue(0)->count());
        $this->assertSame(1, InternalCreditSimulation::query()->retentionDue(24)->count());
    }
}

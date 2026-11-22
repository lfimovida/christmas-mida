<?php

namespace Tests\Feature;

use App\Models\WhatsAppUnmatchedMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Retention of the inbound messages we could not attach to a process
 * (LF-152 Phase 2).
 *
 * The holding table is written by a public endpoint and read by nobody inside
 * the product yet, so without a window it is an unbounded, invisible store of
 * strangers' phone numbers and free text. `whatsapp:purge-unmatched` is what
 * bounds it; these tests are what keep the window real.
 */
class WhatsAppUnmatchedRetentionTest extends TestCase
{
    use RefreshDatabase;

    private function held(string $wamid, int $daysAgo): WhatsAppUnmatchedMessage
    {
        return WhatsAppUnmatchedMessage::create([
            'wa_message_id' => $wamid,
            'phone'         => '+351960000000',
            'message_type'  => 'text',
            'body'          => 'Quem fala?',
            'reason'        => 'unmatched_phone',
            'created_at'    => now()->subDays($daysAgo),
            'updated_at'    => now()->subDays($daysAgo),
        ]);
    }

    public function test_only_messages_past_the_window_are_deleted(): void
    {
        config(['services.whatsapp.unmatched_retention_days' => 90]);

        $this->held('wamid.OLD', 120);
        $this->held('wamid.EDGE', 91);
        $this->held('wamid.RECENT', 30);
        $this->held('wamid.TODAY', 0);

        $this->artisan('whatsapp:purge-unmatched')->assertSuccessful();

        $this->assertSame(
            ['wamid.RECENT', 'wamid.TODAY'],
            WhatsAppUnmatchedMessage::orderBy('id')->pluck('wa_message_id')->all()
        );
    }

    public function test_the_window_is_configurable_and_overridable_per_run(): void
    {
        config(['services.whatsapp.unmatched_retention_days' => 90]);
        $this->held('wamid.A', 45);
        $this->held('wamid.B', 10);

        // The config default keeps both…
        $this->artisan('whatsapp:purge-unmatched')->assertSuccessful();
        $this->assertSame(2, WhatsAppUnmatchedMessage::count());

        // …a tighter window on the run takes the older one.
        $this->artisan('whatsapp:purge-unmatched', ['--days' => 30])->assertSuccessful();
        $this->assertSame(['wamid.B'], WhatsAppUnmatchedMessage::pluck('wa_message_id')->all());
    }

    public function test_dry_run_reports_without_deleting(): void
    {
        config(['services.whatsapp.unmatched_retention_days' => 30]);
        $this->held('wamid.OLD', 100);

        $this->artisan('whatsapp:purge-unmatched', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame(1, WhatsAppUnmatchedMessage::count());
    }

    /**
     * A window of zero (or a negative one) would delete the rows Meta is still
     * redelivering, freeing their wamids and breaking the idempotency guard, so
     * the command floors it at a day rather than obeying literally.
     */
    public function test_a_zero_window_is_floored_at_one_day(): void
    {
        $this->held('wamid.TODAY', 0);
        $this->held('wamid.YESTERDAY', 2);

        $this->artisan('whatsapp:purge-unmatched', ['--days' => 0])->assertSuccessful();

        $this->assertSame(['wamid.TODAY'], WhatsAppUnmatchedMessage::pluck('wa_message_id')->all());
    }

    public function test_an_empty_table_is_not_an_error(): void
    {
        $this->artisan('whatsapp:purge-unmatched')->assertSuccessful();
    }

    /** LF-100861 mutant W4 (command ignores the config): the configured window is the one a plain run uses. */
    public function test_lf100861_a_plain_run_uses_the_configured_window(): void
    {
        config(['services.whatsapp.unmatched_retention_days' => 30]);
        $this->held('wamid.OLD45', 45);
        $this->held('wamid.NEW10', 10);

        $this->artisan('whatsapp:purge-unmatched')->assertSuccessful();

        $this->assertSame(['wamid.NEW10'], WhatsAppUnmatchedMessage::pluck('wa_message_id')->all());
    }
}

<?php

namespace Tests\Unit;

use App\Services\WhatsAppService;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

/**
 * Meta's 24h customer-service-window rule (LF-152 Phase 2): free-text outbound
 * messages are only allowed within 24 hours of the client's LAST inbound
 * message; outside the window only pre-approved templates may be sent.
 */
class WhatsAppWindowTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_no_inbound_message_means_the_window_is_closed(): void
    {
        $this->assertFalse(WhatsAppService::windowOpen(null));
    }

    public function test_recent_inbound_opens_the_window(): void
    {
        Carbon::setTestNow('2026-08-28 12:00:00');

        $this->assertTrue(WhatsAppService::windowOpen(Carbon::parse('2026-08-28 11:00:00')));
        $this->assertTrue(WhatsAppService::windowOpen(Carbon::parse('2026-08-27 12:00:01')));
    }

    public function test_inbound_older_than_24h_closes_the_window(): void
    {
        Carbon::setTestNow('2026-08-28 12:00:00');

        $this->assertFalse(WhatsAppService::windowOpen(Carbon::parse('2026-08-27 12:00:00')));
        $this->assertFalse(WhatsAppService::windowOpen(Carbon::parse('2026-08-26 09:00:00')));
    }
}

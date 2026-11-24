<?php

namespace Tests\Unit\MidaMeet;

use App\Services\MidaMeet\MeetingState;
use Tests\TestCase;

/**
 * LF-100703 (#924 N1) — the worker checked the year in UTC, the platform converts to Lisbon
 * (LMT -00:36:45 before 1912): 1000-01-01T00:00Z became 0999-12-31 23:23, outside DATETIME.
 */
class MeetingStateDateTest extends TestCase
{
    public function test_year_1000_utc_is_rejected_after_the_lisbon_conversion(): void
    {
        config(['app.timezone' => 'Europe/Lisbon']);

        self::assertNull(MeetingState::date('1000-01-01T00:00:00Z'));
        self::assertNull(MeetingState::date('9999-12-31T12:00:00Z'));
        self::assertNotNull(MeetingState::date('1001-01-01T12:00:00Z'));
        self::assertSame('2026-11-05 14:30:00', MeetingState::date('2026-11-05T14:30:00Z')->format('Y-m-d H:i:s'));
    }
}

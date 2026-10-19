<?php

namespace Tests\Unit;

use App\Models\MidaMeeting;
use PHPUnit\Framework\TestCase;

class MidaMeetingIntegrityTest extends TestCase
{
    public function test_usage_merge_is_monotonic_and_does_not_duplicate_session(): void
    {
        $first = MidaMeeting::mergeUsage(null, ['session' => 'g1', 'recall_seconds' => 10]);
        $stale = MidaMeeting::mergeUsage($first, ['session' => 'g1', 'recall_seconds' => 4]);
        self::assertSame(10, $stale['recall_seconds']);
        self::assertCount(1, $stale['sessions']);
        $new = MidaMeeting::mergeUsage($stale, ['session' => 'g2', 'recall_seconds' => 2]);
        self::assertSame(12, $new['recall_seconds']);
        self::assertCount(2, $new['sessions']);
    }

    public function test_usage_keeps_all_sessions_when_callbacks_arrive_out_of_order(): void
    {
        $usage = MidaMeeting::mergeUsage(null, ['session' => 'A', 'recall_seconds' => 10]);
        $usage = MidaMeeting::mergeUsage($usage, ['session' => 'B', 'recall_seconds' => 20]);
        $usage = MidaMeeting::mergeUsage($usage, ['session' => 'A', 'recall_seconds' => 15]);
        self::assertSame(35, $usage['recall_seconds']);
        self::assertCount(2, $usage['sessions']);
    }
}

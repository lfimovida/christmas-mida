<?php

namespace Tests\Unit;

use App\Models\MidaMeeting;
use App\Services\MidaMeet\MeetingState;
use PHPUnit\Framework\TestCase;

final class MidaMeetingUsageTest extends TestCase
{
    public function test_financial_intervals_survive_sanitization_and_cumulative_merge(): void
    {
        $payload = ['session' => 'a', 'revision' => 1, 'operations' => ['tts' => [
            'service' => 'tts', 'chars' => 10, 'from' => '2026-10-13T10:00:00Z', 'until' => '2026-10-13T10:01:00Z', 'currency' => 'EUR',
        ]]];
        $stored = MidaMeeting::mergeUsage(null, MeetingState::usage($payload));
        $payload['revision'] = 2;
        $payload['operations']['tts']['chars'] = 20;
        $payload['operations']['tts']['until'] = '2026-10-13T10:02:00Z';
        $stored = MidaMeeting::mergeUsage($stored, MeetingState::usage($payload));
        self::assertSame('2026-10-13T10:02:00.000000Z', $stored['sessions'][0]['operations']['tts']['until']);
        self::assertSame('EUR', $stored['sessions'][0]['operations']['tts']['currency']);
        $payload['revision'] = 3;
        $payload['operations']['tts']['chars'] = 5;
        $stored = MidaMeeting::mergeUsage($stored, MeetingState::usage($payload));
        self::assertSame(20, $stored['sessions'][0]['operations']['tts']['chars']);
        self::assertTrue($stored['sessions'][0]['operations']['tts']['incomplete']);
    }
    public function test_duplicate_endpoints_and_older_snapshots_never_double_count(): void
    {
        $snapshot = MeetingState::usage(['session' => 'generation-a', 'llm_tokens' => 100, 'tts_chars' => 20, 'stt_seconds' => 0, 'recall_seconds' => 0, 'revision' => 5, 'schema_version' => 1, 'incomplete' => false]);
        $stored = null;
        foreach ([$snapshot, $snapshot, $snapshot, [...$snapshot, 'llm_tokens' => 5, 'revision' => 3]] as $incoming) {
            $stored = MidaMeeting::mergeUsage($stored, $incoming);
        }
        self::assertSame(100, $stored['llm_tokens']);
        self::assertCount(1, $stored['sessions']);
        self::assertFalse($stored['incomplete']);
    }

    public function test_new_generation_is_separate_but_decreasing_current_generation_is_incomplete(): void
    {
        $a = ['session' => 'a', 'llm_tokens' => 100, 'revision' => 1, 'schema_version' => 1, 'incomplete' => false];
        $stored = MidaMeeting::mergeUsage(null, $a);
        $stored = MidaMeeting::mergeUsage($stored, [...$a, 'llm_tokens' => 10, 'revision' => 2]);
        self::assertSame(100, $stored['llm_tokens']);
        self::assertTrue($stored['incomplete']);
        self::assertContains('counter_decreased', $stored['unknown']);
        $stored = MidaMeeting::mergeUsage($stored, [...$a, 'session' => 'b', 'llm_tokens' => 20]);
        self::assertSame(120, $stored['llm_tokens']);
        self::assertCount(2, $stored['sessions']);
    }

    public function test_operation_dimensions_and_unknown_input_are_preserved_without_zero_fabrication(): void
    {
        $incoming = MeetingState::usage(['session' => 'a', 'llm_tokens' => 30, 'schema_version' => 1, 'incomplete' => true,
            'unknown' => ['input_tokens', 'private-text', ['invalid'], null, 42], 'operations' => ['wake' => ['total_tokens' => 30, 'deployment' => 'synthetic', 'provider' => 'azure_openai', 'payload' => 'private', 'incomplete' => true]]]);
        $stored = MidaMeeting::mergeUsage(null, $incoming);
        $stored = MidaMeeting::mergeUsage($stored, $incoming);
        self::assertSame(30, $stored['sessions'][0]['operations']['wake']['total_tokens']);
        self::assertArrayNotHasKey('input_tokens', $stored['sessions'][0]['operations']['wake']);
        self::assertArrayNotHasKey('payload', $stored['sessions'][0]['operations']['wake']);
        self::assertContains('input_tokens', $stored['unknown']);
        self::assertNotContains('private-text', $stored['unknown']);
        self::assertArrayNotHasKey('stt_seconds', $stored);
    }

    public function test_incomplete_evidence_cannot_be_cleared_by_an_older_or_complete_snapshot(): void
    {
        $stored = MidaMeeting::mergeUsage(null, ['session' => 'a', 'llm_tokens' => 30, 'schema_version' => 1, 'incomplete' => true]);
        $stored = MidaMeeting::mergeUsage($stored, ['session' => 'a', 'llm_tokens' => 40, 'schema_version' => 1, 'incomplete' => false]);
        self::assertTrue($stored['incomplete']);
        self::assertSame(40, $stored['llm_tokens']);
    }

    public function test_null_and_missing_versioned_measurements_remain_explicitly_unknown(): void
    {
        $incoming = MeetingState::usage(['session' => 'a', 'schema_version' => 1, 'llm_tokens' => null, 'incomplete' => false]);
        self::assertTrue($incoming['incomplete']);
        foreach (['recall_seconds', 'stt_seconds', 'tts_chars', 'llm_tokens'] as $key) {
            self::assertContains($key, $incoming['unknown']);
            self::assertArrayNotHasKey($key, $incoming);
        }
    }
}

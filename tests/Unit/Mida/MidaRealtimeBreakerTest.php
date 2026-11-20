<?php

namespace Tests\Unit\Mida;

use App\Services\Mida\MidaRealtimeBreaker;
use App\Services\Mida\MidaRealtimeSession;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * LF-1919 — the realtime mint breaker (closed → open → half-open), the clamping
 * of browser-reported usage. Cache only (array store), no database.
 */
class MidaRealtimeBreakerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config()->set('services.mida.realtime.breaker_failures', 3);
        config()->set('services.mida.realtime.breaker_cooldown', 300);
        config()->set('services.mida.realtime.usage_max_tokens', 100000);
        $this->freezeTime();
    }

    public function test_closed_until_the_threshold_of_consecutive_failures(): void
    {
        $b = new MidaRealtimeBreaker;
        $this->assertSame('closed', $b->state());
        $b->recordFailure();
        $b->recordFailure();
        $this->assertSame('closed', $b->state());
        $this->assertTrue($b->allowsAttempt());
        $b->recordFailure();
        $this->assertSame('open', $b->state());
        $this->assertFalse($b->allowsAttempt());
    }

    public function test_a_success_resets_the_consecutive_count(): void
    {
        $b = new MidaRealtimeBreaker;
        $b->recordFailure();
        $b->recordFailure();
        $b->recordSuccess();
        $b->recordFailure();
        $b->recordFailure();
        $this->assertSame('closed', $b->state(), 'not consecutive: still closed');
        $this->assertSame(2, $b->failures());
    }

    public function test_after_the_cooldown_one_probe_only_then_success_closes(): void
    {
        $b = new MidaRealtimeBreaker;
        foreach (range(1, 3) as $_) {
            $b->recordFailure();
        }
        $this->travel(299)->seconds();
        $this->assertFalse($b->allowsAttempt());
        $this->travel(1)->seconds();
        $this->assertSame('half_open', $b->state());
        $this->assertTrue($b->allowsAttempt(), 'the first caller is the probe');
        $this->assertFalse($b->allowsAttempt(), 'everyone else waits for it');
        $b->recordSuccess();
        $this->assertSame('closed', $b->state());
        $this->assertTrue($b->allowsAttempt());
        $this->assertSame(0, $b->failures());
    }

    public function test_a_failed_probe_opens_it_again_for_a_full_cooldown(): void
    {
        $b = new MidaRealtimeBreaker;
        foreach (range(1, 3) as $_) {
            $b->recordFailure();
        }
        $this->travel(300)->seconds();
        $this->assertTrue($b->allowsAttempt());
        $b->recordFailure();
        $this->assertSame('open', $b->state());
        $this->travel(299)->seconds();
        $this->assertFalse($b->allowsAttempt());
        $this->travel(1)->seconds();
        $this->assertTrue($b->allowsAttempt());
    }

    public function test_a_failure_while_open_never_stretches_the_cooldown(): void
    {
        $b = new MidaRealtimeBreaker;
        foreach (range(1, 3) as $_) {
            $b->recordFailure();
        }
        $this->travel(200)->seconds();
        $b->recordFailure();
        $this->travel(100)->seconds();
        $this->assertSame('half_open', $b->state());
    }

    public function test_threshold_and_cooldown_follow_config_with_sane_fallbacks(): void
    {
        config()->set('services.mida.realtime.breaker_failures', 1);
        config()->set('services.mida.realtime.breaker_cooldown', 10);
        $b = new MidaRealtimeBreaker;
        $b->recordFailure();
        $this->assertSame('open', $b->state());
        $this->travel(10)->seconds();
        $this->assertSame('half_open', $b->state());

        config()->set('services.mida.realtime.breaker_failures', '0');
        config()->set('services.mida.realtime.breaker_cooldown', 'x');
        $this->assertSame(3, MidaRealtimeBreaker::threshold());
        $this->assertSame(300, MidaRealtimeBreaker::cooldown());
    }

    public function test_a_client_report_counts_once_per_user_per_cooldown_and_never_resets(): void
    {
        $b = new MidaRealtimeBreaker;
        $this->assertTrue($b->reportClientFailure(7));
        $this->assertFalse($b->reportClientFailure(7), 'the same person again: not counted');
        $this->assertFalse($b->reportClientFailure(7));
        $this->assertSame(1, $b->failures());
        $this->assertSame('closed', $b->state(), 'one person alone cannot open it');

        $this->assertTrue($b->reportClientFailure(8));
        $this->assertTrue($b->reportClientFailure(9));
        $this->assertSame('open', $b->state(), 'three people whose WebRTC failed: open');

        $this->assertFalse($b->reportClientFailure(10), 'open: a report is not counted');
    }

    public function test_a_client_report_never_reopens_a_half_open_breaker(): void
    {
        // a1 LOW-4 (#1575): one person's report each window must not keep realtime off for everyone.
        $b = new MidaRealtimeBreaker;
        $b->recordFailure();
        $b->recordFailure();
        $b->recordFailure();
        $this->travel(300)->seconds();
        $this->assertSame('half_open', $b->state());

        $this->assertFalse($b->reportClientFailure(7), 'half-open: the report is ignored');
        $this->assertSame('half_open', $b->state(), 'still half-open, the probe decides');
        $this->assertTrue($b->allowsAttempt(), 'the server probe still gets its try');

        $b->recordSuccess();
        $this->assertSame('closed', $b->state());
        $this->assertTrue($b->reportClientFailure(7), 'closed again: the same person counts (window was not used up)');
        $this->assertSame(1, $b->failures());
    }

    // ------------------------------------------------------------ clamping --

    public function test_usage_is_clamped_to_six_non_negative_integers(): void
    {
        $usage = [
            'total_tokens' => 999999999,
            'input_tokens' => -5,
            'input_token_details' => [
                'text_tokens' => '120',
                'audio_tokens' => 340.9,
                'cached_tokens_details' => ['text_tokens' => 500, 'audio_tokens' => -3],
            ],
            'output_token_details' => ['text_tokens' => true, 'audio_tokens' => 10_000_000],
            'extra' => ['nested' => 'x'],
        ];

        $this->assertSame([
            'input_text' => 120,
            'input_audio' => 340,
            'cached_text' => 120,      // never above its input
            'cached_audio' => 0,       // negative → 0
            'output_text' => 0,        // a bool is not a number
            'output_audio' => 100000,  // clamped to usage_max_tokens
        ], MidaRealtimeSession::clampUsage($usage));
    }

    public function test_garbage_usage_is_all_zero(): void
    {
        $zero = ['input_text' => 0, 'input_audio' => 0, 'cached_text' => 0, 'cached_audio' => 0, 'output_text' => 0, 'output_audio' => 0];
        foreach ([null, 'x', 42, [], ['input_token_details' => 'nope'], ['output_token_details' => ['audio_tokens' => 'NaN']]] as $garbage) {
            $this->assertSame($zero, MidaRealtimeSession::clampUsage($garbage));
        }
    }

    public function test_the_ceiling_follows_config(): void
    {
        config()->set('services.mida.realtime.usage_max_tokens', 50);
        $this->assertSame(50, MidaRealtimeSession::clampUsage(['output_token_details' => ['audio_tokens' => 80]])['output_audio']);
        config()->set('services.mida.realtime.usage_max_tokens', '-1');
        $this->assertSame(80, MidaRealtimeSession::clampUsage(['output_token_details' => ['audio_tokens' => 80]])['output_audio'], 'invalid → default 100000');
    }
}

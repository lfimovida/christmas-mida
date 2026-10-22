<?php

namespace Tests\Unit;

use App\Services\Mida\AzureOpenAIProvider;
use Closure;
use GuzzleHttp\Psr7\Stream;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Tests\TestCase;

/** Transport-only regression tests: synthetic HTTP/streams, no database. */
class MidaTurnTransportBudgetTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.mida.azure.endpoint' => 'https://synthetic.azure.test',
            'services.mida.azure.api_key' => 'synthetic-key',
            'services.mida.azure.deployment' => 'synthetic',
            'services.mida.azure.api_version' => '2024-10-21',
            'services.mida.max_tokens' => 512,
            'services.mida.temperature' => 0.4,
        ]);
        Http::preventStrayRequests();
    }

    public static function modes(): array
    {
        return [['normal'], ['streaming']];
    }

    #[DataProvider('modes')]
    public function test_remaining_turn_budget_caps_transport_without_mutating_the_original_provider(string $mode): void
    {
        $optionsSeen = [];
        Http::fake(function ($request, $options) use (&$optionsSeen, $mode) {
            $optionsSeen[] = $options;

            return Http::response($mode === 'streaming' ? $this->sse('ok') : $this->completion());
        });
        $original = new AzureOpenAIProvider;
        $bounded = $original->withTurnBudget(microtime(true) + 2, static fn () => null);
        $this->invoke($bounded, $mode);
        $this->invoke($original, $mode);

        foreach (['timeout', 'connect_timeout', 'read_timeout'] as $option) {
            $this->assertGreaterThan(0, $optionsSeen[0][$option]);
            $this->assertLessThanOrEqual(2, $optionsSeen[0][$option]);
        }
        $this->assertSame($mode === 'streaming' ? 120 : 60, $optionsSeen[1]['timeout']);
        $this->assertArrayNotHasKey('read_timeout', $optionsSeen[1]);
        Http::assertSentCount(2);
    }

    public function test_expired_turn_does_not_send_private_prompt(): void
    {
        Http::fake();
        try {
            (new AzureOpenAIProvider)->withTurnBudget(microtime(true) - 1, static fn () => null)
                ->chat([['role' => 'user', 'content' => 'SYNTHETIC_PRIVATE']]);
            $this->fail('An expired turn must not contact Azure.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('demorou demasiado', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_retry_after_that_does_not_fit_turn_budget_neither_sleeps_nor_retries(): void
    {
        $waits = [];
        Http::fake(fn () => Http::response([], 429, ['Retry-After' => '120']));
        $provider = new AzureOpenAIProvider(sleeper: function ($seconds) use (&$waits): void {
            $waits[] = $seconds;
        });
        try {
            $provider->withTurnBudget(microtime(true) + 1, static fn () => null)->chat([]);
            $this->fail('A retry cannot extend the turn deadline.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('demorou demasiado', $e->getMessage());
        }
        $this->assertSame([], $waits);
        Http::assertSentCount(1);
    }

    public function test_revocation_during_retry_wait_stops_before_next_http_attempt(): void
    {
        $revoked = false;
        $waits = [];
        Http::fake(fn () => Http::response([], 429, ['Retry-After' => '1']));
        $provider = new AzureOpenAIProvider(sleeper: function ($seconds) use (&$revoked, &$waits): void {
            $waits[] = $seconds;
            $revoked = true;
        });
        try {
            $provider->withTurnBudget(microtime(true) + 10, function () use (&$revoked): void {
                if ($revoked) {
                    throw new RuntimeException('Synthetic source revoked.');
                }
            })->chat([]);
            $this->fail('Revocation must interrupt the retry wait.');
        } catch (RuntimeException $e) {
            $this->assertSame('Synthetic source revoked.', $e->getMessage());
        }
        $this->assertCount(1, $waits);
        $this->assertLessThanOrEqual(0.1, $waits[0]);
        Http::assertSentCount(1);
    }

    public function test_unbounded_fine_consumer_keeps_its_timeout_and_retry_policy(): void
    {
        $optionsSeen = [];
        $waits = [];
        Http::fake(function ($request, $options) use (&$optionsSeen) {
            $optionsSeen[] = $options;

            return count($optionsSeen) === 1
                ? Http::response([], 429, ['Retry-After' => '5'])
                : Http::response($this->completion());
        });
        $provider = new AzureOpenAIProvider(
            sleeper: function ($seconds) use (&$waits): void {
                $waits[] = $seconds;
            },
            requestTimeoutSeconds: 180,
        );
        $this->assertSame('ok', $provider->chat([])['content']);
        $this->assertSame([5.0], $waits);
        $this->assertSame(180, $optionsSeen[0]['timeout']);
        $this->assertSame(180, $optionsSeen[1]['timeout']);
        $this->assertArrayNotHasKey('read_timeout', $optionsSeen[0]);
    }

    public function test_revocation_while_reading_tool_only_stream_closes_reader_without_returning_tools(): void
    {
        $revoked = false;
        $body = $this->trackedStream('data: '.json_encode(['choices' => [['delta' => ['tool_calls' => [[
            'index' => 0, 'id' => 'private-tool', 'function' => ['name' => 'remember', 'arguments' => '{}'],
        ]]]]]])."\n\n", function () use (&$revoked): void {
            $revoked = true;
        });
        Http::fake(fn () => Http::response($body));
        $deltas = [];
        try {
            (new AzureOpenAIProvider)->withTurnBudget(microtime(true) + 10, function () use (&$revoked): void {
                if ($revoked) {
                    throw new RuntimeException('Synthetic source revoked.');
                }
            })->chatStream([], [], function ($text) use (&$deltas): void {
                $deltas[] = $text;
            });
            $this->fail('Tool-only chunks must not bypass revocation checks.');
        } catch (RuntimeException $e) {
            $this->assertSame('Synthetic source revoked.', $e->getMessage());
        }
        $this->assertSame([], $deltas);
        $this->assertTrue($body->closed);
    }

    public function test_deadline_expiring_during_read_discards_late_text_and_closes_reader(): void
    {
        $body = $this->trackedStream($this->sse('SYNTHETIC_PRIVATE_LATE'), static fn () => usleep(250000));
        Http::fake(fn () => Http::response($body));
        $deltas = [];
        try {
            (new AzureOpenAIProvider)->withTurnBudget(microtime(true) + 0.2, static fn () => null)
                ->chatStream([], [], function ($text) use (&$deltas): void {
                    $deltas[] = $text;
                });
            $this->fail('Text read after the deadline must not escape.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('demorou demasiado', $e->getMessage());
        }
        $this->assertSame([], $deltas);
        $this->assertTrue($body->closed);
    }

    public function test_rejected_emission_closes_reader_and_stops_before_later_deltas(): void
    {
        $body = $this->trackedStream($this->sse('first').$this->sse('late'));
        Http::fake(fn () => Http::response($body));
        $deltas = [];
        try {
            (new AzureOpenAIProvider)->chatStream([], [], function ($text) use (&$deltas): void {
                $deltas[] = $text;
                throw new RuntimeException('Synthetic client disconnected.');
            });
            $this->fail('A disconnected emitter must abort consumption.');
        } catch (RuntimeException $e) {
            $this->assertSame('Synthetic client disconnected.', $e->getMessage());
        }
        $this->assertSame(['first'], $deltas);
        $this->assertTrue($body->closed);
    }

    private function invoke(AzureOpenAIProvider $provider, string $mode): void
    {
        $result = $mode === 'streaming' ? $provider->chatStream([], [], static fn () => null) : $provider->chat([]);
        $this->assertSame('ok', $result['content']);
    }

    private function completion(): array
    {
        return ['choices' => [['message' => ['content' => 'ok'], 'finish_reason' => 'stop']]];
    }

    private function sse(string $text): string
    {
        return 'data: '.json_encode(['choices' => [['delta' => ['content' => $text], 'finish_reason' => 'stop']]])."\n\n";
    }

    private function trackedStream(string $contents, ?Closure $afterRead = null): StreamInterface
    {
        $resource = fopen('php://temp', 'w+');
        fwrite($resource, $contents);
        rewind($resource);

        return new class($resource, $afterRead) extends Stream
        {
            public bool $closed = false;

            public function __construct($resource, private ?Closure $afterRead)
            {
                parent::__construct($resource);
            }

            public function read($length): string
            {
                $text = parent::read($length);
                if ($this->afterRead !== null) {
                    ($this->afterRead)();
                }

                return $text;
            }

            public function close(): void
            {
                $this->closed = true;
                parent::close();
            }
        };
    }
}

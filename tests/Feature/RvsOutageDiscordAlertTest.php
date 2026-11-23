<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use App\Http\Controllers\SimulateController;
use App\Services\Rvs\RvsOutageAlerter;
use Illuminate\Support\Facades\RateLimiter;
use App\Support\MailGuardStore;
use Tests\TestCase;

/**
 * LF-100261 — um aviso no Discord quando a Real Vida cai durante uma
 * simulação pública, nenhum enquanto continua em baixo, e outro quando volta.
 * O webhook é de teste e o Http está falsificado: nada sai para fora.
 */
class RvsOutageDiscordAlertTest extends TestCase
{
    use RefreshDatabase;

    private const HOOK = 'https://discord.invalid/api/webhooks/1/segredo';

    /** @var array{up: bool, reject: bool} */
    private array $rvs = ['up' => true, 'reject' => false];

    private bool $discordDown = false;

    /** Corre dentro do pedido ao Discord (para simular o que chega enquanto o aviso segue). */
    private ?\Closure $onDiscord = null;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.rvs_alerts.discord_webhook' => self::HOOK]);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'discord.invalid')) {
                $down = $this->discordDown;
                if ($this->onDiscord) {
                    $hook = $this->onDiscord;
                    $this->onDiscord = null;
                    $hook();
                }
                if ($down) {
                    throw new \Illuminate\Http\Client\ConnectionException('boom');
                }

                return Http::response('', 204);
            }
            if (str_contains($request->url(), 'authentication/authenticate')) {
                return Http::response(['token' => 'fake-token'], 200);
            }
            if ($this->rvs['reject']) {
                return Http::response(['errors' => ['Age' => ['x']]], 422);
            }

            return $this->rvs['up']
                ? Http::response(['premioTotalAnual' => 123.45, 'premioTotalFracionado' => 10.29], 200)
                : Http::response('Service Unavailable', 503);
        });
    }

    private function simulate(): void
    {
        // LF-101067: this test sends 13 public simulations from one IP; the per-IP
        // and global caps of #1127 (LF-100805, PublicInsuranceSimulatorCapTest)
        // are not what it tests, so each simulation starts under them.
        RateLimiter::clear(SimulateController::PUBLIC_INSURER_CALLS_KEY);
        RateLimiter::clear(SimulateController::PUBLIC_INSURER_CALLS_IP_KEY.'127.0.0.1');
        $this->postJson(route('simulate-health-public'), [
            'policyHolderAge'   => 47,
            'amount'            => 25000,
            'email'             => 'cliente.secreto@example.invalid',
            'phone'             => '912345678',
            'marketing_consent' => false,
        ]);
        $this->forgetTerminatingCallbacks();
    }

    /** A app do teste vive entre pedidos: sem isto cada terminate() repetia os callbacks dos anteriores. */
    private function forgetTerminatingCallbacks(): void
    {
        $property = new \ReflectionProperty($this->app, 'terminatingCallbacks');
        $property->setValue($this->app, []);
    }

    private function discordPosts(): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), 'discord.invalid'))
            ->map(fn ($pair) => $pair[0]->data()['content'])
            ->values()->all();
    }

    private function rvsDown(int $times = 1): void
    {
        $this->rvs['up'] = false;
        foreach (range(1, $times) as $_) {
            $this->simulate();
        }
    }

    private function rvsUp(int $times = 1): void
    {
        $this->rvs['up'] = true;
        foreach (range(1, $times) as $_) {
            $this->simulate();
        }
    }

    public function test_down_needs_two_failures_then_stays_quiet_and_recovery_needs_three_successes(): void
    {
        $this->rvsDown(1);
        $this->assertCount(0, $this->discordPosts(), 'Uma falha isolada avisou.');

        $this->rvsDown(9);
        $this->assertCount(1, $this->discordPosts(), 'Repetiu o aviso enquanto continua em baixo.');

        $this->rvsUp(2);
        $this->assertCount(1, $this->discordPosts());
        $this->rvsUp(1);
        $posts = $this->discordPosts();
        $this->assertCount(2, $posts);
        $this->assertStringContainsString('indisponível', $posts[0]);
        $this->assertStringContainsString('HTTP 503', $posts[0]);
        $this->assertStringContainsString('recuperada', $posts[1]);
        $this->assertStringContainsString('10 simulações', $posts[1]);
        $this->assertMatchesRegularExpression('/última falha às \d\d:\d\d/', $posts[1]);

        $this->rvsUp(2);
        $this->assertCount(2, $this->discordPosts(), 'Avisou a retoma duas vezes.');
    }

    public function test_a_single_failure_followed_by_a_success_posts_nothing(): void
    {
        $this->rvsDown(1);
        $this->rvsUp(3);

        $this->assertSame([], $this->discordPosts());
    }

    public function test_flapping_produces_at_most_one_pair(): void
    {
        $this->rvsDown(2);      // em baixo
        $this->rvsUp(1);
        $this->rvsDown(1);      // a série de sucessos recomeça
        $this->rvsUp(2);
        $this->rvsDown(1);
        $this->rvsUp(3);   // recuperada
        $this->rvsDown(1);      // uma falha isolada depois não volta a avisar

        $this->assertCount(2, $this->discordPosts());
    }

    public function test_ten_quiet_minutes_also_recover_on_the_next_success(): void
    {
        $this->rvsDown(2);
        $this->travel(11)->minutes();
        $this->rvsUp(1);

        $this->assertCount(2, $this->discordPosts());
    }

    public function test_a_failed_down_post_is_retried_on_the_next_failure(): void
    {
        $this->discordDown = true;
        $this->rvsDown(2);
        $this->assertCount(0, $this->discordPosts(), 'O Discord estava em baixo: nada foi entregue.');

        $this->discordDown = false;
        $this->travel(31)->seconds();
        $this->rvsDown(1);
        $this->assertCount(1, $this->discordPosts());

        $this->travel(31)->seconds();
        $this->rvsDown(3);
        $this->assertCount(1, $this->discordPosts(), 'Depois de entregue não se repete.');
    }

    public function test_the_messages_carry_no_client_data_or_url(): void
    {
        $this->rvsDown(2);
        $this->rvsUp(3);

        $posts = $this->discordPosts();
        $this->assertCount(2, $posts);
        foreach ($posts as $text) {
            $this->assertStringNotContainsString('secreto', $text);
            $this->assertStringNotContainsString('912345678', $text);
            $this->assertStringNotContainsString('discord.invalid', $text);
        }
    }

    public function test_an_insurer_refusal_is_not_an_outage(): void
    {
        $this->rvs['reject'] = true;
        $this->simulate();

        $this->assertSame([], $this->discordPosts());
    }

    public function test_without_the_webhook_nothing_is_posted_and_the_simulation_still_answers(): void
    {
        config(['services.rvs_alerts.discord_webhook' => '']);
        $this->rvs['up'] = false;

        $this->postJson(route('simulate-health-public'), [
            'policyHolderAge' => 47, 'amount' => 25000, 'email' => 'a@example.invalid', 'phone' => '912345678',
        ])->assertStatus(503);
        $this->forgetTerminatingCallbacks();
        $this->rvs['up'] = true;
        $this->simulate();

        $this->assertSame([], $this->discordPosts());
    }

    public function test_a_discord_failure_does_not_break_the_simulation(): void
    {
        $this->discordDown = true;
        $this->rvs['up'] = false;

        $this->postJson(route('simulate-health-public'), [
            'policyHolderAge' => 47, 'amount' => 25000, 'email' => 'a@example.invalid', 'phone' => '912345678',
        ])->assertStatus(503)->assertJsonPath('success', false);
    }

    // --- ordem dos posts e estado (chamadas diretas: os callbacks só correm quando se manda) ---

    private function direct(string $what, int $times = 1): void
    {
        foreach (range(1, $times) as $_) {
            $what === 'down'
                ? RvsOutageAlerter::failure('Health', 503, new \RuntimeException('x'))
                : RvsOutageAlerter::success('Health');
        }
    }

    private function flush(): void
    {
        $this->app->terminate();
        $this->forgetTerminatingCallbacks();
    }

    private function state(): array
    {
        return MailGuardStore::cache()->get('rvs_outage:health');
    }

    public function test_discord_down_when_the_outage_starts_then_back_and_recovered_posts_nothing(): void
    {
        $this->discordDown = true;
        $this->direct('down', 2);
        $this->flush();
        $this->discordDown = false;
        $this->direct('up', 3);
        $this->flush();

        $this->assertSame([], $this->discordPosts(), 'Anunciou a retoma de uma queda que nunca anunciou.');
    }

    public function test_a_down_post_still_queued_when_the_recovery_arrives_is_not_sent(): void
    {
        $this->direct('down', 2);   // aviso de queda agendado, ainda não enviado
        $this->direct('up', 3);     // a retoma chega primeiro
        $this->flush();

        $this->assertSame([], $this->discordPosts(), 'O aviso de queda saiu depois de a queda acabar.');
    }

    public function test_a_recovery_arriving_while_the_down_post_is_in_flight_goes_out_after_it(): void
    {
        $this->onDiscord = fn () => $this->direct('up', 3);
        $this->direct('down', 2);
        $this->flush();

        $posts = $this->discordPosts();
        $this->assertCount(2, $posts);
        $this->assertStringContainsString('indisponível', $posts[0]);
        $this->assertStringContainsString('recuperada', $posts[1]);
        $this->assertNull(MailGuardStore::cache()->get('rvs_outage:health'));
    }

    public function test_a_stale_down_post_callback_does_not_mark_the_newer_outage_as_announced(): void
    {
        // Enquanto o aviso A segue: retoma e uma queda nova (B); o Discord passa a falhar.
        $this->onDiscord = function () {
            $this->direct('up', 3);
            $this->direct('down', 2);
            $this->discordDown = true;
        };
        $this->direct('down', 2);
        $this->flush();

        $this->assertCount(1, $this->discordPosts());
        $this->assertFalse($this->state()['down_posted'], 'O callback de A marcou B como avisado.');
    }

    public function test_an_isolated_failure_after_a_pending_recovery_does_not_cancel_it(): void
    {
        // Aviso de queda em voo; chegam 3 sucessos e depois UMA falha isolada.
        $this->onDiscord = function () {
            $this->direct('up', 3);
            $this->direct('down', 1);
        };
        $this->direct('down', 2);
        $this->flush();

        $posts = $this->discordPosts();
        $this->assertCount(2, $posts, 'O Discord ficou vermelho: a retoma perdeu-se.');
        $this->assertStringContainsString('recuperada', $posts[1]);
    }
}

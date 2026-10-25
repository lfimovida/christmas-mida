<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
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

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.rvs_alerts.discord_webhook' => self::HOOK]);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'discord.invalid')) {
                if ($this->discordDown) {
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

    public function test_down_then_repeated_failures_then_recovery_post_exactly_two_messages(): void
    {
        $this->rvs['up'] = false;
        $this->simulate();
        $this->assertCount(1, $this->discordPosts());

        foreach (range(1, 9) as $_) {
            $this->simulate();
        }
        $this->assertCount(1, $this->discordPosts(), 'Repetiu o aviso enquanto continua em baixo.');

        $this->rvs['up'] = true;
        $this->simulate();
        $posts = $this->discordPosts();
        $this->assertCount(2, $posts);
        $this->assertStringContainsString('indisponível', $posts[0]);
        $this->assertStringContainsString('HTTP 503', $posts[0]);
        $this->assertStringContainsString('recuperada', $posts[1]);
        $this->assertStringContainsString('10 simulações', $posts[1]);

        $this->simulate();
        $this->assertCount(2, $this->discordPosts(), 'Avisou a retoma duas vezes.');
    }

    public function test_the_messages_carry_no_client_data_or_url(): void
    {
        $this->rvs['up'] = false;
        $this->simulate();
        $this->rvs['up'] = true;
        $this->simulate();

        foreach ($this->discordPosts() as $text) {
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
}

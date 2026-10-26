<?php

namespace Tests\Feature;

use App\Exceptions\InsurerHttpException;
use App\Models\CreditSimulatorSetting;
use App\Services\Insurance\RealVidaHabitacaoSimulator;
use App\Services\Rvs\RvsOutageAlerter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * LF-100261 — o simulador de crédito (CreditSimulatorController::quoteScenarios)
 * conta para os avisos da Real Vida: duas falhas deles → 1 aviso; um pedido
 * com quatro cenários bons vale UM sucesso, não quatro.
 */
class RvsOutageCreditSimulatorAlertTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        CreditSimulatorSetting::updateOrCreate(['key' => 'simulador_publico_ativo'], ['value' => true]);
        config(['services.rvs_alerts.discord_webhook' => 'https://discord.invalid/api/webhooks/1/segredo']);
        Http::fake(fn (Request $r) => Http::response('', 204));
    }

    private function creditRequest(): void
    {
        $this->post(route('credit-simulator.public.store'), [
            'loan_amount' => 180000, 'acquisition_value' => 200000, 'term_years' => 30,
            'birth_date_1' => '1990-05-10', 'birth_date_2' => null,
        ]);
        $this->get(route('credit-simulator.public.results'))->assertOk();
        $property = new \ReflectionProperty($this->app, 'terminatingCallbacks');
        $property->setValue($this->app, []);
    }

    private function discordPosts(): array
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), 'discord.invalid'))
            ->map(fn ($pair) => $pair[0]->data()['content'])->values()->all();
    }

    public function test_two_insurer_failures_in_the_credit_simulator_post_one_down_message(): void
    {
        $this->mock(RealVidaHabitacaoSimulator::class, fn ($m) => $m->shouldReceive('quoteMonthly')
            ->andThrow(new InsurerHttpException(503, 'Service Unavailable', 'HTTP 503')));

        $this->creditRequest();
        $this->assertSame([], $this->discordPosts(), 'Uma falha isolada avisou.');
        $this->creditRequest();
        $this->creditRequest();

        $posts = $this->discordPosts();
        $this->assertCount(1, $posts);
        $this->assertStringContainsString('indisponível', $posts[0]);
    }

    public function test_one_request_with_four_good_scenarios_counts_as_a_single_success(): void
    {
        RvsOutageAlerter::failure('VH', 503, new \RuntimeException('x'));
        RvsOutageAlerter::failure('VH', 503, new \RuntimeException('x'));
        $this->app->terminate();   // aviso de queda entregue
        $property = new \ReflectionProperty($this->app, 'terminatingCallbacks');
        $property->setValue($this->app, []);
        $this->assertCount(1, $this->discordPosts());

        $this->mock(RealVidaHabitacaoSimulator::class, fn ($m) => $m->shouldReceive('quoteMonthly')
            ->andReturn(['monthly' => 23.45, 'annual' => 281.4, 'raw' => []]));

        $this->creditRequest();   // 4 cotações boas
        $this->assertCount(1, $this->discordPosts(), 'Um pedido bastou para a retoma.');
        $this->creditRequest();
        $this->assertCount(1, $this->discordPosts());
        $this->creditRequest();
        $this->assertCount(2, $this->discordPosts());
    }
}

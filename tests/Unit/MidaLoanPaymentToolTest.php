<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\CreditSimulatorService;
use App\Services\Mida\MidaSystemPrompt;
use App\Services\Mida\MidaToolRegistry;
use Tests\TestCase;

/**
 * LF-100929 — quality round 6 (DEV conv 946): asked for the instalment of
 * 250 000 € over 30 years at 3,5 %, Mida did the maths in the text and said
 * «≈ 1.120,80 €/mês». The simulator's own annuity gives 1.122,61 €. The number
 * must come from a tool, and that tool must be the simulator's formula.
 */
class MidaLoanPaymentToolTest extends TestCase
{
    private function user(string $role): User
    {
        $user = new class extends User {
            public ?string $fakeRole = null;

            public function getRoleNames(): \Illuminate\Support\Collection
            {
                return collect(array_filter([$this->fakeRole]));
            }
        };
        $user->forceFill(['can_access_insurance' => true]);
        $user->fakeRole = $role;

        return $user;
    }

    private function calc(array $args): array
    {
        return app(MidaToolRegistry::class)->execute('calculate_loan_payment', $args, $this->user('CreditManager'));
    }

    public function test_the_round_six_question_gets_the_simulators_number(): void
    {
        $result = $this->calc(['loan_amount' => 250000, 'annual_rate_pct' => 3.5, 'term_years' => 30]);

        $this->assertTrue($result['ok']);
        $data = json_decode($result['content'], true);
        $this->assertSame(1122.61, $data['prestacao_mensal']);
        $this->assertSame(CreditSimulatorService::annuityPayment(250000, 3.5, 360), $data['prestacao_mensal']);
        $this->assertSame(360, $data['prazo_meses']);
        $this->assertSame(404139.6, $data['total_pago']);
        $this->assertSame(154139.6, $data['total_juros']);
        $this->assertStringContainsString('Não inclui seguros', $data['pressupostos']);
    }

    public function test_months_win_over_years_and_zero_rate_divides_evenly(): void
    {
        $data = json_decode($this->calc(['loan_amount' => 12000, 'annual_rate_pct' => 0, 'term_years' => 30, 'term_months' => 12])['content'], true);

        $this->assertSame(12, $data['prazo_meses']);
        $this->assertEquals(1000, $data['prestacao_mensal']); // JSON turns 1000.0 into 1000
    }

    public function test_missing_or_absurd_inputs_are_refused_not_guessed(): void
    {
        foreach ([
            ['loan_amount' => 250000, 'term_years' => 30],
            ['loan_amount' => 250000, 'annual_rate_pct' => 3.5],
            ['loan_amount' => 0, 'annual_rate_pct' => 3.5, 'term_years' => 30],
            ['loan_amount' => 250000, 'annual_rate_pct' => -1, 'term_years' => 30],
            ['loan_amount' => 250000, 'annual_rate_pct' => 350, 'term_years' => 30],
            ['loan_amount' => 250000, 'annual_rate_pct' => 3.5, 'term_years' => 80],
        ] as $args) {
            $this->assertFalse($this->calc($args)['ok'], json_encode($args));
        }
    }

    public function test_every_profile_that_opens_the_simulator_gets_the_tool(): void
    {
        foreach (['Trainer', 'Trainee', 'MarketingDirector', 'CreditManager', 'FinancialDirector', 'Consultant', 'CEO'] as $role) {
            $names = array_map(fn (array $d) => $d['function']['name'],
                app(MidaToolRegistry::class)->definitionsForUser($this->user($role)));
            $this->assertContains('calculate_loan_payment', $names, $role);
        }
    }

    public function test_the_prompt_forbids_doing_the_maths_in_the_text(): void
    {
        $rules = (new \ReflectionClassConstant(MidaSystemPrompt::class, 'RULES'))->getValue();

        $this->assertStringContainsString('não faz contas de cabeça', $rules);
        $this->assertStringContainsString('calculate_loan_payment', $rules);
    }
}

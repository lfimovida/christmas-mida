<?php

namespace Tests\Feature\Mida;

use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-100929 — moved out of Tests\Unit\MidaLoanPaymentToolTest (t41 Batch I):
 * building the whole catalog now reaches RealEstateProcessController::canOpen,
 * which queries the roles table, so this check needs the schema.
 */
class MidaLoanPaymentToolCatalogTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_every_profile_that_opens_the_simulator_gets_the_tool(): void
    {
        foreach (['Trainer', 'Trainee', 'MarketingDirector', 'CreditManager', 'FinancialDirector', 'Consultant', 'CEO'] as $role) {
            $names = array_map(fn (array $d) => $d['function']['name'],
                app(MidaToolRegistry::class)->definitionsForUser($this->user($role)));
            $this->assertContains('calculate_loan_payment', $names, $role);
        }
    }
}

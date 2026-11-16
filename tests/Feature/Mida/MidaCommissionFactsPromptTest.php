<?php

namespace Tests\Feature\Mida;

use App\Models\User;
use App\Services\Mida\MidaNavigation;
use App\Services\Mida\MidaSystemPrompt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100952 — Mida quality round 9 (DEV, 16/11): a diretor and a formando were told there is no
 * receipt to issue (a published month waits for the person's recibo, or it is not paid), and three
 * roles got an invented payment date. The prompt now states the receipt flow and that the platform
 * has no payment date, to every role with a commissions page, and to nobody else.
 */
class MidaCommissionFactsPromptTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        Role::findOrCreate($role, 'web');
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole($role);

        return $user->fresh();
    }

    public static function roles(): array
    {
        return array_map(fn ($r) => [$r], ['Consultant', 'Trainee', 'TeamDirector', 'NationalCoordinator', 'CreditManager', 'CEO', 'FinancialDirector', 'Marketing', 'Trainer']);
    }

    #[DataProvider('roles')]
    public function test_the_commission_facts_follow_the_commissions_page(string $role): void
    {
        $user = $this->user($role);
        $prompt = MidaSystemPrompt::build($user, []);

        if (MidaNavigation::commissionsRoute($user) !== null) {
            $this->assertStringContainsString(MidaSystemPrompt::COMMISSION_FACTS, $prompt, "{$role} has a commissions page");
        } else {
            $this->assertStringNotContainsString('Pendente de Recibo', $prompt, "{$role} has no commissions page");
        }
    }

    /** Roles that got a wrong answer on DEV have a commissions page here too, so the guard is not vacuous (CreditManager only via a data-driven dashboard shortcut, covered by the provider). */
    public function test_the_roles_from_round_9_get_the_facts(): void
    {
        foreach (['TeamDirector', 'Trainee', 'CEO'] as $role) {
            $this->assertStringContainsString(MidaSystemPrompt::COMMISSION_FACTS, MidaSystemPrompt::build($this->user($role), []), $role);
        }
    }

    public function test_the_facts_say_what_the_platform_does(): void
    {
        $facts = MidaSystemPrompt::COMMISSION_FACTS;
        // The statuses the facts name are the real ones.
        foreach (['Pendente de Recibo', 'Pendente de Pagamento', 'Pago'] as $name) {
            $this->assertStringContainsString("«{$name}»", $facts);
        }
        $this->assertStringContainsString('nunca diga que não é preciso emitir ou carregar recibo', $facts);
        // t44: a month generated without payment has no recibo, and the tools carry that flag.
        $this->assertStringContainsString('payout_off verdadeiro nas ferramentas', $facts);
        $this->assertStringContainsString('não tem valor a receber nem recibo a emitir', $facts);
        // t44: the financial department or the CEO may upload it and mark it paid.
        $this->assertStringContainsString('a direção financeira ou o CEO também o podem carregar por ela', $facts);
        $this->assertStringContainsString('até a direção financeira ou o CEO o marcarem como pago', $facts);
        $this->assertStringContainsString('nunca indique uma data ou prazo', $facts);
        $this->assertStringContainsString('Produção (prémios, escrituras) não é comissão', $facts);
    }
}

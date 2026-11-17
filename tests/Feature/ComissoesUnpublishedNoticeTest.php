<?php

namespace Tests\Feature;

use App\Models\Commission;
use App\Models\CommissionStatus;
use App\Models\GeneralSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1472 — quem não é CEO/Direção Financeira só vê meses publicados; com o
 * mês anterior por publicar, /comissoes mostra uma frase em vez de uma página
 * vazia. A frase só diz o mês: não alarga o que se vê de dados por publicar.
 */
class ComissoesUnpublishedNoticeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['NationalCoordinator', 'Coordinator', 'TeamDirector', 'JuniorDistrictDirector', 'OperationsDirector', 'FinancialDirector', 'CEO'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->travelTo(now()->setDate(2026, 10, 8));
    }

    private function user(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    private function props(TestResponse $response): array
    {
        return $response->viewData('page')['props'];
    }

    private function commission(User $user, int $year, int $month): Commission
    {
        $status = CommissionStatus::where('slug', 'pending-receipt')->first();
        if (! $status) {
            $status = new CommissionStatus();
            $status->name = 'Pendente de Recibo';
            $status->slug = 'pending-receipt';
            $status->save();
        }

        return Commission::create([
            'user_id' => $user->id, 'year' => $year, 'month' => $month,
            'commission_status_id' => $status->id,
            'total_api' => 15000, 'gross_commission' => 1200, 'retention_fund' => 120, 'net_amount' => 1080,
        ]);
    }

    public function test_every_role_with_a_statement_sees_the_notice_when_last_month_is_unpublished(): void
    {
        foreach (['NationalCoordinator', 'Coordinator', 'TeamDirector', 'JuniorDistrictDirector', 'OperationsDirector'] as $role) {
            $props = $this->props($this->actingAs($this->user($role))->get('/comissoes')->assertOk());

            $this->assertSame(
                'Se tiver comissões em setembro, o extrato fica disponível quando a gestão o publicar.',
                $props['unpublishedNotice'],
                $role
            );
        }
    }

    public function test_the_notice_does_not_leak_the_unpublished_statement(): void
    {
        $user = $this->user('NationalCoordinator');
        $this->commission($user, 2026, 9);

        $props = $this->props($this->actingAs($user)->get('/comissoes')->assertOk());

        $this->assertNotNull($props['unpublishedNotice']);
        $this->assertSame([], $props['monthlySummaries']);
        $this->assertSame([], $props['commissionPolicies']);
    }

    public function test_the_notice_shows_next_to_older_published_months(): void
    {
        $user = $this->user('NationalCoordinator');
        $this->commission($user, 2026, 8);
        GeneralSetting::publishCommissionMonth(2026, 8);
        $this->commission($user, 2026, 9);

        $props = $this->props($this->actingAs($user)->get('/comissoes')->assertOk());

        $this->assertStringContainsString('setembro', (string) $props['unpublishedNotice']);
        $this->assertSame([8], collect($props['monthlySummaries'])->pluck('month')->all());
    }

    public function test_no_notice_once_last_month_is_published(): void
    {
        $user = $this->user('NationalCoordinator');
        $this->commission($user, 2026, 9);
        GeneralSetting::publishCommissionMonth(2026, 9);

        $props = $this->props($this->actingAs($user)->get('/comissoes')->assertOk());

        $this->assertNull($props['unpublishedNotice']);
        $this->assertSame([9], collect($props['monthlySummaries'])->pluck('month')->all());
    }

    public function test_the_homepage_offers_the_commissions_card_to_the_roles_with_a_statement(): void
    {
        foreach (['NationalCoordinator', 'Coordinator', 'TeamDirector', 'JuniorDistrictDirector', 'OperationsDirector'] as $role) {
            $props = $this->props($this->actingAs($this->user($role))->get(route('homepage'))->assertOk());

            $this->assertTrue($props['homepageNavigation']['personalCommissions'], $role);
        }
    }

    public function test_the_ceo_and_financial_homepages_do_not_gain_a_personal_commissions_card(): void
    {
        foreach (['CEO', 'FinancialDirector'] as $role) {
            $props = $this->props($this->actingAs($this->user($role))->get(route('homepage'))->assertOk());

            $this->assertFalse($props['homepageNavigation']['personalCommissions'], $role);
        }
    }

    public function test_the_financial_roles_never_get_the_notice(): void
    {
        foreach (['CEO', 'FinancialDirector'] as $role) {
            $props = $this->props($this->actingAs($this->user($role))->get('/comissoes')->assertOk());
            $this->assertNull($props['unpublishedNotice'], $role);
        }
    }

    public function test_the_january_notice_names_december(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 15));

        $props = $this->props($this->actingAs($this->user('NationalCoordinator'))->get('/comissoes')->assertOk());

        $this->assertStringContainsString('dezembro', $props['unpublishedNotice']);
    }
}

<?php

namespace Tests\Feature;

use App\Http\Controllers\DevPopupSimulatorController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The DEV-only homepage pop-up simulator.
 *
 * What it must do: let someone who is NOT a consultant (a CEO, say) see the two
 * pop-ups with REAL data, as another user and/or on another date — without
 * touching the database. What it must never do: exist in production.
 *
 * The tests assert the props the homepage actually renders from, not the
 * session contents: the pop-ups read `birthdaysToday` / `atRiskPolicies`, so
 * that is where a broken simulation would show.
 */
class DevPopupSimulatorTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;
    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'Consultant', 'SuperAdmin'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->ceo = User::factory()->create(['email_verified_at' => now()]);
        $this->ceo->assignRole('CEO');

        $this->consultant = User::factory()->create(['email_verified_at' => now()]);
        $this->consultant->assignRole('Consultant');
    }

    /** Minimal chain: sector → type/status/splitting → proposal → insurance proposal. */
    private function seedCatalogs(): array
    {
        $sectorId = DB::table('business_sectors')->insertGetId(['name' => 'Seguros', 'slug' => 'seguros']);
        $typeId = DB::table('insurance_types')->insertGetId([
            'business_sector_id' => $sectorId, 'name' => 'Vida', 'slug' => 'vida', 'rv_code' => 'VD',
        ]);
        $statusId = DB::table('policy_statuses')->insertGetId(['name' => 'Ativa']);
        $splittingId = DB::table('payment_splittings')->insertGetId(['name' => 'Anual', 'order' => 1]);
        $proposalStatusId = DB::table('proposal_statuses')->insertGetId([
            'name' => 'Emitida', 'slug' => 'emitida', 'business_sector_id' => $sectorId,
        ]);

        return compact('sectorId', 'typeId', 'statusId', 'splittingId', 'proposalStatusId');
    }

    /**
     * A client whose birthday the service can resolve, on an ACTIVE policy owned
     * by $owner. Resolution is by NIF (the path imported policies use).
     */
    private function seedClientWithBirthday(User $owner, string $birthDate, string $name, string $nif): void
    {
        $c = $this->seedCatalogs();

        $proposalId = DB::table('proposals')->insertGetId([
            'business_sector_id' => $c['sectorId'],
            'proposal_status_id' => $c['proposalStatusId'],
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $insuranceProposalId = DB::table('insurance_proposals')->insertGetId([
            'proposal_id' => $proposalId,
            'insurance_type_id' => $c['typeId'],
            'iban' => 'PT50000000000000000000000',
            'payment_splitting_id' => $c['splittingId'],
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('policyholders')->insert([
            'insurance_proposal_id' => $insuranceProposalId,
            'name' => $name,
            'taxpayer_number' => $nif,
            'birth_date' => $birthDate,
            'email' => 'cliente@invalid.example',
            'phone_number' => '912000000',
            'address' => 'Rua de Teste 1',
            'zip_code' => '1000-000',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('policies')->insert([
            'number' => 'POL-' . $nif,
            'start_date' => now()->subYear()->toDateString(),
            'cancel_date' => null,
            'base_api' => 100, 'complementary_api' => 0,
            'taxpayer_number' => $nif,
            'insurance_type_id' => $c['typeId'],
            'policy_status_id' => $c['statusId'],
            'user_id' => $owner->id,
            'holder_name' => $name,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** One Real Vida snapshot receipt in $report, owned by $owner. */
    private function seedAtRisk(User $owner, string $report, int $daysOverdue, string $policyNumber): void
    {
        DB::table('rvs_snapshot_receipts')->insert([
            'report' => $report,
            'policy_number' => $policyNumber,
            'owner_user_id' => $owner->id,
            'holder_name' => 'Cliente Em Risco',
            'premium_total' => 120.50,
            'days_overdue' => $daysOverdue,
            'due_date' => now()->subDays($daysOverdue)->toDateString(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function homepageProps(): array
    {
        return $this->actingAs($this->ceo)
            ->get(route('homepage'))
            ->assertOk()
            ->viewData('page')['props'];
    }

    public function test_every_route_404s_in_production(): void
    {
        $this->app['env'] = 'production';

        // Laravel only skips CSRF while the env is "testing"; flipping it to
        // production turns that middleware back on, and a 419 would never reach
        // the gate this test is about. Only CSRF is disabled — the route, its
        // auth middleware and the controller all run for real.
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);

        $this->actingAs($this->ceo)->post(route('dev.popups.apply'), ['date' => '2026-01-01'])->assertNotFound();
        $this->actingAs($this->ceo)->delete(route('dev.popups.clear'))->assertNotFound();
        $this->actingAs($this->ceo)->get(route('dev.popups.help'))->assertNotFound();
    }

    public function test_a_ceo_sees_no_popups_without_the_simulation(): void
    {
        $this->seedClientWithBirthday($this->consultant, '1980-03-15', 'Ana Aniversariante', '111111111');
        $this->seedAtRisk($this->consultant, 'pending_cancellation', 40, 'POL-RISK-1');

        $props = $this->homepageProps();

        $this->assertSame([], $props['birthdaysToday'], 'o portão de perfil devia esconder o pop-up de aniversários');
        $this->assertSame([], $props['atRiskPolicies'], 'o portão de perfil devia esconder o pop-up de risco');
        $this->assertTrue($props['devPopupSim']['enabled']);
        $this->assertFalse($props['devPopupSim']['active']);
    }

    public function test_simulating_a_consultant_on_a_date_shows_that_days_birthdays_to_a_ceo(): void
    {
        // Birthday on 15 March; the simulated date is 15 March of next year.
        $this->seedClientWithBirthday($this->consultant, '1980-03-15', 'Ana Aniversariante', '111111111');
        $simulated = now()->addYear()->setDate(now()->addYear()->year, 3, 15)->toDateString();

        $this->actingAs($this->ceo)
            ->post(route('dev.popups.apply'), [
                'viewer_user_id' => $this->consultant->id,
                'date' => $simulated,
            ])
            ->assertRedirect();

        $props = $this->homepageProps();

        $this->assertCount(1, $props['birthdaysToday']);
        $this->assertSame('Ana Aniversariante', $props['birthdaysToday'][0]['name']);
        $this->assertTrue($props['devPopupSim']['active']);
        $this->assertSame($this->consultant->name, $props['devPopupSim']['viewer_name']);
    }

    public function test_a_date_without_birthdays_shows_nothing_even_while_simulating(): void
    {
        $this->seedClientWithBirthday($this->consultant, '1980-03-15', 'Ana Aniversariante', '111111111');

        $this->actingAs($this->ceo)->post(route('dev.popups.apply'), [
            'viewer_user_id' => $this->consultant->id,
            'date' => now()->addYear()->setDate(now()->addYear()->year, 3, 16)->toDateString(),
        ]);

        $this->assertSame([], $this->homepageProps()['birthdaysToday']);
    }

    public function test_simulating_a_consultant_shows_their_at_risk_policies_with_the_right_level(): void
    {
        // 4 = "em processo de anulação"; 5 = cancelada. The worst report wins.
        $this->seedAtRisk($this->consultant, 'pending_cancellation', 40, 'POL-RISK-4');
        $this->seedAtRisk($this->consultant, 'cancelled', 70, 'POL-RISK-5');
        $this->seedAtRisk($this->consultant, 'overdue', 25, 'POL-RISK-3');

        $this->actingAs($this->ceo)->post(route('dev.popups.apply'), [
            'viewer_user_id' => $this->consultant->id,
        ]);

        $levels = collect($this->homepageProps()['atRiskPolicies'])->pluck('level', 'number');

        $this->assertSame(4, $levels['POL-RISK-4'] ?? null);
        $this->assertSame(5, $levels['POL-RISK-5'] ?? null);
        $this->assertSame(3, $levels['POL-RISK-3'] ?? null, 'com 25 dias de atraso o nível é 3');
    }

    public function test_the_simulation_does_not_leak_another_consultants_data(): void
    {
        $other = User::factory()->create(['email_verified_at' => now()]);
        $other->assignRole('Consultant');
        $this->seedAtRisk($other, 'cancelled', 70, 'POL-OUTRO');

        $this->actingAs($this->ceo)->post(route('dev.popups.apply'), [
            'viewer_user_id' => $this->consultant->id,
        ]);

        $this->assertSame([], $this->homepageProps()['atRiskPolicies']);
    }

    public function test_clearing_puts_the_real_user_back(): void
    {
        $this->seedAtRisk($this->consultant, 'cancelled', 70, 'POL-RISK-5');

        $this->actingAs($this->ceo)->post(route('dev.popups.apply'), ['viewer_user_id' => $this->consultant->id]);
        $this->assertCount(1, $this->homepageProps()['atRiskPolicies']);

        $this->actingAs($this->ceo)->delete(route('dev.popups.clear'))->assertRedirect();

        $props = $this->homepageProps();
        $this->assertSame([], $props['atRiskPolicies']);
        $this->assertFalse($props['devPopupSim']['active']);
    }

    public function test_the_session_is_ignored_in_production_even_if_it_is_set(): void
    {
        $this->seedAtRisk($this->consultant, 'cancelled', 70, 'POL-RISK-5');

        $this->actingAs($this->ceo)->post(route('dev.popups.apply'), ['viewer_user_id' => $this->consultant->id]);
        $this->assertCount(1, $this->homepageProps()['atRiskPolicies'], 'pré-condição: fora de produção mostra');

        // Same session, production build: the gate is in HomepageController too,
        // so a leftover session key can never resurrect the simulation.
        $this->app['env'] = 'production';

        $props = $this->actingAs($this->ceo)->get(route('homepage'))->assertOk()->viewData('page')['props'];

        $this->assertSame([], $props['atRiskPolicies']);
        $this->assertSame([], $props['birthdaysToday']);
        $this->assertFalse($props['devPopupSim']['enabled']);
    }

    public function test_the_help_endpoint_names_the_dates_and_the_owners_of_each_level(): void
    {
        $this->seedClientWithBirthday($this->consultant, '1980-03-15', 'Ana Aniversariante', '111111111');
        $this->seedAtRisk($this->consultant, 'pending_cancellation', 40, 'POL-RISK-4');

        // A date 90 days before the birthday, so it falls inside the window.
        $from = now()->addYear()->setDate(now()->addYear()->year, 3, 15)->subDays(30)->toDateString();

        $data = $this->actingAs($this->ceo)
            ->get(route('dev.popups.help', ['date' => $from]))
            ->assertOk()
            ->json();

        $dates = collect($data['birthday_dates'])->pluck('date')->all();
        $this->assertContains(now()->addYear()->setDate(now()->addYear()->year, 3, 15)->toDateString(), $dates);

        $level4 = collect($data['at_risk_levels'])->firstWhere('level', 4);
        $this->assertSame($this->consultant->id, $level4['owners'][0]['user_id']);
        $this->assertSame(1, $level4['owners'][0]['policies']);
    }

    public function test_the_simulation_writes_nothing_to_the_database(): void
    {
        $this->seedAtRisk($this->consultant, 'cancelled', 70, 'POL-RISK-5');

        $before = [
            'receipts' => DB::table('rvs_snapshot_receipts')->count(),
            'policies' => DB::table('policies')->count(),
            'holders'  => DB::table('policyholders')->count(),
        ];

        $this->actingAs($this->ceo)->post(route('dev.popups.apply'), [
            'viewer_user_id' => $this->consultant->id,
            'date' => now()->toDateString(),
        ]);
        $this->homepageProps();
        $this->actingAs($this->ceo)->delete(route('dev.popups.clear'));

        $this->assertSame($before, [
            'receipts' => DB::table('rvs_snapshot_receipts')->count(),
            'policies' => DB::table('policies')->count(),
            'holders'  => DB::table('policyholders')->count(),
        ]);
    }

    /**
     * LF-101038 — DEV runs on a prod dump with APP_ENV=staging: «not production»
     * alone let ANY logged-in account read another consultant's real clients.
     */
    public function test_a_consultant_cannot_use_any_simulator_route(): void
    {
        $other = User::factory()->create(['email_verified_at' => now()]);
        $other->assignRole('Consultant');
        $this->seedClientWithBirthday($other, '1980-03-15', 'Cliente Do Outro', '222222222');

        $this->actingAs($this->consultant)
            ->post(route('dev.popups.apply'), ['viewer_user_id' => $other->id])
            ->assertNotFound();
        $this->actingAs($this->consultant)->delete(route('dev.popups.clear'))->assertNotFound();
        $this->actingAs($this->consultant)->get(route('dev.popups.help'))->assertNotFound();

        $this->assertNull(session(DevPopupSimulatorController::SESSION_KEY), 'a refused apply stores nothing');
    }

    public function test_a_planted_session_key_never_impersonates_for_a_consultant(): void
    {
        $other = User::factory()->create(['email_verified_at' => now()]);
        $other->assignRole('Consultant');
        $this->seedAtRisk($other, 'cancelled', 70, 'POL-DO-OUTRO');

        $props = $this->actingAs($this->consultant)
            ->withSession([DevPopupSimulatorController::SESSION_KEY => ['viewer_user_id' => $other->id, 'date' => null]])
            ->get(route('homepage'))
            ->assertOk()
            ->viewData('page')['props'];

        $this->assertNotContains('POL-DO-OUTRO', collect($props['atRiskPolicies'] ?? [])->pluck('number')->all());
        $this->assertFalse($props['devPopupSim']['enabled'], 'the DEV card is hidden from a consultant');
    }

    public function test_a_superadmin_may_use_the_simulator(): void
    {
        $admin = User::factory()->create(['email_verified_at' => now()]);
        $admin->assignRole('SuperAdmin');

        $this->actingAs($admin)->get(route('dev.popups.help'))->assertOk();
        $this->actingAs($admin)
            ->post(route('dev.popups.apply'), ['viewer_user_id' => $this->consultant->id])
            ->assertRedirect();
    }
}

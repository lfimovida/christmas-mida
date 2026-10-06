<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100198 — decisão do André (29/09): o pódio «Top 3» do separador Pessoal
 * de /painel mostra nomes E valores dos colegas de propósito (gamificação),
 * tal como o /ranking mostra os montantes de escritura. Este teste fixa o que
 * está no JSON hoje, para que uma mudança futura seja deliberada: quem a
 * fizer tem de mudar este teste, e o cartão explica porquê.
 */
class DashboardPodiumIntentionalValuesTest extends TestCase
{
    use RefreshDatabase;

    private InsuranceType $type;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Consultant', 'CEO'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);
        PolicyStatus::firstWhere('slug', 'active') ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']);

        $this->type = InsuranceType::forceCreate([
            'business_sector_id' => 1, 'name' => 'Vida Teste', 'slug' => 'vida-teste', 'rv_code' => 'VT',
        ]);
    }

    private function consultant(string $name): User
    {
        $user = User::factory()->create(['name' => $name, 'can_access_insurance' => true]);
        $user->assignRole('Consultant');

        return $user;
    }

    private function policyLastMonth(User $owner, float $api): void
    {
        static $n = 0;

        Policy::create([
            'number' => 'POD/'.++$n,
            'start_date' => now()->subMonthNoOverflow()->startOfMonth()->addDays(3)->toDateString(),
            'cancel_date' => null,
            'is_reactivated' => false,
            'base_api' => $api,
            'complementary_api' => 0,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $this->type->id,
            'policy_status_id' => PolicyStatus::firstWhere('slug', 'active')->id,
            'user_id' => $owner->id,
        ]);
    }

    public function test_o_podio_de_seguros_leva_nomes_ordem_e_valores_dos_colegas(): void
    {
        $first = $this->consultant('Consultora Primeira');
        $second = $this->consultant('Consultor Segundo');
        $this->policyLastMonth($first, 4321.98);
        $this->policyLastMonth($second, 1234.57);

        $viewer = $this->consultant('Consultor Sem Produção');

        $this->actingAs($viewer)->get(route('dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Index')
                ->where('resultados.topWorkers.seguros.0.name', 'Consultora Primeira')
                ->where('resultados.topWorkers.seguros.0.value', fn ($v) => abs((float) $v - 4321.98) < 0.005)
                ->where('resultados.topWorkers.seguros.1.name', 'Consultor Segundo')
                ->where('resultados.topWorkers.seguros.1.value', fn ($v) => abs((float) $v - 1234.57) < 0.005)
                ->where('resultados.topWorkers.scope_label', 'Consultores'));
    }
}

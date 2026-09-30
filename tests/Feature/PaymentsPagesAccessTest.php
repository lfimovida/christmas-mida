<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Support\RouteRoleGate;
use App\Models\User;
use App\Services\FeatureUsage\ShortcutService;
use Illuminate\Support\Facades\DB;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100197 — /pagamentos/interno e /pagamentos/consultor só tinham `auth`:
 * qualquer papel abria a lista de internos e a lista de consultores por grupo.
 * Audiência decidida pelo André (29/09): CEO, SuperAdmin, Direção Financeira e
 * Coordenação Administrativa. O `role:` manda os restantes para a página
 * inicial com um aviso, como em todas as rotas guardadas por `role:`; a página
 * não chega a ser construída.
 */
class PaymentsPagesAccessTest extends TestCase
{
    use RefreshDatabase;

    private const AUDIENCE = ['CEO', 'SuperAdmin', 'FinancialDirector', 'AdministrativeCoordinator'];

    private const PAGES = [
        'payments.internal' => 'Payments/internal',
        'payments.consultant' => 'Payments/consultant',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);
    }

    private function userWith(?string $role): User
    {
        $user = User::factory()->create(['is_interno' => true]);
        if ($role) {
            $user->assignRole($role);
        }

        return $user;
    }

    /** A declaração da rota é a audiência decidida, nem mais nem menos. */
    public function test_a_rota_declara_a_audiencia_decidida(): void
    {
        $audience = self::AUDIENCE;
        sort($audience);

        foreach (array_keys(self::PAGES) as $route) {
            $lists = RouteRoleGate::roleLists($route);
            $this->assertCount(1, $lists, $route);
            $roles = $lists[0];
            sort($roles);
            $this->assertSame($audience, $roles, $route);
        }
    }

    /**
     * A condição que tirava os «Internos» à Direção Financeira era a única
     * linha por papel da página, e estava ao contrário (decisão do André, 29/09).
     */
    public function test_a_direcao_financeira_ve_o_grupo_internos(): void
    {
        $interno = $this->userWith('Consultant');
        $interno->forceFill(['name' => 'Interna Visível'])->save();

        foreach (['CEO', 'FinancialDirector'] as $role) {
            $this->actingAs($this->userWith($role))->get(route('payments.consultant'))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->has('resultados.groups.internos')
                    ->where('resultados.groups.internos', fn ($rows) => collect($rows)->pluck('id')->contains($interno->id)));
        }
    }

    /**
     * Escolha deliberada: o SuperAdmin e a Coordenação Administrativa abrem as
     * páginas (a lista de pessoas), mas os dados de salários e comissões por
     * trás continuam só do CEO e da Direção Financeira.
     */
    public function test_superadmin_e_coord_administrativa_abrem_as_paginas_mas_nao_os_dados(): void
    {
        $this->actingAs($this->userWith('CEO'))->getJson('/api/salaries')->assertOk();
        $this->actingAs($this->userWith('FinancialDirector'))->get(route('commissions.financial'))->assertOk();

        foreach (['SuperAdmin', 'AdministrativeCoordinator'] as $role) {
            $user = $this->userWith($role);
            $this->actingAs($user)->get(route('payments.internal'))->assertOk();
            $this->actingAs($user)->get(route('payments.consultant'))->assertOk();
            $this->actingAs($user)->getJson('/api/salaries')->assertForbidden();
            $this->assertNotSame(200, $this->actingAs($user)->get(route('commissions.financial'))->getStatusCode(), $role);
        }
    }

    public function test_a_audiencia_abre_as_duas_paginas(): void
    {
        foreach (self::AUDIENCE as $role) {
            $viewer = $this->userWith($role);
            foreach (self::PAGES as $route => $component) {
                $this->actingAs($viewer)->get(route($route))
                    ->assertOk()
                    ->assertInertia(fn (Assert $page) => $page->component($component));
            }
        }
    }

    public function test_os_outros_papeis_sao_recusados_nas_duas_paginas(): void
    {
        // Âncora: a mesma rota abre à Direção Financeira.
        $this->actingAs($this->userWith('FinancialDirector'))->get(route('payments.internal'))->assertOk();

        $others = Role::whereNotIn('name', self::AUDIENCE)->pluck('name');
        $this->assertGreaterThan(10, $others->count(), 'O RolesSeeder devia ter os papéis todos.');

        foreach ($others as $role) {
            $viewer = $this->userWith($role);
            foreach (array_keys(self::PAGES) as $route) {
                $response = $this->actingAs($viewer)->get(route($route));
                $this->assertNotSame(200, $response->getStatusCode(), "{$role} abriu {$route}.");
                // Inactive é terminado antes (EnsureUserIsActive); o 3D Designer
                // é recusado com 403 antes da rota (RestrictVisualDesigner); os
                // outros levam a recusa do `role:`.
                if ($role === \App\Support\VisualDesignerAccess::ROLE) {
                    $response->assertForbidden();
                } elseif ($role !== 'Inactive') {
                    $response->assertRedirect(route('homepage'));
                }
            }
        }
    }

    public function test_sem_cargo_e_recusado(): void
    {
        $this->actingAs($this->userWith('CEO'))->get(route('payments.consultant'))->assertOk();

        $viewer = $this->userWith(null);
        foreach (array_keys(self::PAGES) as $route) {
            $this->actingAs($viewer)->get(route($route))->assertRedirect(route('homepage'));
        }
    }

    public function test_sem_sessao_vai_para_o_login(): void
    {
        foreach (array_keys(self::PAGES) as $route) {
            $this->get(route($route))->assertRedirect(route('login'));
        }
    }

    /** Quem abriu a página antes do gate não a recebe no quadro de atalhos (90 dias de histórico). */
    public function test_o_quadro_de_atalhos_so_oferece_a_pagina_a_quem_a_abre(): void
    {
        $fd = $this->userWith('FinancialDirector');
        $coordinator = $this->userWith('Coordinator');
        foreach ([$fd, $coordinator] as $user) {
            DB::table('feature_visits')->insert([
                'user_id' => $user->id,
                'feature_key' => 'internal-payments',
                'day' => now()->subDays(3)->toDateString(),
                'visits' => 7,
            ]);
        }

        $this->assertContains('internal-payments', app(ShortcutService::class)->topKeys($fd->fresh()));
        $this->assertSame(1, DB::table('feature_visits')->where('user_id', $coordinator->id)->count());
        $this->assertNotContains('internal-payments', app(ShortcutService::class)->topKeys($coordinator->fresh()));
    }

    /** O cartão da página inicial e o atalho leem esta entrada (RouteRoleGate sobre o `role:`). */
    public function test_route_access_segue_a_rota(): void
    {
        $this->actingAs($this->userWith('FinancialDirector'))->get(route('homepage'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('routeAccess.paymentsInternal', true)
                ->where('routeAccess.paymentsConsultant', true));

        $this->actingAs($this->userWith('Consultant'))->get(route('homepage'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('routeAccess.paymentsInternal', false)
                ->where('routeAccess.paymentsConsultant', false));
    }
}

<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1406 — quem entra em /admin/definicoes-email (middleware EmailSettingsAccess):
 * CEO, SuperAdmin e MarketingDirector. Todos os outros papéis, incluindo a
 * Coordenadora Administrativa, são recusados (o middleware redireciona para a
 * página inicial com a mensagem de erro; não devolve 403) e não têm cartão na
 * página inicial.
 */
class EmailSettingsAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
    }

    private function userWithRole(string $role): User
    {
        Role::findOrCreate($role, 'web');

        return tap(User::factory()->create())->assignRole($role);
    }

    public function test_allowed_roles_reach_the_page(): void
    {
        foreach (['CEO', 'SuperAdmin', 'MarketingDirector'] as $role) {
            $this->actingAs($this->userWithRole($role))
                ->get(route('admin.email-settings.index'))
                ->assertOk();
        }
    }

    public function test_administrative_coordinator_is_refused_on_page_and_writes(): void
    {
        $u = $this->userWithRole('AdministrativeCoordinator');

        $this->actingAs($u)->get(route('admin.email-settings.index'))
            ->assertRedirect(route('homepage'))
            ->assertSessionHas('error');
        $this->actingAs($u)->post(route('admin.email-settings.bulk-update'), [])
            ->assertRedirect(route('homepage'));
    }

    public function test_other_roles_are_refused(): void
    {
        foreach (['Consultant', 'FinancialDirector', 'OperationsDirector', 'Coordinator'] as $role) {
            $this->actingAs($this->userWithRole($role))
                ->get(route('admin.email-settings.index'))
                ->assertRedirect(route('homepage'));
        }
    }

    public function test_administrative_coordinator_homepage_has_no_email_settings_card(): void
    {
        $this->assertStringNotContainsString(
            'EmailSettings',
            file_get_contents(base_path('resources/js/Components/Homepage/Responsibilities/AdministrativeCoordinatorResponsibilities.jsx'))
        );
        $this->assertStringNotContainsString(
            'email-settings',
            file_get_contents(base_path('resources/js/Pages/Homepage/AdministrativeCoordinator.jsx'))
        );
    }
}

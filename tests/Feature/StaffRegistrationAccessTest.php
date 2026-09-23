<?php

namespace Tests\Feature;

use App\Http\Controllers\StaffController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\StaffManagementAccess;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100308 — o «Registo interno» (Registos Internos → Criar user) abria a um
 * Diretor de Equipa (DE) e a um DDJ o formulário completo de criação de
 * utilizadores. Aqui mede-se, COM O PAPEL (não com o CEO), que:
 *  - a rota recusa (403) o GET do formulário e o POST de criação a DE e DDJ,
 *    e nenhum utilizador é criado;
 *  - o CEO continua a abrir e a criar (âncora positiva);
 *  - o prop partilhado que desenha o cartão e o botão «Criar user»
 *    (canRegisterStaff) diz «sim» exactamente aos papéis que a rota deixa
 *    passar — é a mesma fonte, não uma segunda lista.
 */
class StaffRegistrationAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (array_keys(StaffController::ROLE_RANKS) as $role) {
            Role::findOrCreate($role, 'web');
        }

        Mail::fake();
        Notification::fake();
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /** Um registo válido; o email termina num carácter que distingue os casos. */
    private function payload(string $roleName, string $email): array
    {
        return [
            'name' => 'Registo Teste LF-100308',
            'email' => $email,
            'role' => (string) Role::where('name', $roleName)->value('id'),
            'birth_date' => '1990-01-01',
            'iban' => 'PT50000201231234567890154',
            'taxpayer_number' => '123456789',
            'phone_number' => '912345678',
            'register_date' => now()->toDateString(),
        ];
    }

    public static function refusedRoles(): array
    {
        return [
            'Diretor de Equipa' => ['TeamDirector'],
            'DDJ' => ['JuniorDistrictDirector'],
        ];
    }

    // ── Âncora positiva: o CEO abre e cria ─────────────────────────────

    public function test_ceo_opens_the_registration_form(): void
    {
        $this->actingAs($this->userWithRole('CEO'))
            ->get(route('staff.create'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Staff/Create'));
    }

    public function test_ceo_registers_a_consultant(): void
    {
        $email = 'ceo-criou-consultor-1@invalid.example';

        $this->actingAs($this->userWithRole('CEO'))
            ->post(route('staff.store'), $this->payload('Consultant', $email))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('staff'));

        $created = User::where('email', $email)->first();
        $this->assertTrue($created?->hasRole('Consultant') === true, 'o CEO devia ter criado um Consultor');
    }

    // ── DE e DDJ: a rota recusa ────────────────────────────────────────

    #[DataProvider('refusedRoles')]
    public function test_role_cannot_open_the_registration_form(string $role): void
    {
        $this->actingAs($this->userWithRole($role))
            ->get(route('staff.create'))
            ->assertForbidden();
    }

    #[DataProvider('refusedRoles')]
    public function test_role_cannot_register_a_consultant(string $role): void
    {
        // Consultor: o papel que a hierarquia (ROLE_RANKS) LHES deixava criar.
        $email = strtolower($role).'-criou-consultor-2@invalid.example';
        $actor = $this->userWithRole($role);
        $before = User::count();

        $this->actingAs($actor)
            ->post(route('staff.store'), $this->payload('Consultant', $email))
            ->assertForbidden();

        $this->assertSame($before, User::count(), 'nenhum utilizador pode ter sido criado');
        $this->assertFalse(User::where('email', $email)->exists());
    }

    #[DataProvider('refusedRoles')]
    public function test_role_cannot_register_a_ceo(string $role): void
    {
        $email = strtolower($role).'-criou-ceo-3@invalid.example';

        $this->actingAs($this->userWithRole($role))
            ->post(route('staff.store'), $this->payload('CEO', $email))
            ->assertForbidden();

        $this->assertFalse(User::where('email', $email)->exists());
    }

    // ── Coerência: o cartão só é desenhado a quem a rota deixa passar ──

    private function sharedCanRegister(User $user): bool
    {
        $request = Request::create('/');
        $request->setLaravelSession($this->app['session.store']);
        $request->setUserResolver(fn () => $user);

        $props = app(HandleInertiaRequests::class)->share($request);
        $this->assertArrayHasKey('canRegisterStaff', $props);

        return $props['canRegisterStaff'];
    }

    public function test_shared_flag_matches_the_route_for_every_role(): void
    {
        $drawnFor = [];
        foreach (array_keys(StaffController::ROLE_RANKS) as $role) {
            $user = $this->userWithRole($role);
            $drawn = $this->sharedCanRegister($user);

            $status = $this->actingAs($user)->get(route('staff.create'))->getStatusCode();

            $this->assertSame(
                $drawn,
                $status === 200,
                "{$role}: cartão ".($drawn ? 'desenhado' : 'escondido')." mas GET /equipa/criar = {$status}"
            );

            if ($drawn) {
                $drawnFor[] = $role;
            }
        }

        // Âncora: a comparação acima não pode passar por «ninguém vê nada».
        $this->assertContains('CEO', $drawnFor);
        $this->assertNotContains('TeamDirector', $drawnFor);
        $this->assertNotContains('JuniorDistrictDirector', $drawnFor);
    }

    public function test_a_second_role_does_not_lock_out_a_ceo(): void
    {
        // União de papéis (hasAnyRole), nunca o primeiro nome.
        $user = $this->userWithRole('TeamDirector');
        $user->assignRole('CEO');

        $this->assertTrue($this->sharedCanRegister($user));
        $this->actingAs($user)->get(route('staff.create'))->assertOk();
    }

    public function test_access_is_the_union_even_when_the_first_role_cannot_register(): void
    {
        // O caso DE+CEO acima passa também com `getRoleNames()->first()`,
        // porque o CEO vem primeiro na ordem das ids. Aqui o PRIMEIRO papel
        // (Diretor de Marketing) não regista e o segundo (Coordenadora
        // Administrativa) regista: só a união de papéis deixa passar.
        $user = $this->userWithRole('MarketingDirector');
        $user->assignRole('AdministrativeCoordinator');
        $user->refresh();

        // Pré-condição: sem ela o teste não distingue união de «primeiro papel».
        $this->assertSame('MarketingDirector', $user->getRoleNames()->first());
        $this->assertNotContains('MarketingDirector', StaffManagementAccess::REGISTER_ROLES);

        $this->assertTrue($this->sharedCanRegister($user));
        $this->actingAs($user)->get(route('staff.create'))->assertOk();
    }

    // ── A edição que fica a DE/DDJ não promove acima do próprio papel ──

    public function test_ddj_changes_a_subordinate_only_to_a_role_below_its_own(): void
    {
        $ddj = $this->userWithRole('JuniorDistrictDirector');
        $roleId = fn (string $name) => (string) Role::where('name', $name)->value('id');

        // Âncora: abaixo do DDJ (Diretor de Equipa) passa.
        $promoted = User::factory()->create(['supervisor_id' => $ddj->id]);
        $promoted->assignRole('Consultant');
        $this->actingAs($ddj)
            ->put(route('staff.update', $promoted->id), ['role' => $roleId('TeamDirector')])
            ->assertSessionHasNoErrors();
        $this->assertSame(['TeamDirector'], $promoted->fresh()->getRoleNames()->all());

        // O próprio papel e acima: recusado, o subordinado fica Consultor.
        foreach (['JuniorDistrictDirector', 'Coordinator', 'CEO'] as $target) {
            $sub = User::factory()->create(['supervisor_id' => $ddj->id]);
            $sub->assignRole('Consultant');

            $this->actingAs($ddj)
                ->put(route('staff.update', $sub->id), ['role' => $roleId($target)])
                ->assertSessionHasErrors('role');
            $this->assertSame(['Consultant'], $sub->fresh()->getRoleNames()->all(), "DDJ promoveu um subordinado a {$target}");
        }
    }

    public function test_registration_roles_exclude_team_and_district_directors(): void
    {
        $this->assertContains('CEO', StaffManagementAccess::REGISTER_ROLES);
        $this->assertNotContains('TeamDirector', StaffManagementAccess::REGISTER_ROLES);
        $this->assertNotContains('JuniorDistrictDirector', StaffManagementAccess::REGISTER_ROLES);
    }
}

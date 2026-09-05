<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100158 — privilege escalation through POST /registar.
 *
 * The GET form was gated to SuperAdmin in the controller, but the POST that actually
 * creates the user carried no guard at all: it sat in a bare `Route::middleware('auth')`
 * group and RegisteredUserController::store() had no authorization check. Any authenticated
 * user — a Trainee, a Consultant — could POST to /registar with role=SuperAdmin and mint
 * themselves a fully privileged account.
 *
 * The load-bearing assertion in every refusal case below is the user COUNT: a non-200 status
 * alone would not prove the account was not created.
 */
class RegisterPrivilegeEscalationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['SuperAdmin', 'Trainee', 'Consultant', 'TeamDirector', 'CEO'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /**
     * A valid payload for the registration form. Defaults to asking for SuperAdmin,
     * which is the escalation we care about.
     */
    private function payload(string $role = 'SuperAdmin', string $email = 'escalado@example.com'): array
    {
        return [
            'name' => 'Conta Escalada',
            'email' => $email,
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
            'role' => $role,
            'register_date' => '2026-01-01',
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unauthorisedRoles(): array
    {
        return [
            'Trainee' => ['Trainee'],
            'Consultant' => ['Consultant'],
            'TeamDirector (mid-tier)' => ['TeamDirector'],
        ];
    }

    /**
     * The core of LF-100158: an ordinary authenticated user must not be able to create a
     * SuperAdmin through POST /registar — and, crucially, no user may be created at all.
     *
     * @dataProvider unauthorisedRoles
     */
    public function test_unauthorised_user_cannot_create_a_superadmin_via_post_registar(string $role): void
    {
        $attacker = $this->makeUser($role);

        $countBefore = User::count();

        $response = $this->actingAs($attacker)->post('/registar', $this->payload('SuperAdmin'));

        // Refused: RoleMiddleware bounces web requests to the homepage with an error.
        $response->assertRedirect(route('homepage'));

        // The assertion that actually matters — nothing was created.
        $this->assertSame($countBefore, User::count(), 'POST /registar must not create a user for an unauthorised caller.');
        $this->assertDatabaseMissing('users', ['email' => 'escalado@example.com']);

        // And nobody gained the SuperAdmin role.
        $this->assertSame(0, User::role('SuperAdmin')->count(), 'No SuperAdmin may exist as a result of this request.');
    }

    /**
     * The same caller must not be able to grant themselves a lesser-but-still-privileged
     * role either — the route is closed outright, not merely filtered on the SuperAdmin value.
     *
     * @dataProvider unauthorisedRoles
     */
    public function test_unauthorised_user_cannot_create_any_user_via_post_registar(string $role): void
    {
        $attacker = $this->makeUser($role);

        $countBefore = User::count();

        $response = $this->actingAs($attacker)->post('/registar', $this->payload('CEO', 'novo.ceo@example.com'));

        $response->assertRedirect(route('homepage'));
        $this->assertSame($countBefore, User::count());
        $this->assertDatabaseMissing('users', ['email' => 'novo.ceo@example.com']);
    }

    /**
     * A guest must not reach the route at all.
     */
    public function test_guest_cannot_post_to_registar(): void
    {
        $countBefore = User::count();

        $response = $this->post('/registar', $this->payload());

        $response->assertRedirect(route('login'));
        $this->assertSame($countBefore, User::count());
    }

    /**
     * The authorised creator still works — the fix must not break the legitimate flow.
     */
    public function test_superadmin_can_still_create_a_user_and_the_role_is_assigned(): void
    {
        $admin = $this->makeUser('SuperAdmin');

        $countBefore = User::count();

        $this->actingAs($admin)->post('/registar', $this->payload('Consultant', 'novo.consultor@example.com'));

        $this->assertSame($countBefore + 1, User::count());

        $created = User::where('email', 'novo.consultor@example.com')->first();
        $this->assertNotNull($created, 'SuperAdmin must still be able to create users.');
        $this->assertTrue($created->hasRole('Consultant'), 'The requested role must be assigned.');
    }

    /**
     * A SuperAdmin may still mint another SuperAdmin — this is the route's reason to exist
     * and the only path in the product that can do it (StaffController's REGISTRABLE_ROLE_NAMES
     * deliberately excludes SuperAdmin). Documents current intended behaviour.
     */
    public function test_superadmin_can_still_create_another_superadmin(): void
    {
        $admin = $this->makeUser('SuperAdmin');

        $this->actingAs($admin)->post('/registar', $this->payload('SuperAdmin', 'outro.admin@example.com'));

        $created = User::where('email', 'outro.admin@example.com')->first();
        $this->assertNotNull($created);
        $this->assertTrue($created->hasRole('SuperAdmin'));
    }

    /**
     * The GET form stays gated exactly as before.
     */
    public function test_get_registar_remains_gated_for_unauthorised_users(): void
    {
        $trainee = $this->makeUser('Trainee');

        $this->actingAs($trainee)->get('/registar')->assertRedirect(route('homepage'));
    }

    public function test_get_registar_is_reachable_by_superadmin(): void
    {
        $admin = $this->makeUser('SuperAdmin');

        $this->actingAs($admin)->get('/registar')->assertOk();
    }

    /**
     * A SuperAdmin who also holds another role must NOT be refused. The old guard used
     * getRoleNames()->first(), which collapses a multi-role user to whichever role the
     * relation returns first — so a SuperAdmin who also held e.g. CEO could be locked out
     * of the route depending on role ordering (LF-100140).
     */
    public function test_multi_role_superadmin_is_not_wrongly_refused(): void
    {
        $user = User::factory()->create();
        // Assign the non-SuperAdmin role FIRST so it is the one a ->first() would return.
        $user->assignRole('CEO');
        $user->assignRole('SuperAdmin');

        $this->actingAs($user)->get('/registar')->assertOk();

        $this->actingAs($user)->post('/registar', $this->payload('Consultant', 'multi@example.com'));
        $this->assertDatabaseHas('users', ['email' => 'multi@example.com']);
    }

    /**
     * The role field is now genuinely validated against the role list. The original code read
     * `'role' => 'required', Rule::in($roles_names)` — a stray comma that put the Rule::in
     * under numeric key 0, validating a field that does not exist, so any string passed.
     */
    public function test_unknown_role_is_rejected_by_validation(): void
    {
        $admin = $this->makeUser('SuperAdmin');

        $countBefore = User::count();

        $response = $this->actingAs($admin)
            ->from('/registar')
            ->post('/registar', $this->payload('NaoExiste', 'invalido@example.com'));

        $response->assertSessionHasErrors('role');
        $this->assertSame($countBefore, User::count());
        $this->assertDatabaseMissing('users', ['email' => 'invalido@example.com']);
    }
}

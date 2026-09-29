<?php

namespace Tests\Feature;

use App\Http\Controllers\StaffController;
use App\Models\RoleHistory;
use App\Models\Supervision;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-336 — when a DE/DDJ/Coordenador is demoted to a role that cannot hold a
 * team, they must automatically stop being the hierarchical superior of their
 * team, including in the internal supervision records (registos internos).
 *
 * Exercises the central role-change choke point (StaffController::applyRoleChange)
 * directly, so the assertion is on the observable DB state after a demotion.
 */
class DemotionUnlinksSupervisorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator', 'FinancialDirector', 'Inactive', 'Consultant'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }

        // applyRoleChange records who made the change (Auth::id()) and sends the
        // role-changed notification, so act as a CEO.
        $this->actingAs($this->makeUser('CEO'));
    }

    private function makeUser(string $role, array $attrs = []): User
    {
        $user = User::factory()->create($attrs);
        $user->assignRole($role);

        return $user;
    }

    private function applyRoleChange(User $user, string $newRole): void
    {
        $method = new ReflectionMethod(StaffController::class, 'applyRoleChange');
        $method->setAccessible(true);
        $method->invoke(app(StaffController::class), $user, $newRole);
    }

    public function test_demoting_a_team_director_unlinks_their_whole_team(): void
    {
        $miguel = $this->makeUser('TeamDirector');
        $arlindo = $this->makeUser('Consultant', ['supervisor_id' => $miguel->id]);
        $other = $this->makeUser('Consultant', ['supervisor_id' => $miguel->id]);

        // Open internal supervision record (registo interno) for Arlindo.
        $supervision = Supervision::create([
            'user_id' => $arlindo->id,
            'supervisor_id' => $miguel->id,
            'start_date' => now()->subMonths(2),
            'end_date' => null,
        ]);

        $this->applyRoleChange($miguel, 'Consultant');

        // Both subordinates unlinked...
        $this->assertNull($arlindo->fresh()->supervisor_id);
        $this->assertNull($other->fresh()->supervisor_id);

        // ...and the open supervision record is closed, no manual fix needed.
        $this->assertNotNull($supervision->fresh()->end_date);
    }

    public function test_demoting_a_coordinator_unlinks_their_team(): void
    {
        $coord = $this->makeUser('Coordinator');
        $sub = $this->makeUser('TeamDirector', ['supervisor_id' => $coord->id]);

        $this->applyRoleChange($coord, 'Consultant');

        $this->assertNull($sub->fresh()->supervisor_id);
    }

    public function test_promotion_between_supervisory_roles_keeps_the_team(): void
    {
        $miguel = $this->makeUser('TeamDirector');
        $arlindo = $this->makeUser('Consultant', ['supervisor_id' => $miguel->id]);

        $supervision = Supervision::create([
            'user_id' => $arlindo->id,
            'supervisor_id' => $miguel->id,
            'start_date' => now()->subMonths(2),
            'end_date' => null,
        ]);

        // TeamDirector -> JuniorDistrictDirector is still a supervisory role.
        $this->applyRoleChange($miguel, 'JuniorDistrictDirector');

        $this->assertSame($miguel->id, $arlindo->fresh()->supervisor_id);
        $this->assertNull($supervision->fresh()->end_date);
    }

    /**
     * Regression guard for the Luís Bicho case: a PROMOTION into a director role
     * that is absent from SUPERVISOR_CAPABLE_ROLES (FinancialDirector) but OUTRANKS
     * a Coordinator must NOT wipe the team. The rank gate is what protects this.
     */
    public function test_promoting_a_coordinator_into_a_director_keeps_the_team(): void
    {
        $bicho = $this->makeUser('Coordinator');
        $sub = $this->makeUser('TeamDirector', ['supervisor_id' => $bicho->id]);

        $this->applyRoleChange($bicho, 'FinancialDirector');

        $this->assertSame($bicho->id, $sub->fresh()->supervisor_id);
    }

    /**
     * The archive() action is the most common real "no longer a leader" event and
     * must run the detach hook. Exercised over the real HTTP route (not the private
     * method) so a future inline syncRoles() regression is caught.
     */
    public function test_archiving_a_team_director_detaches_their_team_over_http(): void
    {
        $ceo = $this->makeUser('CEO');
        $miguel = $this->makeUser('TeamDirector');
        $arlindo = $this->makeUser('Consultant', ['supervisor_id' => $miguel->id]);

        $supervision = Supervision::create([
            'user_id' => $arlindo->id,
            'supervisor_id' => $miguel->id,
            'start_date' => now()->subMonths(2),
            'end_date' => null,
        ]);

        $this->actingAs($ceo)
            ->post(route('staff.archive', $miguel->id))
            ->assertRedirect();

        $this->assertTrue($miguel->fresh()->hasRole('Inactive'));
        $this->assertNull($arlindo->fresh()->supervisor_id);
        $this->assertNotNull($supervision->fresh()->end_date);
    }

    /**
     * O formulário completo «Atualizar Utilizador» (update()) é o outro caminho que
     * declara a intenção de mudar o cargo. Até aqui só o archive() era exercido por
     * HTTP: repor ali um syncRoles() solto deixava a suite verde e a equipa ficava
     * ligada a um Consultor (e sem histórico de cargo nem email).
     */
    public function test_demoting_a_team_director_on_the_full_form_detaches_their_team_over_http(): void
    {
        $ceo = $this->makeUser('CEO');
        $miguel = $this->makeUser('TeamDirector');
        $arlindo = $this->makeUser('Consultant', ['supervisor_id' => $miguel->id]);

        $supervision = Supervision::create([
            'user_id' => $arlindo->id,
            'supervisor_id' => $miguel->id,
            'start_date' => now()->subMonths(2),
            'end_date' => null,
        ]);

        $this->actingAs($ceo)
            ->put("/equipa/{$miguel->id}", [
                'email' => $miguel->email,
                'role' => (string) Role::where('name', 'Consultant')->value('id'),
                'birth_date' => '1990-01-01',
                'register_date' => '2020-01-01',
                'iban' => 'PT50000000000000000000000',
                'taxpayer_number' => '123456789',
                'phone_number' => '912345678',
            ])
            ->assertSessionHasNoErrors();

        // Âncora positiva: o cargo mudou mesmo por este caminho, com histórico.
        $this->assertTrue($miguel->fresh()->hasRole('Consultant'));
        $this->assertTrue(
            RoleHistory::where('user_id', $miguel->id)
                ->where('role_name', 'Consultant')
                ->whereNull('end_date')
                ->exists()
        );
        $this->assertNull($arlindo->fresh()->supervisor_id);
        $this->assertNotNull($supervision->fresh()->end_date);
    }

    /**
     * The role-history screens are archival bookkeeping, not a decision to dissolve a
     * team. Recording "was a Consultant since <date>" with no end date makes that entry
     * current and syncs the live role down — but it must NOT detach the team, because
     * correcting the row afterwards ranks as a promotion and re-links nobody, so the
     * structure would be gone for good over a typo.
     */
    public function test_recording_role_history_does_not_dissolve_the_team(): void
    {
        $ceo = $this->makeUser('CEO');
        $miguel = $this->makeUser('TeamDirector');
        $arlindo = $this->makeUser('Consultant', ['supervisor_id' => $miguel->id]);

        $supervision = Supervision::create([
            'user_id' => $arlindo->id,
            'supervisor_id' => $miguel->id,
            'start_date' => now()->subMonths(2),
            'end_date' => null,
        ]);

        RoleHistory::create([
            'user_id' => $miguel->id,
            'role_name' => 'TeamDirector',
            'start_date' => now()->subYear()->format('Y-m-d'),
            'end_date' => null,
            'changed_by_user_id' => $ceo->id,
        ]);

        // An administrative user documents a past Consultant spell, open-ended.
        $this->actingAs($ceo)
            ->post(route('staff.role-history.store', $miguel->id), [
                'role_name' => 'Consultant',
                'start_date' => now()->subMonths(6)->format('Y-m-d'),
                'end_date' => null,
            ])
            ->assertRedirect();

        // The live role follows the history — that part is intended...
        $this->assertTrue($miguel->fresh()->hasRole('Consultant'));

        // ...but the team survives, so the mis-entry stays reversible.
        $this->assertSame($miguel->id, $arlindo->fresh()->supervisor_id);
        $this->assertNull($supervision->fresh()->end_date);
    }
}

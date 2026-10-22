<?php

namespace Tests\Feature;

use App\Http\Controllers\StaffController;
use App\Models\RoleHistory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1506 (ticket TK-6, André 22/10) — o Coordenador Nacional muda o cargo
 * (promove / despromove) das pessoas da SUA rede, como a Coordenadora
 * Administrativa faz hoje, e só aí:
 *  - dentro da subárvore de supervisor_id (todos os níveis): muda, com linha
 *    no histórico de cargos;
 *  - fora da subárvore: 403 e nada muda;
 *  - nunca para um cargo do nível dele ou acima;
 *  - nunca a si próprio;
 *  - o campo do cargo na ficha (canEditRole) aparece exatamente quando o
 *    servidor deixa gravar.
 *
 * Estrutura:  NC ─ DDJ ─ DE ─ Consultor (dentro, 3 níveis abaixo)
 *             DE fora ─ Consultor fora
 */
class NationalCoordinatorRoleChangeTest extends TestCase
{
    use RefreshDatabase;

    private User $nc;
    private User $ddj;
    private User $de;
    private User $inside;
    private User $otherDe;
    private User $outside;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (array_keys(StaffController::ROLE_RANKS) as $role) {
            Role::findOrCreate($role, 'web');
        }

        Mail::fake();
        Notification::fake();

        $this->nc = $this->person('NationalCoordinator');
        $this->ddj = $this->person('JuniorDistrictDirector', $this->nc);
        $this->de = $this->person('TeamDirector', $this->ddj);
        $this->inside = $this->person('Consultant', $this->de);
        $this->otherDe = $this->person('TeamDirector');
        $this->outside = $this->person('Consultant', $this->otherDe);
    }

    private function person(string $role, ?User $supervisor = null): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->forceFill(['supervisor_id' => $supervisor?->id])->save();
        $user->assignRole($role);

        return $user->fresh();
    }

    private function roleId(string $name): string
    {
        return (string) Role::where('name', $name)->value('id');
    }

    private function changeRole(User $actor, User $target, string $newRole)
    {
        return $this->actingAs($actor)
            ->from(route('staff.edit', $target->id))
            ->patch(route('staff.update', $target->id), [
                'role' => $this->roleId($newRole),
                'agent_code' => $target->agent_code,
            ]);
    }

    private function canEditRoleOnTheForm(User $actor, User $target): bool
    {
        $value = null;
        $this->actingAs($actor)->get(route('staff.edit', $target->id))
            ->assertOk()
            ->assertInertia(function ($page) use (&$value) {
                $value = $page->toArray()['props']['canEditRole'];
            });

        return $value;
    }

    private function roleOf(User $user): string
    {
        return $user->fresh()->getRoleNames()->first();
    }

    public function test_promotes_someone_three_levels_down_and_writes_the_history(): void
    {
        $this->changeRole($this->nc, $this->inside, 'TeamDirector')
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('TeamDirector', $this->roleOf($this->inside));
        $this->assertSame(1, RoleHistory::where([
            'user_id' => $this->inside->id,
            'role_name' => 'TeamDirector',
            'end_date' => null,
            'changed_by_user_id' => $this->nc->id,
        ])->count());
    }

    public function test_demotes_a_direct_report(): void
    {
        $this->changeRole($this->nc, $this->ddj, 'Consultant')->assertSessionHasNoErrors();

        $this->assertSame('Consultant', $this->roleOf($this->ddj));
        $this->assertSame(1, RoleHistory::where('user_id', $this->ddj->id)->where('role_name', 'Consultant')->count());
    }

    public function test_outside_the_network_is_403_and_nothing_changes(): void
    {
        $this->changeRole($this->nc, $this->outside, 'TeamDirector')->assertForbidden();
        $this->changeRole($this->nc, $this->otherDe, 'Consultant')->assertForbidden();

        $this->assertSame('Consultant', $this->roleOf($this->outside));
        $this->assertSame('TeamDirector', $this->roleOf($this->otherDe));
        $this->assertSame(0, RoleHistory::whereIn('user_id', [$this->outside->id, $this->otherDe->id])->count());

        // O histórico de cargos segue a mesma regra.
        $this->actingAs($this->nc)->post(route('staff.role-history.store', $this->outside->id), [
            'role_name' => 'TeamDirector', 'start_date' => now()->toDateString(),
        ])->assertForbidden();
    }

    public function test_never_to_a_role_at_or_above_their_own(): void
    {
        foreach (['NationalCoordinator', 'AdministrativeCoordinator', 'CEO', 'FinancialDirector'] as $role) {
            $this->changeRole($this->nc, $this->inside, $role)->assertSessionHasErrors('role');
            $this->assertSame('Consultant', $this->roleOf($this->inside), "passou a {$role}");
        }
        $this->assertSame(0, RoleHistory::where('user_id', $this->inside->id)->count());

        // Âncora: um cargo abaixo do dele passa.
        $this->changeRole($this->nc, $this->inside, 'Coordinator')->assertSessionHasNoErrors();
        $this->assertSame('Coordinator', $this->roleOf($this->inside));
    }

    public function test_cannot_change_their_own_role(): void
    {
        $this->changeRole($this->nc, $this->nc, 'Coordinator')->assertForbidden();
        $this->assertSame('NationalCoordinator', $this->roleOf($this->nc));
        $this->assertFalse($this->canEditRoleOnTheForm($this->nc, $this->nc));
    }

    public function test_a_peer_in_the_subtree_is_out_of_reach(): void
    {
        // Outro Nacional pendurado debaixo deste: mesmo nível, não se mexe.
        $peer = $this->person('NationalCoordinator', $this->nc);

        $this->changeRole($this->nc, $peer, 'Consultant')->assertForbidden();
        $this->assertSame('NationalCoordinator', $this->roleOf($peer));
        $this->assertFalse($this->canEditRoleOnTheForm($this->nc, $peer));
    }

    public function test_saving_the_agent_code_outside_the_network_still_works(): void
    {
        // O formulário reenvia o cargo atual: isso não é mudar de cargo.
        $this->actingAs($this->nc)
            ->from(route('staff.edit', $this->outside->id))
            ->patch(route('staff.update', $this->outside->id), [
                'role' => $this->roleId('Consultant'),
                'agent_code' => 'AG-1506',
            ])->assertSessionHasNoErrors();

        $this->assertSame('AG-1506', $this->outside->fresh()->agent_code);
        $this->assertSame('Consultant', $this->roleOf($this->outside));
    }

    /** O campo aparece exatamente quando o servidor deixa gravar. */
    public function test_the_role_field_shows_exactly_when_the_server_allows_the_change(): void
    {
        $cases = [
            'ddj' => true, 'de' => true, 'inside' => true,
            'outside' => false, 'otherDe' => false, 'nc' => false,
        ];

        foreach ($cases as $who => $expected) {
            $target = $this->{$who};
            $this->assertSame($expected, $this->canEditRoleOnTheForm($this->nc, $target), "campo para {$who}");

            $before = $this->roleOf($target);
            // Promoções para cargos que chefiam equipa: uma despromoção (LF-336)
            // desligaria a equipa e mudaria a rede a meio do percurso.
            $newRole = ['Consultant' => 'TeamDirector', 'TeamDirector' => 'JuniorDistrictDirector',
                'JuniorDistrictDirector' => 'Coordinator', 'NationalCoordinator' => 'Coordinator'][$before];
            $status = $this->changeRole($this->nc, $target, $newRole)->status();
            $changed = $this->roleOf($target) !== $before;

            $this->assertSame($expected, $changed, "{$who}: campo ".($expected ? 'mostrado' : 'escondido')." mas gravar deu {$status}");
        }
    }

    public function test_the_administrative_coordinator_is_unchanged(): void
    {
        // Âncora do comportamento anterior: a Coordenadora Administrativa muda
        // cargos abaixo dela, sem limite de rede.
        $admin = $this->person('AdministrativeCoordinator');

        $this->assertTrue($this->canEditRoleOnTheForm($admin, $this->outside));
        $this->changeRole($admin, $this->outside, 'TeamDirector')->assertSessionHasNoErrors();
        $this->assertSame('TeamDirector', $this->roleOf($this->outside));
    }
}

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
 * Revisão adversarial (2ba4fcad9):
 *  - a «rede» é um limite: o organograma não deixa o Nacional puxar para a
 *    sua subárvore quem está noutra (MED-1);
 *  - não arquiva nem desarquiva (Inactive) pelo campo do cargo (MED-2);
 *  - não escreve o histórico de cargos à mão (MED-3);
 *  - getAllSubordinates acaba num ciclo de supervisor_id (LOW).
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

        // Consultor primeiro: num utilizador [Consultor + outro] o Consultor
        // fica com o id de papel mais baixo, e getRoleNames()->first() vê só
        // o Consultor (revisão 2: o nível tem de ser o do cargo mais alto).
        Role::findOrCreate('Consultant', 'web');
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

    // LF-100652 — trocar o cargo de um Formando com contrato em curso converteria-o
    // sem a conferência dos ficheiros; sem contrato o caminho antigo mantém-se.
    public function test_role_change_of_a_trainee_with_a_pending_contract_is_refused(): void
    {
        Role::findOrCreate('Trainee', 'web');
        $user = $this->person('Trainee', $this->de);
        $trainee = \App\Models\AcademyTrainee::ensureRecordFor($user);
        \App\Models\AcademyConsultantContract::create([
            'trainee_id' => $trainee->id,
            'status' => 'submitted',
            'signed_contract_path' => 'academy/contracts/x/a.pdf',
            'id_document_path' => 'academy/contracts/x/b.png',
            'submitted_at' => now(),
        ]);

        $this->changeRole($this->nc, $user, 'Consultant')
            ->assertSessionHasErrors('role_change');

        $this->assertSame('Trainee', $this->roleOf($user));
        $this->assertNotSame('completed', $trainee->fresh()->status);
    }

    // LF-100652 (revisão do Vitor, 06/11) — o Histórico de Cargos também dá o
    // cargo: uma linha aberta de Consultor com o contrato só gerado não passa,
    // nem ao acrescentar nem ao editar a linha atual.
    public function test_role_history_cannot_promote_a_trainee_with_a_pending_contract(): void
    {
        Role::findOrCreate('Trainee', 'web');
        $user = $this->person('Trainee', $this->de);
        $trainee = \App\Models\AcademyTrainee::ensureRecordFor($user);
        \App\Models\AcademyConsultantContract::create([
            'trainee_id' => $trainee->id,
            'status' => 'generated',
            'contract_path' => 'academy/contracts/x/minuta.pdf',
            'generated_at' => now(),
        ]);
        $open = RoleHistory::create([
            'user_id' => $user->id, 'role_name' => 'Trainee',
            'start_date' => now()->subMonth()->toDateString(), 'end_date' => null,
        ]);
        $admin = $this->person('AdministrativeCoordinator');

        // role_history é MyISAM em dev/prod: a transação não desfaz. A recusa
        // tem de vir ANTES de qualquer escrita, o que se vê nas queries (aqui,
        // em InnoDB, o rollback esconderia uma escrita feita e depois recusada).
        $writes = [];
        \Illuminate\Support\Facades\DB::listen(function ($q) use (&$writes) {
            if (preg_match('/^\s*(insert\s+into|update|delete\s+from)\s+`?role_history`?/i', $q->sql)) {
                $writes[] = $q->sql;
            }
        });

        $this->actingAs($admin)->from(route('staff.edit', $user->id))
            ->post(route('staff.role-history.store', $user->id), [
                'role_name' => 'Consultant', 'start_date' => now()->toDateString(),
            ])->assertSessionHasErrors('role_change');
        $this->actingAs($admin)->from(route('staff.edit', $user->id))
            ->put(route('staff.role-history.update', [$user->id, $open->id]), [
                'role_name' => 'Consultant', 'start_date' => now()->subMonth()->toDateString(),
            ])->assertSessionHasErrors('role_change');
        $this->assertSame([], $writes, 'Uma recusa não escreve no role_history');

        $this->assertSame('Trainee', $this->roleOf($user));
        $this->assertSame(1, RoleHistory::where('user_id', $user->id)->count());
        $this->assertSame('Trainee', $open->fresh()->role_name);
        $this->assertNull($open->fresh()->end_date);

        // Uma linha FECHADA de Consultor é arquivo, não dá o cargo: continua a passar.
        $this->actingAs($admin)->from(route('staff.edit', $user->id))
            ->post(route('staff.role-history.store', $user->id), [
                'role_name' => 'Consultant',
                'start_date' => now()->subYears(2)->toDateString(), 'end_date' => now()->subYear()->toDateString(),
            ])->assertSessionHasNoErrors();
        $this->assertSame('Trainee', $this->roleOf($user));
    }

    // LF-100652 (revisão 3) — o desvio por Inativo: um ex-formando arquivado
    // com o contrato por validar não passa a Consultor pelo histórico nem pela ficha.
    public function test_inactive_ex_trainee_with_a_pending_contract_cannot_become_consultant(): void
    {
        Role::findOrCreate('Trainee', 'web');
        Role::findOrCreate('Inactive', 'web');
        $user = $this->person('Inactive', $this->de);
        $trainee = \App\Models\AcademyTrainee::ensureRecordFor($user);
        $trainee->update(['status' => 'in_training']);
        \App\Models\AcademyConsultantContract::create([
            'trainee_id' => $trainee->id, 'status' => 'generated',
            'contract_path' => 'academy/contracts/x/minuta.pdf', 'generated_at' => now(),
        ]);
        $admin = $this->person('AdministrativeCoordinator');

        $this->actingAs($admin)->from(route('staff.edit', $user->id))
            ->post(route('staff.role-history.store', $user->id), [
                'role_name' => 'Consultant', 'start_date' => now()->toDateString(),
            ])->assertSessionHasErrors('role_change');

        $this->assertSame('Inactive', $this->roleOf($user));
        $this->assertSame(0, RoleHistory::where('user_id', $user->id)->where('role_name', 'Consultant')->count());
    }

    // LF-100652 (revisão 3) — formando já concluído (convertido à mão antes
    // deste bloqueio) com um contrato antigo por validar: não fica preso.
    public function test_completed_trainee_with_an_old_contract_can_become_consultant_again(): void
    {
        Role::findOrCreate('Trainee', 'web');
        Role::findOrCreate('Inactive', 'web');
        $user = $this->person('Inactive', $this->de);
        $trainee = \App\Models\AcademyTrainee::ensureRecordFor($user);
        $trainee->update(['status' => 'completed']);
        \App\Models\AcademyConsultantContract::create([
            'trainee_id' => $trainee->id, 'status' => 'rejected',
            'contract_path' => 'academy/contracts/x/minuta.pdf', 'generated_at' => now(),
        ]);
        $admin = $this->person('AdministrativeCoordinator');

        $this->actingAs($admin)->post(route('staff.role-history.store', $user->id), [
            'role_name' => 'Consultant', 'start_date' => now()->toDateString(),
        ])->assertSessionHasNoErrors();

        $this->assertSame('Consultant', $this->roleOf($user));
    }

    public function test_role_history_still_promotes_a_trainee_without_a_contract(): void
    {
        Role::findOrCreate('Trainee', 'web');
        $user = $this->person('Trainee', $this->de);
        \App\Models\AcademyTrainee::ensureRecordFor($user);
        $admin = $this->person('AdministrativeCoordinator');

        $this->actingAs($admin)->post(route('staff.role-history.store', $user->id), [
            'role_name' => 'Consultant', 'start_date' => now()->toDateString(),
        ])->assertSessionHasNoErrors();

        $this->assertSame('Consultant', $this->roleOf($user));
    }

    public function test_role_change_of_a_trainee_without_a_contract_still_converts(): void
    {
        Role::findOrCreate('Trainee', 'web');
        $user = $this->person('Trainee', $this->de);
        \App\Models\AcademyTrainee::ensureRecordFor($user);

        $this->changeRole($this->nc, $user, 'Consultant')->assertSessionHasNoErrors();

        $this->assertSame('Consultant', $this->roleOf($user));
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

    // ── MED-3: histórico de cargos ─────────────────────────────────────

    public function test_role_history_routes_stay_closed_even_inside_the_network(): void
    {
        $row = RoleHistory::create([
            // Uma linha fechada: a atual nunca se apaga, nem pela Administrativa.
            'user_id' => $this->inside->id, 'role_name' => 'Trainee',
            'start_date' => now()->subYears(2)->toDateString(), 'end_date' => now()->subYear()->toDateString(),
        ]);
        $before = RoleHistory::where('user_id', $this->inside->id)->get()->toArray();

        $this->actingAs($this->nc)->post(route('staff.role-history.store', $this->inside->id), [
            'role_name' => 'TeamDirector', 'start_date' => now()->subYears(2)->toDateString(),
        ])->assertForbidden();
        $this->actingAs($this->nc)->put(route('staff.role-history.update', [$this->inside->id, $row->id]), [
            'role_name' => 'TeamDirector', 'start_date' => now()->subYears(2)->toDateString(),
        ])->assertForbidden();
        $this->actingAs($this->nc)->delete(route('staff.role-history.destroy', [$this->inside->id, $row->id]))
            ->assertForbidden();

        $this->assertSame($before, RoleHistory::where('user_id', $this->inside->id)->get()->toArray());

        // A página diz o mesmo: o campo do cargo sim, o histórico não.
        $this->actingAs($this->nc)->get(route('staff.edit', $this->inside->id))
            ->assertInertia(fn ($page) => $page->where('canEditRole', true)->where('canManageRoleHistory', false));

        // Âncora: a Coordenadora Administrativa continua a gerir o histórico.
        $admin = $this->person('AdministrativeCoordinator');
        $this->actingAs($admin)->get(route('staff.edit', $this->inside->id))
            ->assertInertia(fn ($page) => $page->where('canManageRoleHistory', true));
        $this->actingAs($admin)->delete(route('staff.role-history.destroy', [$this->inside->id, $row->id]))
            ->assertRedirect();
        $this->assertNull(RoleHistory::find($row->id));
    }

    // ── MED-2: Inativo ─────────────────────────────────────────────────

    public function test_cannot_archive_or_unarchive_through_the_role_field(): void
    {
        $this->changeRole($this->nc, $this->inside, 'Inactive')->assertSessionHasErrors('role');
        $this->assertSame('Consultant', $this->roleOf($this->inside));

        $this->actingAs($this->nc)->get(route('staff.edit', $this->inside->id))
            ->assertInertia(fn ($page) => $page->where('allowedRoleNames', fn ($names) => !collect($names)->contains('Inactive')
                && collect($names)->contains('Consultant')));

        $archived = $this->person('Inactive', $this->de);
        $this->assertFalse($this->canEditRoleOnTheForm($this->nc, $archived));
        $this->changeRole($this->nc, $archived, 'Consultant')->assertForbidden();
        $this->assertSame('Inactive', $this->roleOf($archived));
        $this->assertSame(0, RoleHistory::where('user_id', $archived->id)->count());
    }

    // ── MED-1: organograma ─────────────────────────────────────────────

    private function drag(User $actor, User $moved, User $newSupervisor)
    {
        return $this->actingAs($actor)
            ->from(route('organograma.index'))
            ->patch(route('organograma.update-supervisor', $moved->id), ['supervisor_id' => $newSupervisor->id]);
    }

    public function test_the_organogram_cannot_pull_someone_from_another_branch_into_the_network(): void
    {
        $this->drag($this->nc, $this->outside, $this->nc)->assertForbidden();
        $this->drag($this->nc, $this->outside, $this->de)->assertForbidden();
        $this->assertSame($this->otherDe->id, $this->outside->fresh()->supervisor_id);

        // E portanto o cargo continua fora de alcance (o percurso medido na revisão).
        $this->changeRole($this->nc, $this->outside, 'TeamDirector')->assertForbidden();
        $this->assertSame('Consultant', $this->roleOf($this->outside));
    }

    public function test_the_organogram_cannot_push_a_network_member_out(): void
    {
        $this->drag($this->nc, $this->inside, $this->otherDe)->assertForbidden();
        $this->assertSame($this->de->id, $this->inside->fresh()->supervisor_id);
    }

    public function test_an_orphan_below_their_rank_can_be_linked_into_the_network(): void
    {
        $orphan = $this->person('Consultant');

        $this->drag($this->nc, $orphan, $this->de)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($this->de->id, $orphan->fresh()->supervisor_id);

        // ...e a reestruturação dentro da rede continua.
        $this->drag($this->nc, $orphan, $this->ddj)->assertSessionHasNoErrors();
        $this->assertSame($this->ddj->id, $orphan->fresh()->supervisor_id);
    }

    public function test_an_orphan_at_or_above_their_rank_cannot_be_pulled_in(): void
    {
        // O CEO (e outra raiz do mesmo nível) não tem supervisor: puxá-lo traria
        // a empresa toda para a «rede».
        foreach (['CEO', 'NationalCoordinator', 'AdministrativeCoordinator'] as $role) {
            $root = $this->person($role);
            $this->drag($this->nc, $root, $this->nc)->assertForbidden();
            $this->assertNull($root->fresh()->supervisor_id, $role);
        }
    }

    public function test_other_roles_still_restructure_globally(): void
    {
        $admin = $this->person('AdministrativeCoordinator');

        $this->drag($admin, $this->outside, $this->de)->assertSessionHasNoErrors();
        $this->assertSame($this->de->id, $this->outside->fresh()->supervisor_id);
    }

    // ── LOW: ciclo em supervisor_id ────────────────────────────────────

    public function test_get_all_subordinates_ends_on_a_supervisor_cycle(): void
    {
        $a = $this->person('TeamDirector');
        $b = $this->person('Consultant', $a);
        $a->forceFill(['supervisor_id' => $b->id])->save();

        $this->assertSame([$b->id], $a->fresh()->getAllSubordinates()->pluck('id')->all());
        $this->assertSame([$a->id], $b->fresh()->getAllSubordinates()->pluck('id')->all());
    }

    // ── Revisão 2: nível pelo cargo mais alto ──────────────────────────

    /** Um utilizador com dois cargos, o mais baixo com o menor id de papel. */
    private function twoRoles(string $high, ?User $supervisor = null): User
    {
        $user = $this->person('Consultant', $supervisor);
        $user->assignRole($high);
        $user = User::find($user->id);
        $this->assertSame('Consultant', $user->getRoleNames()->first(), 'pré-condição: o Consultor vem primeiro');

        return $user;
    }

    public function test_highest_rank_reads_the_highest_role(): void
    {
        $this->assertSame(StaffController::ROLE_RANKS['CEO'], StaffController::highestRank($this->twoRoles('CEO')));
        $this->assertSame(StaffController::ROLE_RANKS['Consultant'], StaffController::highestRank($this->inside));
    }

    public function test_a_consultant_who_is_also_at_their_level_is_out_of_reach_in_the_network(): void
    {
        $dual = $this->twoRoles('AdministrativeCoordinator', $this->de);

        $this->assertFalse($this->canEditRoleOnTheForm($this->nc, $dual));
        $this->changeRole($this->nc, $dual, 'TeamDirector')->assertForbidden();
        $this->assertTrue(User::find($dual->id)->hasRole('AdministrativeCoordinator'), 'o syncRoles tirou-lhe o outro cargo');

        // Âncora: com um segundo cargo abaixo do Nacional, continua ao alcance.
        $lower = $this->twoRoles('TeamDirector', $this->de);
        $this->assertTrue($this->canEditRoleOnTheForm($this->nc, $lower));
    }

    public function test_an_orphan_who_is_also_a_ceo_cannot_be_pulled_in(): void
    {
        $dual = $this->twoRoles('CEO');

        $this->drag($this->nc, $dual, $this->nc)->assertForbidden();
        $this->assertNull(User::find($dual->id)->supervisor_id);

        // Âncora: um órfão Consultor + DE é puxável (o DE está abaixo do Nacional).
        $lower = $this->twoRoles('TeamDirector');
        $this->drag($this->nc, $lower, $this->nc)->assertSessionHasNoErrors();
        $this->assertSame($this->nc->id, User::find($lower->id)->supervisor_id);
    }
}

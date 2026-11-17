<?php

namespace Tests\Feature;

use App\Http\Controllers\StaffController;
use App\Models\RoleHistory;
use App\Models\Supervision;
use App\Models\User;
use App\Support\ProductionStructure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1394 — alteração em massa do cargo e/ou do supervisor nos Registos
 * Internos (POST /equipa/alteracao-em-massa).
 *
 *  - o lote produz o MESMO que N alterações na ficha (histórico de cargos,
 *    linhas de `supervisions`, users.supervisor_id, ProductionStructure);
 *  - tudo ou nada: uma linha recusada => 422 com o relatório por pessoa e
 *    nada gravado (nem o email da mudança de cargo);
 *  - quem pode: os mesmos papéis e o mesmo alcance da ficha; nunca um cargo
 *    acima do próprio; nunca um ciclo; um id fora do alcance tem a mesma
 *    resposta que um id que não existe (IDOR).
 */
class BulkRoleSupervisorChangeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('Consultant', 'web');
        foreach (array_keys(StaffController::ROLE_RANKS) as $role) {
            Role::findOrCreate($role, 'web');
        }

        Mail::fake();
        Notification::fake();
    }

    private function user(string $role, ?User $supervisor = null): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'supervisor_id' => $supervisor?->id,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function roleId(string $name): int
    {
        return (int) Role::where('name', $name)->value('id');
    }

    private function bulk(User $actor, array $payload)
    {
        return $this->actingAs($actor)->postJson(route('staff.bulk-update'), $payload);
    }

    /** O estado que interessa de uma pessoa, sem ids nem datas. */
    private function snapshot(User $user): array
    {
        $user = $user->fresh();

        return [
            'role' => $user->getRoleNames()->all(),
            'supervisor' => $user->supervisor?->name,
            'role_history' => RoleHistory::where('user_id', $user->id)->orderBy('id')
                ->get()->map(fn ($r) => [$r->role_name, $r->end_date === null])->all(),
            'supervisions' => Supervision::where('user_id', $user->id)->orderBy('id')
                ->get()->map(fn ($s) => [User::find($s->supervisor_id)?->name, $s->end_date === null])->all(),
            'production_parent' => User::find(ProductionStructure::at()->parentOf($user->id))?->name,
        ];
    }

    public function test_a_bulk_change_leaves_each_person_exactly_as_the_single_confirmation_popup_would(): void
    {
        $ceo = $this->user('CEO');
        $oldDe = User::factory()->create(['name' => 'DE antigo']);
        $oldDe->assignRole('TeamDirector');
        $newDe = User::factory()->create(['name' => 'DE novo']);
        $newDe->assignRole('TeamDirector');

        $pairs = [];
        foreach (range(1, 3) as $i) {
            $single = User::factory()->create(['name' => "Pessoa $i", 'supervisor_id' => $oldDe->id]);
            $single->assignRole('Consultant');
            $twin = User::factory()->create(['name' => "Pessoa $i", 'supervisor_id' => $oldDe->id]);
            $twin->assignRole('Consultant');
            foreach ([$single, $twin] as $u) {
                Supervision::create(['user_id' => $u->id, 'supervisor_id' => $oldDe->id, 'start_date' => now()->subYear(), 'end_date' => null]);
                RoleHistory::create(['user_id' => $u->id, 'role_name' => 'Consultant', 'start_date' => now()->subYear(), 'end_date' => null]);
            }
            $pairs[] = [$single, $twin];
        }

        // N alterações uma a uma, pelo popup de confirmação do supervisor (LF-1362).
        foreach ($pairs as [$single]) {
            $this->actingAs($ceo)->patch(route('staff.update', $single->id), [
                'role' => (string) $this->roleId('JuniorDistrictDirector'),
                'supervisor' => (string) $newDe->id,
                'supervisor_confirmation' => true,
            ])->assertSessionHasNoErrors();
        }

        // As mesmas N numa só ação.
        $this->bulk($ceo, [
            'user_ids' => array_map(fn ($p) => $p[1]->id, $pairs),
            'role' => $this->roleId('JuniorDistrictDirector'),
            'change_supervisor' => true,
            'supervisor' => $newDe->id,
        ])->assertOk();

        foreach ($pairs as [$single, $twin]) {
            $this->assertSame($this->snapshot($single), $this->snapshot($twin));
        }
        $this->assertSame(['JuniorDistrictDirector'], $pairs[0][1]->fresh()->getRoleNames()->all());
        $this->assertSame('DE novo', $this->snapshot($pairs[0][1])['production_parent']);
    }

    public function test_one_refused_row_writes_nothing_and_reports_every_row(): void
    {
        $ceo = $this->user('CEO');
        $target = $this->user('TeamDirector', $ceo);
        $a = $this->user('Consultant', $ceo);
        $b = $this->user('Consultant', $ceo);
        // $b está acima do supervisor novo: pô-lo debaixo dele seria um ciclo.
        $target->update(['supervisor_id' => $b->id]);

        $response = $this->bulk($ceo, [
            'user_ids' => [$a->id, $b->id, 999999],
            'role' => $this->roleId('TeamDirector'),
            'change_supervisor' => true,
            'supervisor' => $target->id,
        ])->assertStatus(422);

        $rows = collect($response->json('rows'))->keyBy('id');
        $this->assertTrue($rows[$a->id]['ok']);
        $this->assertFalse($rows[$b->id]['ok']);
        $this->assertStringContainsString('ciclo', $rows[$b->id]['error']);
        $this->assertFalse($rows[999999]['ok']);
        $this->assertNull($rows[999999]['name']);

        foreach ([$a, $b] as $u) {
            $this->assertSame(['Consultant'], $u->fresh()->getRoleNames()->all());
            $this->assertSame($ceo->id, $u->fresh()->supervisor_id);
        }
        $this->assertSame(0, RoleHistory::count());
        $this->assertSame(0, Supervision::count());
    }

    public function test_the_role_changed_email_goes_only_after_the_batch_commits(): void
    {
        $ceo = $this->user('CEO');
        $a = $this->user('Consultant', $ceo);
        $b = $this->user('Consultant', $ceo);
        $c = $this->user('Consultant', $ceo);

        // Sem tipo de notificação na base de testes, cada envio regista este
        // aviso: conta os envios. O spy acumula, por isso o lote recusado vem primeiro.
        $notice = "Email notification type 'user_role_changed' not found or inactive";
        Log::spy();

        $this->bulk($ceo, ['user_ids' => [$c->id, 424242], 'role' => $this->roleId('TeamDirector')])->assertStatus(422);
        Log::shouldNotHaveReceived('warning', [$notice]);

        $this->bulk($ceo, ['user_ids' => [$a->id, $b->id], 'role' => $this->roleId('TeamDirector')])->assertOk();
        Log::shouldHaveReceived('warning')->with($notice)->twice();
    }

    /**
     * Uma falha a meio da escrita (o que a validação prévia não previu) desfaz
     * o lote e ninguém recebe o email de uma mudança desfeita.
     */
    public function test_a_failure_mid_write_rolls_back_and_sends_no_email(): void
    {
        $ceo = $this->user('CEO');
        $a = $this->user('Consultant', $ceo);
        $b = $this->user('Consultant', $ceo);

        RoleHistory::creating(function (RoleHistory $row) use ($b) {
            if ((int) $row->user_id === (int) $b->id) {
                throw new \RuntimeException('falha simulada');
            }
        });

        $notice = "Email notification type 'user_role_changed' not found or inactive";
        Log::spy();

        $this->withoutExceptionHandling();
        try {
            $this->bulk($ceo, ['user_ids' => [$a->id, $b->id], 'role' => $this->roleId('TeamDirector')]);
            $this->fail('A falha simulada devia ter subido.');
        } catch (\RuntimeException $e) {
            $this->assertSame('falha simulada', $e->getMessage());
        }

        Log::shouldNotHaveReceived('warning', [$notice]);
        $this->assertSame(['Consultant'], $a->fresh()->getRoleNames()->all());
        $this->assertSame(0, RoleHistory::count());
    }

    // LF-100652 (revisão 3) — o dry run já recusa o formando com contrato em
    // curso (a confirmação não diz «2 de 2»), e a gravação não escreve nada:
    // o role_history é MyISAM em dev/prod e não desfaz.
    public function test_a_trainee_with_a_pending_contract_is_refused_in_the_dry_run(): void
    {
        Role::findOrCreate('Trainee', 'web');
        $ceo = $this->user('CEO');
        $a = $this->user('Trainee', $ceo);
        \App\Models\AcademyTrainee::ensureRecordFor($a);
        $b = $this->user('Trainee', $ceo);
        $bTrainee = \App\Models\AcademyTrainee::ensureRecordFor($b);
        \App\Models\AcademyConsultantContract::create([
            'trainee_id' => $bTrainee->id, 'status' => 'generated',
            'contract_path' => 'academy/contracts/x/minuta.pdf', 'generated_at' => now(),
        ]);

        foreach ([true, false] as $dryRun) {
            $rows = collect($this->bulk($ceo, [
                'user_ids' => [$a->id, $b->id],
                'role' => $this->roleId('Consultant'),
                'dry_run' => $dryRun,
            ])->assertStatus(422)->json('rows'))->keyBy('id');

            $this->assertTrue($rows[$a->id]['ok']);
            $this->assertFalse($rows[$b->id]['ok']);
            $this->assertStringContainsString('contrato de consultor em curso', $rows[$b->id]['error']);
        }

        $this->assertSame(['Trainee'], $a->fresh()->getRoleNames()->all());
        $this->assertSame(['Trainee'], $b->fresh()->getRoleNames()->all());
        $this->assertSame(0, RoleHistory::count());
    }

    public function test_dry_run_reports_without_writing(): void
    {
        $ceo = $this->user('CEO');
        $de = $this->user('TeamDirector', $ceo);
        $a = $this->user('Consultant', $ceo);

        $response = $this->bulk($ceo, [
            'user_ids' => [$a->id],
            'role' => $this->roleId('TeamDirector'),
            'change_supervisor' => true,
            'supervisor' => $de->id,
            'dry_run' => true,
        ])->assertOk();

        $this->assertCount(2, $response->json('rows.0.changes'));
        $this->assertSame(['Consultant'], $a->fresh()->getRoleNames()->all());
        $this->assertSame($ceo->id, $a->fresh()->supervisor_id);
        $this->assertSame(0, Supervision::count());
        $this->assertSame(0, RoleHistory::count());
    }

    public function test_a_team_director_changes_roles_only_in_their_team_and_never_the_supervisor(): void
    {
        $ceo = $this->user('CEO');
        $de = $this->user('TeamDirector', $ceo);
        $mine = $this->user('Trainee', $de);
        $foreign = $this->user('Trainee', $ceo);

        // Fora da equipa: a mesma resposta de um id que não existe, sem o nome.
        $response = $this->bulk($de, ['user_ids' => [$mine->id, $foreign->id], 'role' => $this->roleId('Consultant')])
            ->assertStatus(422);
        $foreignRow = collect($response->json('rows'))->firstWhere('id', $foreign->id);
        $this->assertNull($foreignRow['name']);
        $this->assertSame('Pessoa não encontrada ou fora do seu alcance.', $foreignRow['error']);
        $this->assertSame(['Trainee'], $mine->fresh()->getRoleNames()->all());

        $this->bulk($de, ['user_ids' => [$mine->id], 'role' => $this->roleId('Consultant')])->assertOk();
        $this->assertSame(['Consultant'], $mine->fresh()->getRoleNames()->all());

        // O supervisor nos Registos Internos é só do CEO (como na ficha).
        $this->bulk($de, ['user_ids' => [$mine->id], 'change_supervisor' => true, 'supervisor' => $de->id])
            ->assertForbidden();
    }

    public function test_never_a_role_above_the_actors_own(): void
    {
        $ceo = $this->user('CEO');
        $admin = $this->user('AdministrativeCoordinator', $ceo);
        $a = $this->user('Consultant', $ceo);

        foreach (['CEO', 'AdministrativeCoordinator', 'NationalCoordinator'] as $role) {
            $this->bulk($admin, ['user_ids' => [$a->id], 'role' => $this->roleId($role)])
                ->assertStatus(422)
                ->assertJsonValidationErrors('role');
        }
        $this->assertSame(['Consultant'], $a->fresh()->getRoleNames()->all());

        // E não muda quem está ao seu nível ou acima.
        $peer = $this->user('NationalCoordinator', $ceo);
        $this->bulk($admin, ['user_ids' => [$peer->id], 'role' => $this->roleId('Consultant')])->assertStatus(422);
        $this->assertSame(['NationalCoordinator'], $peer->fresh()->getRoleNames()->all());
    }

    public function test_roles_that_cannot_change_a_role_in_the_record_cannot_bulk_change_it(): void
    {
        $ceo = $this->user('CEO');
        $a = $this->user('Consultant', $ceo);

        foreach (['OperationsDirector', 'FinancialDirector'] as $role) {
            $this->bulk($this->user($role, $ceo), ['user_ids' => [$a->id], 'role' => $this->roleId('Trainee')])
                ->assertForbidden();
        }

        // Fora da gestão de staff: a porta da rota manda embora.
        $status = $this->bulk($this->user('Consultant', $ceo), ['user_ids' => [$a->id], 'role' => $this->roleId('Trainee')])->status();
        $this->assertContains($status, [302, 403]);
        $this->assertSame(['Consultant'], $a->fresh()->getRoleNames()->all());
    }

    public function test_the_national_coordinator_changes_roles_only_in_their_network(): void
    {
        $ceo = $this->user('CEO');
        $nc = $this->user('NationalCoordinator', $ceo);
        $de = $this->user('TeamDirector', $nc);
        $inside = $this->user('Consultant', $de);
        $outside = $this->user('Consultant', $ceo);

        $response = $this->bulk($nc, ['user_ids' => [$inside->id, $outside->id], 'role' => $this->roleId('TeamDirector')])
            ->assertStatus(422);
        $this->assertSame(
            'Só pode alterar cargos de pessoas da sua rede.',
            collect($response->json('rows'))->firstWhere('id', $outside->id)['error']
        );
        $this->assertSame(['Consultant'], $inside->fresh()->getRoleNames()->all());

        $this->bulk($nc, ['user_ids' => [$inside->id], 'role' => $this->roleId('TeamDirector')])->assertOk();
        $this->assertSame(['TeamDirector'], $inside->fresh()->getRoleNames()->all());
    }

    public function test_the_new_supervisor_cannot_be_in_the_batch_nor_the_actor_themself(): void
    {
        $ceo = $this->user('CEO');
        $de = $this->user('TeamDirector', $ceo);
        $a = $this->user('Consultant', $ceo);

        $this->bulk($ceo, ['user_ids' => [$a->id, $de->id], 'change_supervisor' => true, 'supervisor' => $de->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('supervisor');

        $response = $this->bulk($ceo, ['user_ids' => [$a->id, $ceo->id], 'role' => $this->roleId('TeamDirector')])
            ->assertStatus(422);
        $this->assertFalse(collect($response->json('rows'))->firstWhere('id', $ceo->id)['ok']);
        $this->assertSame(['Consultant'], $a->fresh()->getRoleNames()->all());

        // Um consultor não é um supervisor que a ficha ofereça.
        $other = $this->user('Consultant', $ceo);
        $this->bulk($ceo, ['user_ids' => [$a->id], 'change_supervisor' => true, 'supervisor' => $other->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('supervisor');
    }

    public function test_a_bulk_demotion_dissolves_each_team_like_the_record_does(): void
    {
        $ceo = $this->user('CEO');
        $de = $this->user('TeamDirector', $ceo);
        $member = $this->user('Consultant', $de);
        Supervision::create(['user_id' => $member->id, 'supervisor_id' => $de->id, 'start_date' => now()->subYear(), 'end_date' => null]);

        $dry = $this->bulk($ceo, ['user_ids' => [$de->id], 'role' => $this->roleId('Consultant'), 'dry_run' => true])->assertOk();
        $this->assertStringContainsString('desfaz a equipa', $dry->json('rows.0.warnings.0'));

        $this->bulk($ceo, ['user_ids' => [$de->id], 'role' => $this->roleId('Consultant')])->assertOk();

        $this->assertNull($member->fresh()->supervisor_id);
        $this->assertSame(0, Supervision::whereNull('end_date')->count());
    }

    public function test_clearing_the_supervisor_in_bulk_closes_the_open_periods(): void
    {
        $ceo = $this->user('CEO');
        $de = $this->user('TeamDirector', $ceo);
        $a = $this->user('Consultant', $de);
        Supervision::create(['user_id' => $a->id, 'supervisor_id' => $de->id, 'start_date' => now()->subYear(), 'end_date' => null]);

        $this->bulk($ceo, ['user_ids' => [$a->id], 'change_supervisor' => true, 'supervisor' => null])->assertOk();

        $this->assertNull($a->fresh()->supervisor_id);
        $this->assertSame(0, Supervision::whereNull('end_date')->count());
    }

    public function test_the_page_offers_the_bulk_change_only_to_who_can_do_it(): void
    {
        $ceo = $this->user('CEO');

        $this->actingAs($ceo)->get(route('staff'))->assertInertia(fn ($page) => $page
            ->where('bulkChange.canRole', true)
            ->where('bulkChange.canSupervisor', true));

        $this->actingAs($this->user('TeamDirector', $ceo))->get(route('staff'))->assertInertia(fn ($page) => $page
            ->where('bulkChange.canRole', true)
            ->where('bulkChange.canSupervisor', false)
            ->where('bulkChange.roles', fn ($roles) => collect($roles)->pluck('name')->doesntContain('CEO')));

        $this->actingAs($this->user('OperationsDirector', $ceo))->get(route('staff'))
            ->assertInertia(fn ($page) => $page->where('bulkChange', null));
    }
}

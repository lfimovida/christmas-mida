<?php

namespace Tests\Feature;

use App\Models\Supervision;
use App\Models\User;
use App\Support\ProductionStructure;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-1394 — o organograma move várias pessoas para o mesmo supervisor
 * (PATCH /organograma/supervisor-em-massa), com as regras do arrastar de uma
 * só pessoa, e os dois caminhos passam a escrever o histórico (`supervisions`).
 *
 * Medido na origin/main de 01/11, antes desta alteração: arrastar uma pessoa
 * com uma linha de `supervisions` aberta mudava users.supervisor_id mas a
 * ProductionStructure continuava a pô-la no superior antigo.
 */
class OrganogramaBulkMoveTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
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

    private function openRow(User $user, User $supervisor): Supervision
    {
        return Supervision::create([
            'user_id' => $user->id,
            'supervisor_id' => $supervisor->id,
            'start_date' => now()->subYear(),
            'end_date' => null,
        ]);
    }

    private function bulk(User $actor, array $payload)
    {
        return $this->actingAs($actor)->patchJson(route('organograma.bulk-update-supervisor'), $payload);
    }

    public function test_a_single_drag_now_writes_the_supervision_history_too(): void
    {
        $ceo = $this->user('CEO');
        $old = $this->user('TeamDirector', $ceo);
        $new = $this->user('TeamDirector', $ceo);
        $moved = $this->user('Consultant', $old);
        $row = $this->openRow($moved, $old);

        $this->actingAs($ceo)
            ->patch(route('organograma.update-supervisor', $moved), ['supervisor_id' => $new->id])
            ->assertSessionHasNoErrors();

        $this->assertSame($new->id, $moved->fresh()->supervisor_id);
        $this->assertNotNull($row->fresh()->end_date);
        $this->assertSame($new->id, (int) Supervision::where('user_id', $moved->id)->whereNull('end_date')->value('supervisor_id'));
        $this->assertSame($new->id, ProductionStructure::at()->parentOf($moved->id));
    }

    public function test_a_whole_team_moves_to_another_supervisor_with_one_history_row_each(): void
    {
        $ceo = $this->user('CEO');
        $old = $this->user('TeamDirector', $ceo);
        $new = $this->user('TeamDirector', $ceo);
        $team = collect(range(1, 3))->map(fn () => $this->user('Consultant', $old));
        $team->each(fn ($u) => $this->openRow($u, $old));
        $below = $this->user('Trainee', $team[0]);

        $dry = $this->bulk($ceo, ['user_ids' => $team->pluck('id')->all(), 'supervisor_id' => $new->id, 'dry_run' => true])
            ->assertOk();
        $this->assertCount(3, $dry->json('rows'));
        $this->assertSame($old->id, $team[0]->fresh()->supervisor_id);

        $this->bulk($ceo, ['user_ids' => $team->pluck('id')->all(), 'supervisor_id' => $new->id])->assertOk();

        $structure = ProductionStructure::at();
        foreach ($team as $u) {
            $this->assertSame($new->id, $u->fresh()->supervisor_id);
            $this->assertSame($new->id, $structure->parentOf($u->id));
            $this->assertSame(1, Supervision::where('user_id', $u->id)->whereNull('end_date')->count());
        }
        // O ramo acompanha, como no arrastar.
        $this->assertSame($team[0]->id, $below->fresh()->supervisor_id);
        $this->assertContains($below->id, $structure->descendantIds($new->id));
    }

    public function test_one_refused_person_moves_nobody(): void
    {
        $ceo = $this->user('CEO');
        $a = $this->user('TeamDirector', $ceo);
        $target = $this->user('Consultant', $a);
        $b = $this->user('Consultant', $ceo);

        // $a está acima do supervisor novo: ciclo.
        $response = $this->bulk($ceo, ['user_ids' => [$b->id, $a->id], 'supervisor_id' => $target->id])
            ->assertStatus(422);

        $rows = collect($response->json('rows'))->keyBy('id');
        $this->assertTrue($rows[$b->id]['ok']);
        $this->assertStringContainsString('ciclo', $rows[$a->id]['error']);
        $this->assertSame($ceo->id, $b->fresh()->supervisor_id);
        $this->assertSame($ceo->id, $a->fresh()->supervisor_id);
        $this->assertSame(0, Supervision::count());
    }

    public function test_the_target_cannot_be_one_of_the_people_moved(): void
    {
        $ceo = $this->user('CEO');
        $a = $this->user('TeamDirector', $ceo);
        $b = $this->user('Consultant', $ceo);

        $this->bulk($ceo, ['user_ids' => [$a->id, $b->id], 'supervisor_id' => $a->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('supervisor_id');
        $this->assertSame($ceo->id, $b->fresh()->supervisor_id);
    }

    public function test_the_national_coordinator_moves_only_inside_their_network(): void
    {
        $ceo = $this->user('CEO');
        $nc = $this->user('NationalCoordinator', $ceo);
        $de = $this->user('TeamDirector', $nc);
        $inside = $this->user('Consultant', $nc);
        $outside = $this->user('Consultant', $ceo);

        $response = $this->bulk($nc, ['user_ids' => [$inside->id, $outside->id], 'supervisor_id' => $de->id])
            ->assertStatus(422);
        $this->assertSame(
            'Só pode reestruturar a sua própria rede.',
            collect($response->json('rows'))->firstWhere('id', $outside->id)['error']
        );
        $this->assertSame($nc->id, $inside->fresh()->supervisor_id);

        $this->bulk($nc, ['user_ids' => [$inside->id], 'supervisor_id' => $de->id])->assertOk();
        $this->assertSame($de->id, $inside->fresh()->supervisor_id);
    }

    public function test_an_unknown_id_gets_no_name_and_nothing_moves(): void
    {
        $ceo = $this->user('CEO');
        $de = $this->user('TeamDirector', $ceo);
        $a = $this->user('Consultant', $ceo);

        $response = $this->bulk($ceo, ['user_ids' => [$a->id, 987654], 'supervisor_id' => $de->id])->assertStatus(422);
        $row = collect($response->json('rows'))->firstWhere('id', 987654);
        $this->assertNull($row['name']);
        $this->assertSame('Pessoa não encontrada ou fora do seu alcance.', $row['error']);
        $this->assertSame($ceo->id, $a->fresh()->supervisor_id);
    }

    public function test_a_role_without_edit_rights_cannot_bulk_move(): void
    {
        $ceo = $this->user('CEO');
        $de = $this->user('TeamDirector', $ceo);
        $a = $this->user('Consultant', $de);

        foreach (['TeamDirector', 'Consultant', 'JuniorDistrictDirector'] as $role) {
            $status = $this->bulk($this->user($role, $ceo), ['user_ids' => [$a->id], 'supervisor_id' => $ceo->id])->status();
            $this->assertContains($status, [302, 403]);
        }
        $this->assertSame($de->id, $a->fresh()->supervisor_id);
    }
}

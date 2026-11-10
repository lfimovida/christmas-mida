<?php

namespace Tests\Feature;

use App\Http\Controllers\StaffController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1411 — «já fez o curso PDEADS»: campo na ficha (sim/não, data opcional,
 * quem marcou e quando) e a bandeira na lista da equipa para o filtro.
 *
 * Quem marca: quem gere a equipa; DE/DDJ só a sua equipa; a Diretora
 * Financeira também marca, de qualquer pessoa (LF-1654, André 09/11: é ela
 * quem renova o curso todos os anos); a Gestora de Crédito vê a lista mas não
 * marca. A lista e a ficha seguem o acesso que já tinham.
 */
class StaffPdeadsCourseTest extends TestCase
{
    use RefreshDatabase;

    private User $de;
    private User $inside;
    private User $outside;

    protected function setUp(): void
    {
        parent::setUp();
        Role::findOrCreate('TeamDirector', 'web');
        foreach (array_keys(StaffController::ROLE_RANKS) as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->de = $this->person('TeamDirector');
        $this->inside = $this->person('Consultant', $this->de);
        $this->outside = $this->person('Consultant');
    }

    private function person(string $role, ?User $supervisor = null): User
    {
        $user = User::factory()->create();
        $user->forceFill(['supervisor_id' => $supervisor?->id])->save();
        $user->assignRole($role);

        return $user->fresh();
    }

    private function url(User $target): string
    {
        return route('staff.pdeads-course.update', $target->id);
    }

    public function test_ceo_marks_the_course_with_date_and_the_trail_is_recorded(): void
    {
        $ceo = $this->person('CEO');

        $this->actingAs($ceo)
            ->put($this->url($this->outside), ['done' => true, 'on' => '2026-03-10'])
            ->assertRedirect();

        $fresh = $this->outside->fresh();
        $this->assertTrue($fresh->pdeads_course_done);
        $this->assertSame('2026-03-10', $fresh->pdeads_course_on->format('Y-m-d'));
        $this->assertSame($ceo->id, $fresh->pdeads_course_marked_by_id);
        $this->assertNotNull($fresh->pdeads_course_marked_at);
    }

    public function test_date_is_optional_and_unmarking_clears_it(): void
    {
        $ceo = $this->person('CEO');
        $this->actingAs($ceo)->put($this->url($this->outside), ['done' => true])->assertRedirect();
        $this->assertNull($this->outside->fresh()->pdeads_course_on);

        $this->actingAs($ceo)->put($this->url($this->outside), ['done' => true, 'on' => '2026-01-02']);
        $this->actingAs($ceo)->put($this->url($this->outside), ['done' => false, 'on' => '2026-01-02']);
        $fresh = $this->outside->fresh();
        $this->assertFalse($fresh->pdeads_course_done);
        $this->assertNull($fresh->pdeads_course_on);
    }

    public function test_future_date_is_refused(): void
    {
        $this->actingAs($this->person('CEO'))
            ->put($this->url($this->outside), ['done' => true, 'on' => now()->addDay()->toDateString()])
            ->assertSessionHasErrors('on');
        $this->assertFalse($this->outside->fresh()->pdeads_course_done);
    }

    public function test_team_director_marks_own_team_only(): void
    {
        $this->actingAs($this->de)->put($this->url($this->inside), ['done' => true])->assertRedirect();
        $this->assertTrue($this->inside->fresh()->pdeads_course_done);

        $this->actingAs($this->de)->put($this->url($this->outside), ['done' => true])->assertForbidden();
        $this->assertFalse($this->outside->fresh()->pdeads_course_done);
    }

    public function test_financial_director_marks_and_dates_anyone(): void
    {
        // LF-1654 — não está limitada a uma equipa: a pessoa fora de qualquer
        // equipa e a de uma equipa de DE passam, e o rasto diz que foi ela.
        $fd = $this->person('FinancialDirector');
        foreach ([$this->inside, $this->outside] as $target) {
            $this->actingAs($fd)
                ->put($this->url($target), ['done' => true, 'on' => '2026-02-14'])
                ->assertRedirect()
                ->assertSessionHasNoErrors();
            $fresh = $target->fresh();
            $this->assertTrue($fresh->pdeads_course_done);
            $this->assertSame('2026-02-14', $fresh->pdeads_course_on->format('Y-m-d'));
            $this->assertSame($fd->id, $fresh->pdeads_course_marked_by_id);
        }

        // As mesmas regras de validação de toda a gente.
        $this->actingAs($fd)
            ->put($this->url($this->outside), ['done' => true, 'on' => now()->addDay()->toDateString()])
            ->assertSessionHasErrors('on');
        $this->assertSame('2026-02-14', $this->outside->fresh()->pdeads_course_on->format('Y-m-d'));
    }

    public function test_roles_that_only_view_cannot_mark(): void
    {
        // A Gestora de Crédito (só a lista) e quem não é da gestão são
        // reenviadas pelo middleware da equipa, sem gravar.
        foreach (['CreditTeamManager', 'Consultant'] as $role) {
            $this->actingAs($this->person($role))
                ->put($this->url($this->inside), ['done' => true])
                ->assertRedirect();
        }
        $this->assertFalse($this->inside->fresh()->pdeads_course_done);
    }

    public function test_edit_payload_carries_the_state_and_who_can_edit(): void
    {
        $ceo = $this->person('CEO');
        $this->actingAs($ceo)->put($this->url($this->inside), ['done' => true, 'on' => '2026-03-10']);

        $this->actingAs($ceo)->get(route('staff.edit', $this->inside->id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('pdeadsCourse.done', true)
                ->where('pdeadsCourse.on', '2026-03-10')
                ->where('pdeadsCourse.marked_by_name', $ceo->name)
                ->where('pdeadsCourse.can_edit', true));

        // LF-1654 — a ficha oferece-lhe o que a rota aceita.
        $fd = $this->person('FinancialDirector');
        $this->actingAs($fd)->get(route('staff.edit', $this->inside->id))
            ->assertInertia(fn (Assert $page) => $page
                ->where('pdeadsCourse.done', true)
                ->where('pdeadsCourse.can_edit', true));
    }

    public function test_list_carries_the_flag_for_the_filter(): void
    {
        $ceo = $this->person('CEO');
        $this->actingAs($ceo)->put($this->url($this->inside), ['done' => true]);

        $this->actingAs($ceo)->get(route('staff'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('consultants', fn ($list) => collect($list)->firstWhere('id', $this->inside->id)['pdeads_course_done'] === true
                    && collect($list)->firstWhere('id', $this->outside->id)['pdeads_course_done'] === false));
    }
}

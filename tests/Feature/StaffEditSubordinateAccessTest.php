<?php

namespace Tests\Feature;

use App\Http\Controllers\StaffController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100320 — a ficha de um utilizador (GET /equipa/{id}/editar) abria a um
 * Diretor de Equipa (DE) ou a um DDJ qualquer utilizador, CEO incluído, com o
 * IBAN, o NIF e as listas globais de supervisores/responsáveis no payload.
 * Gravar (update) já recusava fora da equipa; a leitura passa a usar a mesma
 * regra. Mede-se COM O PAPEL:
 *  - DE e DDJ abrem quem é da sua estrutura (âncora) e recebem 403 fora dela;
 *  - CEO e os papéis de gestão sem restrição de equipa abrem qualquer um;
 *  - o payload de um DE não leva as listas globais nem o IBAN, que a página
 *    nunca lhe mostra; o do CEO continua a levá-los (âncora).
 *
 * Estrutura:  DDJ ─ DE ─ Consultor (dentro)
 *             DE fora ─ Consultor fora
 *             CEO (topo, sem supervisor)
 */
class StaffEditSubordinateAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $ceo;
    private User $ddj;
    private User $de;
    private User $inside;
    private User $otherDe;
    private User $outside;

    protected function setUp(): void
    {
        parent::setUp();

        // TeamDirector primeiro: num utilizador DE+CEO o DE fica com o id de
        // papel mais baixo, e uma regra por getRoleNames()->first() vê só o DE.
        Role::findOrCreate('TeamDirector', 'web');
        foreach (array_keys(StaffController::ROLE_RANKS) as $role) {
            Role::findOrCreate($role, 'web');
        }
        Role::findOrCreate('SuperAdmin', 'web');

        Mail::fake();
        Notification::fake();

        $this->ceo = $this->person('CEO', 'CEO Topo LF-100320', 'PT50000201231234567890151');
        $this->ddj = $this->person('JuniorDistrictDirector', 'DDJ Estrutura', 'PT50000201231234567890152');
        $this->de = $this->person('TeamDirector', 'DE Estrutura', 'PT50000201231234567890153', $this->ddj);
        $this->inside = $this->person('Consultant', 'Consultor Dentro', 'PT50000201231234567890154', $this->de);
        $this->otherDe = $this->person('TeamDirector', 'DE Fora', 'PT50000201231234567890155');
        $this->outside = $this->person('Consultant', 'Consultor Fora', 'PT50000201231234567890156', $this->otherDe);
    }

    private function person(string $role, string $name, string $iban, ?User $supervisor = null): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->forceFill([
            'iban' => $iban,
            'taxpayer_number' => '2' . substr($iban, -8),
            'supervisor_id' => $supervisor?->id,
        ])->save();
        $user->assignRole($role);

        return $user->fresh();
    }

    private function editUrl(User $target): string
    {
        return route('staff.edit', $target->id);
    }

    // ── DE ─────────────────────────────────────────────────────────────

    public function test_team_director_opens_own_consultant(): void
    {
        $this->actingAs($this->de)
            ->get($this->editUrl($this->inside))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Staff/Edit')
                ->where('user.id', $this->inside->id)
                ->where('user.name', 'Consultor Dentro'));
    }

    public static function outsideTheTeamDirectorsTeam(): array
    {
        return [
            'CEO' => ['ceo'],
            'consultor de outro DE' => ['outside'],
            'outro DE' => ['otherDe'],
            'o próprio DDJ (chefe)' => ['ddj'],
        ];
    }

    #[DataProvider('outsideTheTeamDirectorsTeam')]
    public function test_team_director_is_refused_outside_the_team(string $target): void
    {
        // Âncora: o mesmo DE abre o seu consultor.
        $this->actingAs($this->de)->get($this->editUrl($this->inside))->assertOk();

        $this->actingAs($this->de)
            ->get($this->editUrl($this->{$target}))
            ->assertForbidden();
    }

    // ── DDJ ────────────────────────────────────────────────────────────

    public function test_ddj_opens_the_whole_structure(): void
    {
        $this->actingAs($this->ddj)
            ->get($this->editUrl($this->de))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('user.id', $this->de->id));

        $this->actingAs($this->ddj)
            ->get($this->editUrl($this->inside))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('user.id', $this->inside->id));
    }

    public static function outsideTheDdjStructure(): array
    {
        return [
            'CEO' => ['ceo'],
            'consultor de outra estrutura' => ['outside'],
            'DE de outra estrutura' => ['otherDe'],
        ];
    }

    #[DataProvider('outsideTheDdjStructure')]
    public function test_ddj_is_refused_outside_the_structure(string $target): void
    {
        $this->actingAs($this->ddj)->get($this->editUrl($this->inside))->assertOk();

        $this->actingAs($this->ddj)
            ->get($this->editUrl($this->{$target}))
            ->assertForbidden();
    }

    // ── Papéis sem restrição de equipa ─────────────────────────────────

    public static function unrestrictedRoles(): array
    {
        return [
            'CEO' => ['CEO'],
            'Diretor de Operações' => ['OperationsDirector'],
            'Coordenação Nacional' => ['NationalCoordinator'],
            'Coordenadora Administrativa' => ['AdministrativeCoordinator'],
            'Diretora Financeira' => ['FinancialDirector'],
        ];
    }

    #[DataProvider('unrestrictedRoles')]
    public function test_unrestricted_roles_open_anyone(string $role): void
    {
        $viewer = User::factory()->create();
        $viewer->assignRole($role);

        foreach (['ceo', 'outside', 'ddj'] as $target) {
            $this->actingAs($viewer)
                ->get($this->editUrl($this->{$target}))
                ->assertOk()
                ->assertInertia(fn ($page) => $page->where('user.id', $this->{$target}->id));
        }
    }

    /** União de papéis: um DE que também é CEO não perde o acesso total. */
    public function test_team_director_who_is_also_ceo_opens_outside_the_team(): void
    {
        $viewer = User::factory()->create();
        $viewer->assignRole('TeamDirector');
        $viewer->assignRole('CEO');
        $this->assertSame('TeamDirector', $viewer->fresh()->roles->first()->name, 'pré-condição: o DE vem primeiro');

        $this->actingAs($viewer->fresh())
            ->get($this->editUrl($this->ceo))
            ->assertOk();
    }

    // ── Payload ────────────────────────────────────────────────────────

    public function test_ceo_payload_keeps_the_lists_and_the_iban(): void
    {
        $this->actingAs($this->ceo)
            ->get($this->editUrl($this->inside))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('user.iban', 'PT50000201231234567890154')
                ->where('possibleSupervisors', fn ($list) => collect($list)->pluck('id')->contains($this->otherDe->id))
                ->where('possibleResponsiblePersons', fn ($list) => collect($list)->pluck('id')->contains($this->outside->id)));
    }

    public function test_team_director_payload_has_no_global_lists_and_no_iban(): void
    {
        $this->actingAs($this->de)
            ->get($this->editUrl($this->inside))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                // Âncora: é a ficha certa e os dados pessoais que a página mostra estão lá.
                ->where('user.id', $this->inside->id)
                ->where('user.taxpayer_number', $this->inside->taxpayer_number)
                ->where('canViewProfessional', false)
                ->missing('user.iban')
                ->where('possibleSupervisors', fn ($list) => collect($list)->isEmpty())
                ->where('possibleResponsiblePersons', fn ($list) => collect($list)->isEmpty())
                ->where('possibleCreditManagers', fn ($list) => collect($list)->isEmpty()));
    }

    /**
     * União de papéis no payload: um CEO que também é DE tem edição total e o
     * formulário completo exige o IBAN (update: iban required). Se o corte do
     * payload o tirasse, o campo chegava vazio e nenhuma gravação passava.
     */
    public function test_team_director_who_is_also_ceo_keeps_the_iban_and_can_save(): void
    {
        $viewer = User::factory()->create();
        $viewer->assignRole('TeamDirector');
        $viewer->assignRole('CEO');
        $viewer = $viewer->fresh();

        $page = $this->actingAs($viewer)
            ->get($this->editUrl($this->outside))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('user.id', $this->outside->id)
                ->where('readOnly', false)
                ->where('user.iban', 'PT50000201231234567890156'))
            ->viewData('page');

        // O que o formulário envia é o que a página recebeu (Edit.jsx: useForm).
        $user = $page['props']['user'];
        $this->actingAs($viewer)
            ->patch(route('staff.update', $this->outside->id), [
                'role' => (string) Role::where('name', 'Consultant')->value('id'),
                'birth_date' => '1990-01-01',
                'iban' => $user['iban'] ?? '',
                'taxpayer_number' => $user['taxpayer_number'] ?? '',
                'phone_number' => '912345678',
                'register_date' => '2024-01-01',
                'supervisor' => (string) $this->otherDe->id,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('PT50000201231234567890156', $this->outside->fresh()->iban);
        $this->assertSame('912345678', $this->outside->fresh()->phone_number);
    }

    // ── Listagem /equipa: também não leva o IBAN ───────────────────────

    public function test_staff_index_lists_the_team_without_any_iban(): void
    {
        $response = $this->actingAs($this->de)->get(route('staff'))->assertOk();

        // Âncora: o subordinado está na lista. (O NIF já não vai: o LF-100216
        // reduziu cada membro ao que o ecrã lê; a ficha é que o mostra.)
        $response->assertInertia(fn ($page) => $page
            ->component('Staff/Display')
            ->where('consultants', fn ($list) => collect($list)->pluck('name')->contains('Consultor Dentro')));
        $this->assertStringNotContainsString($this->inside->taxpayer_number, $response->getContent());
        $this->assertStringNotContainsString('PT50000201231234567890154', $response->getContent());

        // E o CEO, que vê toda a gente, também não recebe IBAN na listagem (não a usa).
        $ceoResponse = $this->actingAs($this->ceo)->get(route('staff'))->assertOk();
        $ceoResponse->assertInertia(fn ($page) => $page
            ->where('consultants', fn ($list) => collect($list)->pluck('name')->contains('Consultor Fora')));
        // (O IBAN do próprio CEO vem em auth.user, que é dele; os dos outros não.)
        foreach (['ddj', 'de', 'inside', 'otherDe', 'outside'] as $other) {
            $this->assertStringNotContainsString($this->{$other}->iban, $ceoResponse->getContent(), $other);
        }
    }

    // ── Escrita: continua fechada fora da equipa ───────────────────────

    public function test_team_director_still_cannot_update_outside_the_team(): void
    {
        $role = (string) Role::where('name', 'Consultant')->value('id');

        $this->actingAs($this->de)
            ->patch(route('staff.update', $this->outside->id), ['role' => $role])
            ->assertForbidden();
    }
}

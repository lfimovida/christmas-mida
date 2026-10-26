<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\BusinessSectorSeeder;
use Database\Seeders\PolicyStatusSeeder;
use Database\Seeders\ProposalStatusSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * LF-100216 — /equipa serializava o modelo `User` inteiro (NIF, data de
 * nascimento, telemóvel, morada, …) de cada membro nas props do Inertia.
 * O ecrã (Staff/Display + MemberDisplay) só lê id, name, photo, role,
 * agent_code, wallet_value e candidate_id: é o que as props passam a levar.
 * LF-1411 — e `pdeads_course_done`, que o filtro «Curso PDEADS» da lista lê.
 * As asserções são sobre as props (o JSON), não sobre o ecrã.
 */
class EquipaPayloadFieldsTest extends TestCase
{
    use RefreshDatabase;

    private const MEMBER_PROPS = [
        'internal_members', 'consultants', 'team_directors', 'junior_district_directors',
        'coordinators', 'north_coordinators', 'south_coordinators', 'ceos', 'operations_directors',
        'national_coordinators', 'financial_directors', 'administrative_coordinators',
        'marketing_directors', 'academy_directors', 'credit_managers', 'credit_team_managers',
        'inactive_members', 'trainees', 'trainers', 'designers',
    ];

    /** Tudo o que o ecrã lê de um membro. */
    private const SCREEN_FIELDS = ['id', 'name', 'photo', 'role', 'agent_code', 'wallet_value', 'candidate_id', 'pdeads_course_done'];

    /** Dados pessoais que nunca devem sair em /equipa. */
    private const FORBIDDEN = [
        'iban', 'taxpayer_number', 'birth_date', 'phone_number', 'morada', 'email',
        'email_verified_at', 'password', 'remember_token', 'api_token', 'supervisor_id',
        'entry_responsible_id', 'commission_type_id', 'default_credit_manager_id',
        'rating', 'max_rating', 'roles', 'wallet_unlocked', 'opening_retention_fund',
        'wallet_force_unlocked', 'wallet_personal_unlock_threshold', 'microsite_slug',
        'is_interno', 'can_access_insurance', 'register_date', 'pdeads_eligible_at',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        $this->seed(BusinessSectorSeeder::class);
        $this->seed(PolicyStatusSeeder::class);
        $this->seed(ProposalStatusSeeder::class);
    }

    private int $agentCodeSeq = 100;

    private function sensitiveUser(string $role, string $name, ?User $supervisor = null, array $extra = []): User
    {
        $user = User::factory()->create(array_merge([
            'name' => $name,
            'is_interno' => false,
            'supervisor_id' => $supervisor?->id,
            'iban' => 'PT50000201231234567890154',
            'taxpayer_number' => '123456789',
            'birth_date' => '1990-01-02',
            'phone_number' => '912345678',
            'morada' => 'Rua Secreta 1',
            // Sequencial e não random_int(100, 999): com nove utilizadores por
            // teste, dois códigos iguais (users_agent_code_unique) saíam ~4% das
            // vezes e paravam a suite com --stop-on-error.
            'agent_code' => 'AG'.(++$this->agentCodeSeq),
        ], $extra));
        $user->assignRole($role);

        return $user;
    }

    /** Todos os membros (array) de todas as coleções da página. */
    private function members(TestResponse $response): array
    {
        $props = $response->viewData('page')['props'];

        return collect(self::MEMBER_PROPS)
            ->flatMap(fn ($key) => collect($props[$key] ?? [])->map(fn ($m) => (array) $m))
            ->all();
    }

    private function seedTeam(): array
    {
        $ddj = $this->sensitiveUser('JuniorDistrictDirector', 'DDJ Payload');
        $de = $this->sensitiveUser('TeamDirector', 'DE Payload', $ddj);
        $consultant = $this->sensitiveUser('Consultant', 'Consultor Payload', $de);
        $this->sensitiveUser('CreditTeamManager', 'Gestora Payload', $ddj);
        $this->sensitiveUser('CEO', 'CEO Payload');
        $this->sensitiveUser('3D Designer', 'Designer Payload');
        $this->sensitiveUser('Trainer', 'Formadora Payload');
        $trainee = $this->sensitiveUser('Trainee', 'Formando Payload');
        $this->sensitiveUser('Consultant', 'Interno Payload', null, ['is_interno' => true]);

        return [$ddj, $de, $consultant, $trainee];
    }

    public function test_as_props_nao_levam_dados_pessoais_para_nenhum_dos_tres_papeis(): void
    {
        [$ddj, $de] = $this->seedTeam();

        foreach ([$this->sensitiveUser('CEO', 'Viewer CEO'), $de, $ddj] as $viewer) {
            $members = $this->members($this->actingAs($viewer)->get(route('staff'))->assertOk());
            $this->assertNotEmpty($members, $viewer->name);

            foreach ($members as $member) {
                foreach (self::FORBIDDEN as $field) {
                    $this->assertArrayNotHasKey($field, $member, "{$viewer->name}: {$member['name']} leva `{$field}`");
                }
                $this->assertSame([], array_values(array_diff(array_keys($member), self::SCREEN_FIELDS)),
                    "{$viewer->name}: {$member['name']} leva campos que o ecrã não lê");
            }
        }
    }

    public function test_os_campos_que_o_ecra_le_continuam_la(): void
    {
        [, , $consultant, $trainee] = $this->seedTeam();

        $members = collect($this->members($this->actingAs($this->sensitiveUser('CEO', 'Viewer CEO'))->get(route('staff'))->assertOk()))
            ->keyBy('id');

        $row = $members[$consultant->id];
        $this->assertSame('Consultor Payload', $row['name']);
        $this->assertSame($consultant->agent_code, $row['agent_code']);
        $this->assertSame($consultant->roles->first()->display_name, $row['role']);
        $this->assertArrayHasKey('photo', $row);
        $this->assertArrayHasKey('wallet_value', $row);
        // LF-1411 — o filtro compara `=== true`: tem de vir booleano, não 0/1.
        $this->assertFalse($row['pdeads_course_done']);
        $this->assertArrayHasKey($trainee->id, $members->all());
    }

    public function test_os_seletores_de_supervisor_do_criar_e_editar_tambem_nao_levam_dados_pessoais(): void
    {
        [, , $consultant] = $this->seedTeam();
        $ceo = $this->sensitiveUser('CEO', 'Viewer CEO');

        foreach ([route('staff.create'), route('staff.edit', $consultant->id)] as $url) {
            $props = $this->actingAs($ceo)->get($url)->assertOk()->viewData('page')['props'];
            $people = array_merge((array) $props['possibleSupervisors'], (array) $props['possibleResponsiblePersons'], (array) ($props['possibleCreditManagers'] ?? []));
            $this->assertNotEmpty($people, $url);
            foreach ($people as $person) {
                foreach (['iban', 'taxpayer_number', 'birth_date', 'phone_number', 'morada', 'email', 'roles'] as $field) {
                    $this->assertArrayNotHasKey($field, (array) $person, "{$url}: `{$field}`");
                }
                $this->assertArrayHasKey('id', (array) $person);
                $this->assertArrayHasKey('name', (array) $person);
                $this->assertArrayHasKey('role', (array) $person);
            }
        }
    }
}

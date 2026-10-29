<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use App\Services\Reminders\AtRiskPolicyService;
use App\Services\Reminders\ClientContactVisibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100324 — os Coordenadores (ClientContactVisibility::NEVER_ROLES) nunca veem
 * o cliente. O PR #383 tirou-lhes o contacto em «Apólices em Risco», mas cada
 * linha continuava a levar o nome e o NIF do tomador nas props da página.
 *
 * Cada caso lê o que o servidor manda (as props Inertia), não o que o JSX
 * desenha. Os valores plantados são inconfundíveis — um nome cujo último
 * carácter importa, um NIF e um telefone que não aparecem em mais lado nenhum —
 * para que a varredura de todo o payload os apanhe venham em que chave vierem.
 */
class AtRiskCoordinatorClientIdentityTest extends TestCase
{
    use RefreshDatabase;

    private const NUMBER = 'AR100324';
    private const HOLDER = 'MARIA TOMADORA QUINTELAX';
    private const NIF = '245678913';
    private const PHONE = '912345678';

    private User $ceo;
    private User $consultant;

    protected function setUp(): void
    {
        parent::setUp();

        $roles = ['CEO', 'FinancialDirector', 'AdministrativeCoordinator', 'TeamDirector', 'JuniorDistrictDirector', 'Consultant'];
        foreach ([...$roles, ...ClientContactVisibility::NEVER_ROLES] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->ceo = $this->user('CEO');
        $this->consultant = $this->user('Consultant');

        // Ficha in-app com telefone: é daqui que o contacto vem (a RVS não o
        // manda) — sem ela o telefone seria nulo por falta e não pela regra.
        $sectorId = DB::table('business_sectors')->insertGetId(['name' => 'Seguros', 'slug' => 'seguros']);
        $typeId = DB::table('insurance_types')->insertGetId([
            'business_sector_id' => $sectorId, 'name' => 'Vida', 'slug' => 'vida', 'rv_code' => 'VD',
        ]);
        $proposalId = DB::table('proposals')->insertGetId([
            'business_sector_id' => $sectorId,
            'proposal_status_id' => DB::table('proposal_statuses')->insertGetId([
                'name' => 'Emitida', 'slug' => 'emitida', 'business_sector_id' => $sectorId,
            ]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $insuranceProposalId = DB::table('insurance_proposals')->insertGetId([
            'proposal_id' => $proposalId,
            'insurance_type_id' => $typeId,
            'iban' => 'PT50000000000000000000000',
            'payment_splitting_id' => DB::table('payment_splittings')->insertGetId(['name' => 'Anual', 'order' => 1]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('policyholders')->insert([
            'insurance_proposal_id' => $insuranceProposalId,
            'name' => self::HOLDER,
            'taxpayer_number' => self::NIF,
            'email' => 'cliente@invalid.example',
            'phone_number' => self::PHONE,
            'address' => 'Rua de Teste 1',
            'zip_code' => '1000-000',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $policyId = DB::table('policies')->insertGetId([
            'number' => self::NUMBER,
            'start_date' => now()->subYear()->toDateString(),
            'base_api' => 100, 'complementary_api' => 0,
            'taxpayer_number' => self::NIF,
            'holder_name' => self::HOLDER,
            'insurance_type_id' => $typeId,
            'policy_status_id' => DB::table('policy_statuses')->insertGetId(['name' => 'Ativa']),
            'user_id' => $this->consultant->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // Em atraso: é a linha onde o contacto É razão para ligar — a mesma
        // onde o Coordenador via «Só com atraso ou anulação».
        DB::table('rvs_snapshot_receipts')->insert([
            'report' => 'overdue',
            'policy_number' => self::NUMBER,
            'policy_id' => $policyId,
            'owner_user_id' => $this->consultant->id,
            'holder_name' => self::HOLDER,
            'taxpayer_number' => self::NIF,
            'premium_total' => 1234.56,
            'days_overdue' => 45,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'can_access_insurance' => true]);
        $user->assignRole($role);

        return $user;
    }

    /** Um coordenador com o consultor debaixo dele, para que a linha lhe caia no âmbito. */
    private function coordinator(string $role): User
    {
        return $this->withRowInScope($this->user($role));
    }

    /**
     * Põe a linha no âmbito de quem vê. Coordenador/Nacional (e DE/DDJ) chegam
     * a ela pela estrutura; Norte, Sul e a Administrativa não têm equipa em
     * User::getTeamMembers e só veem a própria carteira — aí a apólice passa a
     * ser deles. Sem isto a lista vinha vazia e a âncora em atRisk() falhava.
     */
    private function withRowInScope(User $viewer): User
    {
        $this->consultant->forceFill(['supervisor_id' => $viewer->id])->save();
        [$scope] = AtRiskPolicyService::scopeFor($viewer->fresh());
        if ($scope !== 'all' && ! in_array($this->consultant->id, $scope, true)) {
            DB::table('rvs_snapshot_receipts')->where('policy_number', self::NUMBER)
                ->update(['owner_user_id' => $viewer->id]);
        }

        return $viewer;
    }

    /** @return array{0: array, 1: array} [props, linha da apólice] */
    private function atRisk(User $viewer, array $query = ['card' => 'overdue']): array
    {
        $props = $this->actingAs($viewer)
            ->get(route('reminders.at-risk', $query))
            ->assertOk()
            ->viewData('page')['props'];

        $row = collect($props['policies']['data'])->firstWhere('policy_number', self::NUMBER);
        // Âncora positiva: a linha chegou, com os números dela — sem isto, uma
        // lista vazia passava por «sem nome nem NIF».
        $this->assertIsArray($row, 'a apólice tem de estar na lista de '.$viewer->getRoleNames()->first());
        $this->assertSame(1234.56, $row['amount']);
        $this->assertSame(45, $row['days_overdue']);

        return [$props, $row];
    }

    private function assertPayloadCarriesNoClient(array $props): void
    {
        $json = json_encode($props, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach ([self::HOLDER, self::NIF, self::PHONE] as $planted) {
            $this->assertStringNotContainsString($planted, $json, "«{$planted}» viajou nas props");
        }
    }

    /**
     * LF-100353 — os casos de «esconde o cliente» têm de ser sobre uma apólice
     * ALHEIA: desde a decisão do André (20/10, opção a) o dono vê o seu cliente
     * seja qual for o cargo. Norte e Sul não têm equipa em getTeamMembers, por
     * isso a única linha que lhes chega à lista é a própria (withRowInScope
     * torna-os donos) — os casos deles vivem em AtRiskOwnerSeesOwnClientTest,
     * que testa a apólice alheia ao nível da função partilhada e do sino
     * (lido de NEVER_ROLES: um papel novo na lista ganha lá o seu caso).
     */
    private const NEVER_ROLES_WITH_TEAM = ['Coordinator', 'NationalCoordinator'];

    public static function neverRolesWithTeam(): array
    {
        $cases = [];
        foreach (array_intersect(ClientContactVisibility::NEVER_ROLES, self::NEVER_ROLES_WITH_TEAM) as $role) {
            $cases[$role] = [$role];
        }

        return $cases;
    }

    /** Âncora do recorte acima: Norte e Sul só chegam à própria carteira. */
    public function test_norte_e_sul_so_veem_a_propria_carteira(): void
    {
        foreach (array_diff(ClientContactVisibility::NEVER_ROLES, self::NEVER_ROLES_WITH_TEAM) as $role) {
            $viewer = $this->user($role);
            $this->consultant->forceFill(['supervisor_id' => $viewer->id])->save();
            [$scope] = AtRiskPolicyService::scopeFor($viewer->fresh());
            $this->assertSame([$viewer->id], $scope, $role);
        }
        foreach (self::NEVER_ROLES_WITH_TEAM as $role) {
            $viewer = $this->user($role);
            $this->consultant->forceFill(['supervisor_id' => $viewer->id])->save();
            [$scope] = AtRiskPolicyService::scopeFor($viewer->fresh());
            $this->assertContains($this->consultant->id, $scope, $role);
        }
    }

    public function test_a_lista_de_quem_nunca_ve_o_cliente_tem_os_quatro_coordenadores(): void
    {
        // Âncora do provider acima: se a constante ficasse vazia, os casos
        // por papel desapareciam e nada ficava vermelho.
        foreach (['Coordinator', 'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator'] as $role) {
            $this->assertContains($role, ClientContactVisibility::NEVER_ROLES);
        }
    }

    /** O scrubber segue a lista: um papel fora dela não é limpo, um dentro é. */
    public function test_quem_esconde_o_cliente_e_decidido_so_pela_lista(): void
    {
        foreach (ClientContactVisibility::NEVER_ROLES as $role) {
            $this->assertTrue(ClientContactVisibility::hidesClientIdentity($this->user($role)), $role);
        }
        foreach (['CEO', 'FinancialDirector', 'AdministrativeCoordinator', 'TeamDirector', 'JuniorDistrictDirector', 'Consultant'] as $role) {
            $this->assertFalse(ClientContactVisibility::hidesClientIdentity($this->user($role)), $role);
        }
    }

    /** @dataProvider neverRolesWithTeam */
    public function test_coordenador_nao_recebe_nome_nif_nem_contacto_do_tomador(string $role): void
    {
        [$props, $row] = $this->atRisk($this->coordinator($role));

        $this->assertNull($row['holder_name']);
        $this->assertNull($row['nif']);
        $this->assertNull($row['client_name']);
        $this->assertNull($row['client_phone']);
        $this->assertPayloadCarriesNoClient($props);

        // A página sabe porquê — é isso que troca o «Só com atraso ou anulação».
        $this->assertTrue($props['clientDataHidden']);
    }

    /** @dataProvider neverRolesWithTeam */
    public function test_coordenador_nao_confirma_um_cliente_pesquisando_pelo_nif_ou_nome(string $role): void
    {
        $coordinator = $this->coordinator($role);

        // Âncora: o CEO encontra a apólice pelo NIF, por isso o termo é bom.
        [, $ceoRow] = $this->atRisk($this->ceo, ['search' => self::NIF]);
        $this->assertSame(self::NIF, $ceoRow['nif']);

        foreach ([self::NIF, 'QUINTELAX'] as $term) {
            $rows = $this->actingAs($coordinator)
                ->get(route('reminders.at-risk', ['search' => $term]))
                ->assertOk()
                ->viewData('page')['props']['policies']['data'];
            $this->assertCount(0, $rows, "a pesquisa por «{$term}» não pode devolver a apólice");
        }

        // O número da apólice continua a ser pesquisável — e sai limpo.
        [$props, $row] = $this->atRisk($coordinator, ['search' => self::NUMBER]);
        $this->assertNull($row['holder_name']);
        $this->assertNull($row['nif']);
        $this->assertPayloadCarriesNoClient($props);
    }

    public function test_consultor_continua_a_receber_nome_e_nif(): void
    {
        [$props, $row] = $this->atRisk($this->consultant);

        $this->assertSame(self::HOLDER, $row['holder_name']);
        $this->assertSame(self::NIF, $row['nif']);
        // Em atraso é razão para ligar: o telefone segue (LF-100307).
        $this->assertSame(self::PHONE, $row['client_phone']);
        $this->assertFalse($props['clientDataHidden']);
    }

    public function test_ceo_continua_a_receber_tudo(): void
    {
        [$props, $row] = $this->atRisk($this->ceo);

        $this->assertSame(self::HOLDER, $row['holder_name']);
        $this->assertSame(self::NIF, $row['nif']);
        $this->assertSame(self::HOLDER, $row['client_name']);
        $this->assertSame(self::PHONE, $row['client_phone']);
        $this->assertFalse($props['clientDataHidden']);
    }

    /** Diretora Financeira e Coordenadora Administrativa veem o cliente como antes. */
    public function test_financeira_e_administrativa_continuam_a_receber_nome_e_nif(): void
    {
        foreach (['FinancialDirector', 'AdministrativeCoordinator'] as $role) {
            // A Administrativa não está em SEE_ALL_ROLES nem tem equipa: a linha entra-lhe pela carteira.
            $viewer = $this->withRowInScope($this->user($role));
            [$props, $row] = $this->atRisk($viewer);

            $this->assertSame(self::HOLDER, $row['holder_name'], $role);
            $this->assertSame(self::NIF, $row['nif'], $role);
            $this->assertSame(self::PHONE, $row['client_phone'], $role);
            $this->assertFalse($props['clientDataHidden'], $role);
        }
    }

    /** DE e DDJ (chefias de estrutura, fora de NEVER_ROLES) ficam iguais. */
    public function test_de_e_ddj_continuam_a_receber_nome_e_nif_e_a_pesquisar_por_nif(): void
    {
        foreach (['TeamDirector', 'JuniorDistrictDirector'] as $role) {
            $viewer = $this->withRowInScope($this->user($role));
            [$props, $row] = $this->atRisk($viewer, ['search' => self::NIF]);

            $this->assertSame(self::HOLDER, $row['holder_name'], $role);
            $this->assertSame(self::NIF, $row['nif'], $role);
            $this->assertFalse($props['clientDataHidden'], $role);
        }
    }

    /** @return array{0: array, 1: ?array} [resultado da ferramenta, linha da apólice] */
    private function mida(User $viewer, string $tool, array $args): array
    {
        $raw = app(MidaToolRegistry::class)->execute($tool, $args, $viewer);
        $this->assertTrue($raw['ok'], $raw['content'] ?? '');
        // O que o modelo lê é a string `content`; é essa que se varre.
        $result = ['content' => $raw['content'], 'data' => json_decode($raw['content'], true)];
        $rows = $result['data']['policies'] ?? $result['data']['results'] ?? [];

        return [$result, collect($rows)->firstWhere('policy_number', self::NUMBER)];
    }

    /**
     * A regra do repo: a Mida segue o que a plataforma oferece. A página já não
     * dá o tomador a um Coordenador; as ferramentas de risco também não.
     *
     * @dataProvider neverRolesWithTeam
     */
    public function test_mida_nao_da_o_tomador_a_quem_nao_ve_o_cliente(string $role): void
    {
        $coordinator = $this->coordinator($role);

        // Âncora: a mesma ferramenta, ao CEO, dá o tomador e encontra-o pelo NIF.
        [, $ceoRow] = $this->mida($this->ceo, 'list_at_risk_policies', ['card' => 'overdue']);
        $this->assertSame(self::HOLDER, $ceoRow['holder']);
        [, $ceoHit] = $this->mida($this->ceo, 'search_policy_holder', ['query' => self::NIF]);
        $this->assertSame(self::HOLDER, $ceoHit['holder']);

        [$list, $row] = $this->mida($coordinator, 'list_at_risk_policies', ['card' => 'overdue']);
        $this->assertIsArray($row, 'a apólice tem de chegar à lista da Mida');
        $this->assertSame(45, $row['days_overdue']);
        $this->assertNull($row['holder']);
        $this->assertArrayHasKey('client_data', $list['data']);

        foreach ([self::NIF, 'QUINTELAX'] as $term) {
            [$search] = $this->mida($coordinator, 'search_policy_holder', ['query' => $term]);
            $this->assertSame(0, $search['data']['total_matching'], "a pesquisa da Mida por «{$term}» não pode casar");
        }
        [$byNumber, $hit] = $this->mida($coordinator, 'search_policy_holder', ['query' => self::NUMBER]);
        $this->assertIsArray($hit, 'o número da apólice continua a ser pesquisável');

        foreach ([$list, $byNumber] as $result) {
            foreach ([self::HOLDER, self::NIF, self::PHONE] as $planted) {
                $this->assertStringNotContainsString($planted, $result['content'], "«{$planted}» saiu pela Mida");
            }
        }
    }
}

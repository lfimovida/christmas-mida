<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Funding;
use App\Models\InsuranceType;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\Supervision;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100800 — o /ranking (RankingController) não tinha testes: o filtro de
 * período, o histórico de 12 meses, as regras de contagem e os separadores por
 * papel podiam regredir em silêncio. Relógio fixo em 15/06/2026.
 */
class RankingControllerTest extends TestCase
{
    use RefreshDatabase;

    private InsuranceType $type;

    private int $activeId;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::create(2026, 6, 15, 12, 0, 0));

        foreach (['Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'CEO', 'NationalCoordinator'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);
        $this->activeId = (PolicyStatus::firstWhere('slug', 'active')
            ?? PolicyStatus::forceCreate(['name' => 'Ativa', 'slug' => 'active']))->id;

        $this->type = InsuranceType::forceCreate([
            'business_sector_id' => 1, 'name' => 'Vida Teste', 'slug' => 'vida-teste', 'rv_code' => 'VT',
        ]);
    }

    private function person(string $role, string $name, ?User $supervisor = null): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'can_access_insurance' => true,
            'supervisor_id' => $supervisor?->id,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function policy(User $owner, string $startDate, float $api = 100, array $extra = []): Policy
    {
        return Policy::create(array_merge([
            'number' => 'RK/'.++$this->seq,
            'start_date' => $startDate,
            'cancel_date' => null,
            'is_reactivated' => false,
            'base_api' => $api,
            'complementary_api' => 0,
            'taxpayer_number' => '123456789',
            'insurance_type_id' => $this->type->id,
            'policy_status_id' => $this->activeId,
            'user_id' => $owner->id,
        ], $extra));
    }

    private function funding(User $owner, string $deedDate, float $amount): Funding
    {
        return Funding::create([
            'number' => 'FD/'.++$this->seq,
            'deed_date' => $deedDate,
            'deed_amount' => $amount,
            'user_id' => $owner->id,
        ]);
    }

    /** Inertia props of a first (full-page) visit to /ranking. */
    private function props(User $viewer, array $query = []): array
    {
        $response = $this->actingAs($viewer)->get(route('ranking.index', $query));
        $response->assertOk();

        return $response->viewData('page')['props'];
    }

    private function ceo(): User
    {
        return $this->person('CEO', 'Zé CEO');
    }

    private function names(array $rows): array
    {
        return array_column($rows, 'name');
    }

    public function test_t1_o_periodo_por_omissao_e_o_mes_corrente(): void
    {
        $c = $this->person('Consultant', 'Ana');
        $d = $this->person('Consultant', 'Bruno');
        $this->policy($c, '2026-06-10');
        $this->policy($d, '2026-05-31');

        $props = $this->props($this->ceo());

        $this->assertSame(2026, $props['filters']['year']);
        $this->assertSame(6, $props['filters']['month']);
        $this->assertSame(['Ana'], $this->names($props['general']['consultores']));
    }

    public function test_t2_um_mes_passado_e_as_fronteiras_do_mes(): void
    {
        $a = $this->person('Consultant', 'Ana');
        $b = $this->person('Consultant', 'Bruno');
        $c = $this->person('Consultant', 'Carla');
        $d = $this->person('Consultant', 'Duarte');
        $this->policy($a, '2026-06-10');
        $this->policy($b, '2026-05-31');
        // start_date é DATE: a hora não chega à BD, a fronteira é o dia.
        $this->policy($c, '2026-05-31');
        $this->policy($d, '2026-06-01');

        $may = $this->props($this->ceo(), ['year' => 2026, 'month' => 5]);
        $this->assertSame(['Bruno', 'Carla'], $this->names($may['general']['consultores']));

        $june = $this->props($this->ceo(), ['year' => 2026, 'month' => 6]);
        $this->assertSame(['Ana', 'Duarte'], $this->names($june['general']['consultores']));
    }

    public function test_t3_ano_inteiro(): void
    {
        $in1 = $this->person('Consultant', 'Ana');
        $in2 = $this->person('Consultant', 'Bruno');
        $out1 = $this->person('Consultant', 'Carla');
        $out2 = $this->person('Consultant', 'Duarte');
        $this->policy($in1, '2025-01-01');
        $this->policy($in2, '2025-12-31');
        $this->policy($out1, '2024-12-31');
        $this->policy($out2, '2026-01-01');

        foreach (['all', ''] as $month) {
            $props = $this->props($this->ceo(), ['year' => 2025, 'month' => $month]);

            $this->assertNull($props['filters']['month'], "month='{$month}'");
            $this->assertSame(['Ana', 'Bruno'], $this->names($props['general']['consultores']), "month='{$month}'");
        }
    }

    public function test_t4_entradas_fora_de_intervalo_sao_corrigidas(): void
    {
        foreach ([2027, 2021] as $year) {
            $props = $this->props($this->ceo(), ['year' => $year, 'month' => 3]);
            $this->assertSame(2026, $props['filters']['year'], "year={$year}");
            $this->assertSame(3, $props['filters']['month']);
        }

        foreach ([13, 0, 'abc'] as $month) {
            $props = $this->props($this->ceo(), ['year' => 2026, 'month' => $month]);
            $this->assertNull($props['filters']['month'], "month={$month}");
        }

        // O limite inferior (4 anos atrás) ainda é aceite.
        $this->assertSame(2022, $this->props($this->ceo(), ['year' => 2022])['filters']['year']);
        $this->assertSame([2026, 2025, 2024, 2023, 2022], $this->props($this->ceo())['years']);
    }

    public function test_t5_apolices_canceladas_nao_contam(): void
    {
        $ok = $this->person('Consultant', 'Ana');
        $cancelledDate = $this->person('Consultant', 'Bruno');
        $inactive = $this->person('Consultant', 'Carla');
        $laterCancel = $this->person('Consultant', 'Duarte');

        $this->policy($ok, '2026-06-05');
        // Importação Real Vida: cancel_date preenchida, estado ainda «ativa».
        $this->policy($cancelledDate, '2026-06-05', 100, ['cancel_date' => '2026-06-08']);
        $cancelled = PolicyStatus::forceCreate(['name' => 'Cancelada', 'slug' => 'cancelled']);
        $this->policy($inactive, '2026-06-05', 100, ['policy_status_id' => $cancelled->id]);
        // Caveat de 25/10: um cancelamento posterior retira a apólice também dos meses passados.
        $this->policy($laterCancel, '2026-05-05', 100, ['cancel_date' => '2026-06-08']);

        $june = $this->props($this->ceo(), ['year' => 2026, 'month' => 6]);
        $this->assertSame(['Ana'], $this->names($june['general']['consultores']));

        $may = $this->props($this->ceo(), ['year' => 2026, 'month' => 5]);
        $this->assertSame([], $may['general']['consultores']);
    }

    public function test_t6_financiamentos_contam_por_data_de_escritura_e_mostram_valores(): void
    {
        $a = $this->person('Consultant', 'Ana');
        $b = $this->person('Consultant', 'Bruno');
        $c = $this->person('Consultant', 'Carla');
        $this->funding($a, '2026-06-02', 1000.50);
        $this->funding($a, '2026-06-20', 500);
        $this->funding($b, '2026-05-31', 9999);
        $this->funding($c, '2026-06-30', 700);
        // Seguros em Junho não entram no ranking de financiamentos.
        $this->policy($b, '2026-06-03', 5000);

        $props = $this->props($this->ceo(), ['sector' => 'fundings', 'year' => 2026, 'month' => 6]);

        $rows = $props['general']['consultores'];
        $this->assertSame(['Ana', 'Carla'], $this->names($rows));
        $this->assertEqualsWithDelta(1500.50, $rows[0]['value'], 0.005);
        $this->assertEqualsWithDelta(700.0, $rows[1]['value'], 0.005);
        $this->assertFalse($props['filters']['hideValues']);

        // Em seguros o valor nunca chega ao cliente.
        $ins = $this->props($this->ceo(), ['year' => 2026, 'month' => 6]);
        $this->assertTrue($ins['filters']['hideValues']);
        $this->assertSame(['Bruno'], $this->names($ins['general']['consultores']));
        foreach ($ins['general']['consultores'] as $row) {
            $this->assertNull($row['value']);
        }

        // Sector desconhecido volta a seguros.
        $this->assertSame('insurances', $this->props($this->ceo(), ['sector' => 'x'])['filters']['sector']);
    }

    public function test_t7_estrutura_contra_individual(): void
    {
        $de = $this->person('TeamDirector', 'Diretor');
        $c1 = $this->person('Consultant', 'Ana', $de);
        $c2 = $this->person('Consultant', 'Bruno', $de);

        // Fundings: os valores chegam ao cliente (em seguros ficam a null).
        $this->funding($de, '2026-06-05', 100);
        $this->funding($c1, '2026-06-05', 300);
        $this->funding($c2, '2026-06-05', 50);

        $q = ['sector' => 'fundings', 'year' => 2026, 'month' => 6];

        $estrutura = $this->props($this->ceo(), $q + ['basis' => 'estrutura']);
        $this->assertEqualsWithDelta(450.0, $estrutura['general']['de'][0]['value'], 0.005);

        $individual = $this->props($this->ceo(), $q + ['basis' => 'individual']);
        $this->assertEqualsWithDelta(100.0, $individual['general']['de'][0]['value'], 0.005);
        $this->assertSame('individual', $individual['filters']['basis']);

        // Base desconhecida -> estrutura.
        $unknown = $this->props($this->ceo(), $q + ['basis' => 'x']);
        $this->assertSame('estrutura', $unknown['filters']['basis']);
        $this->assertEqualsWithDelta(450.0, $unknown['general']['de'][0]['value'], 0.005);

        // Consultores: mesma ordem nas duas bases.
        $this->assertSame(['Ana', 'Bruno'], $this->names($estrutura['general']['consultores']));
        $this->assertSame($estrutura['general']['consultores'], $individual['general']['consultores']);
    }

    public function test_t8_a_equipa_e_a_da_data_do_periodo(): void
    {
        $deA = $this->person('TeamDirector', 'Diretor A');
        $deB = $this->person('TeamDirector', 'Diretor B');
        $c = $this->person('Consultant', 'Ana', $deB);

        Supervision::create(['user_id' => $c->id, 'supervisor_id' => $deA->id, 'start_date' => '2026-01-01', 'end_date' => '2026-06-09']);
        Supervision::create(['user_id' => $c->id, 'supervisor_id' => $deB->id, 'start_date' => '2026-06-10', 'end_date' => null]);

        $this->funding($c, '2026-05-10', 200);
        $this->funding($c, '2026-06-20', 300);

        $may = $this->props($this->ceo(), ['sector' => 'fundings', 'year' => 2026, 'month' => 5]);
        $this->assertSame(['Diretor A'], $this->names($may['general']['de']));
        $this->assertEqualsWithDelta(200.0, $may['general']['de'][0]['value'], 0.005);

        $june = $this->props($this->ceo(), ['sector' => 'fundings', 'year' => 2026, 'month' => 6]);
        $this->assertSame(['Diretor B'], $this->names($june['general']['de']));
        $this->assertEqualsWithDelta(300.0, $june['general']['de'][0]['value'], 0.005);

        // O histórico usa a equipa do FIM de cada mês: com âncora em Julho, o
        // mês anterior (Junho) começa com A e acaba com B -> conta para B.
        $history = $this->props($this->ceo(), ['sector' => 'fundings', 'year' => 2026, 'month' => 7, 'history' => 1])['history'];
        $this->assertSame([2026, 6], [$history[0]['year'], $history[0]['month']]);
        $this->assertSame(['Diretor B'], $this->names($history[0]['de']));
    }

    public function test_t8b_a_estrutura_soma_a_arvore_toda(): void
    {
        // DDJ -> DE -> consultor: a estrutura do DDJ inclui o neto.
        $ddj = $this->person('JuniorDistrictDirector', 'DDJ');
        $de = $this->person('TeamDirector', 'Diretor', $ddj);
        $c = $this->person('Consultant', 'Ana', $de);
        $this->funding($ddj, '2026-06-05', 10);
        $this->funding($de, '2026-06-05', 100);
        $this->funding($c, '2026-06-05', 1000);

        $props = $this->props($this->ceo(), ['sector' => 'fundings', 'year' => 2026, 'month' => 6]);
        $this->assertEqualsWithDelta(1110.0, $props['general']['ddj'][0]['value'], 0.005);
        $this->assertEqualsWithDelta(1100.0, $props['general']['de'][0]['value'], 0.005);
    }

    public function test_t9_quem_esta_a_zero_sai_e_os_empates_vao_por_nome(): void
    {
        $zed = $this->person('Consultant', 'Zélia');
        $bea = $this->person('Consultant', 'Beatriz');
        $ana = $this->person('Consultant', 'Ana');
        $top = $this->person('Consultant', 'Top');
        $this->person('Consultant', 'Sem Produção');
        $zero = $this->person('Consultant', 'Zero');

        foreach ([$zed, $bea, $ana] as $u) {
            $this->funding($u, '2026-06-05', 100);
        }
        $this->funding($top, '2026-06-05', 900);
        $this->funding($zero, '2026-06-05', 0);

        $props = $this->props($this->ceo(), ['sector' => 'fundings']);
        $rows = $props['general']['consultores'];

        // Só 3 linhas na vista geral; a lista completa tem Top, Ana, Beatriz, Zélia.
        $this->assertSame(['Top', 'Ana', 'Beatriz'], $this->names($rows));
        $this->assertSame([1, 2, 3], array_column($rows, 'rank'));

        // A quarta linha só se vê no histórico/posição própria: Zélia é 4.ª.
        $viewer = $zed;
        $mine = $this->props($viewer, ['sector' => 'fundings']);
        $this->assertSame(4, $mine['viewer']['row']['rank']);
        $this->assertNotContains('Sem Produção', $this->names($rows));
        $this->assertNotContains('Zero', $this->names($rows));

        // Fora do Top 3 o assert acima não protege nada: quem está a zero
        // não tem posição própria (se contasse, seria o 5.º).
        $this->assertNull($this->props($zero, ['sector' => 'fundings'])['viewer']['row']);
    }

    public function test_t10_separadores_por_papel(): void
    {
        $this->assertSame(['consultores'], $this->props($this->person('Consultant', 'C1'))['allowedTabs']);
        $this->assertSame(['de', 'consultores'], $this->props($this->person('TeamDirector', 'DE1'))['allowedTabs']);
        $this->assertSame(['ddj', 'de', 'consultores'], $this->props($this->person('JuniorDistrictDirector', 'DDJ1'))['allowedTabs']);
        $this->assertSame(['ddj', 'de', 'consultores'], $this->props($this->ceo())['allowedTabs']);

        $consultant = $this->props($this->person('Consultant', 'C2'), ['tab' => 'ddj']);
        $this->assertFalse($consultant['filters']['basisAvailable']);
        $this->assertNull($consultant['filters']['tab']);
        $this->assertSame(['consultores'], array_keys($consultant['general']));

        $de = $this->props($this->person('TeamDirector', 'DE2'), ['tab' => 'de']);
        $this->assertTrue($de['filters']['basisAvailable']);
        $this->assertSame('de', $de['filters']['tab']);
    }

    public function test_t11_a_posicao_do_proprio(): void
    {
        $others = [];
        foreach ([['Alfa', 900], ['Beta', 800], ['Gama', 700], ['Delta', 600]] as [$n, $v]) {
            $others[] = $this->person('Consultant', $n);
            $this->funding(end($others), '2026-06-05', $v);
        }
        $me = $this->person('Consultant', 'Eu');
        $this->funding($me, '2026-06-05', 500);

        $props = $this->props($me, ['sector' => 'fundings']);
        $this->assertCount(3, $props['general']['consultores']);
        $this->assertSame('consultores', $props['viewer']['tab']);
        $this->assertSame(5, $props['viewer']['row']['rank']);
        $this->assertSame($me->id, $props['viewer']['row']['id']);

        // Sem produção: o contrato é viewer.row = null.
        $idle = $this->person('Consultant', 'Parado');
        $props = $this->props($idle, ['sector' => 'fundings']);
        $this->assertSame('consultores', $props['viewer']['tab']);
        $this->assertNull($props['viewer']['row']);

        // Em seguros a linha do próprio também não leva o valor (API) ao cliente.
        $this->policy($me, '2026-06-05', 250);
        $props = $this->props($me);
        $this->assertTrue($props['filters']['hideValues']);
        $this->assertSame(1, $props['viewer']['row']['rank']);
        $this->assertArrayHasKey('value', $props['viewer']['row']);
        $this->assertNull($props['viewer']['row']['value']);

        // CEO não está em nenhum ranking.
        $props = $this->props($this->ceo(), ['sector' => 'fundings']);
        $this->assertNull($props['viewer']['tab']);
        $this->assertNull($props['viewer']['row']);
    }

    public function test_t12_historico_dos_12_meses_anteriores_a_pedido(): void
    {
        $c = $this->person('Consultant', 'Ana');
        $this->person('Consultant', 'Bruno');
        foreach (['Ana', 'B', 'C', 'D'] as $i => $name) {
            if ($i > 0) {
                $u = $this->person('Consultant', $name.'x');
                $this->funding($u, '2026-05-10', 100 + $i);
            }
        }
        $this->funding($c, '2026-05-12', 500);

        $this->assertNull($this->props($this->ceo(), ['year' => 2026, 'month' => 6])['history']);

        $q = ['sector' => 'fundings', 'year' => 2026, 'month' => 6, 'history' => 1];
        $history = $this->props($this->ceo(), $q)['history'];

        $this->assertCount(12, $history);
        $this->assertSame('Maio 2026', $history[0]['label']);
        $this->assertSame('Junho 2025', $history[11]['label']);
        $this->assertSame([2026, 5], [$history[0]['year'], $history[0]['month']]);

        foreach ($history as $entry) {
            $this->assertEqualsCanonicalizing(['year', 'month', 'label', 'ddj', 'de', 'consultores'], array_keys($entry));
            $this->assertLessThanOrEqual(3, count($entry['consultores']));
        }
        // Maio tem 4 produtores mas só 3 linhas, a primeira é a Ana.
        $this->assertCount(3, $history[0]['consultores']);
        $this->assertSame('Ana', $history[0]['consultores'][0]['name']);

        // Só os separadores permitidos.
        $own = $this->props($this->person('Consultant', 'Solo'), $q)['history'];
        $this->assertEqualsCanonicalizing(['year', 'month', 'label', 'consultores'], array_keys($own[0]));

        // Ano inteiro: a âncora é o mês corrente.
        $all = $this->props($this->ceo(), ['sector' => 'fundings', 'year' => 2025, 'month' => 'all', 'history' => 1])['history'];
        $this->assertSame('Maio 2026', $all[0]['label']);
        $this->assertSame('Junho 2025', $all[11]['label']);
    }

    public function test_t13_o_coordenador_nacional_e_reencaminhado_para_a_pagina_inicial(): void
    {
        // BlockNationalCoordinator devolve redirect()->route('homepage'): 302.
        $coordinator = $this->person('NationalCoordinator', 'Coordenador');

        $this->actingAs($coordinator)->get(route('ranking.index'))
            ->assertStatus(302)
            ->assertRedirect(route('homepage'));
    }
}

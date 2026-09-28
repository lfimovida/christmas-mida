<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\FundingSimulationMap;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Fine\FineFieldMapper;
use App\Services\SimulationMapService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1150 — IMT + Imposto do Selo são um valor do CENÁRIO, não da coluna.
 *
 * Reportado pelo Francisco a 04/09: «Impostos normalmente deviam ser iguais em
 * todos os bancos e não assumiu». O código já assumia que não dependem do banco
 * (é por isso que têm linha própria — ver FineFieldMapper::SCENARIO_MAP_COLUMNS),
 * mas o valor era gravado por linha e só era preenchido a partir da FINE do
 * banco analisado: a FINE do BPI enchia a célula do BPI e deixava a CGD, o
 * Santander e as restantes em branco.
 *
 * O que NÃO propaga, e é deliberado: as DESPESAS da escritura (Custos
 * Contratuais / DPA). Essas são mesmo de cada banco, e a diferença entre
 * colunas é o que o mapa serve para mostrar.
 */
class SimMapImpostosEscrituraTest extends TestCase
{
    use RefreshDatabase;

    private User $cm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesSeeder::class);
        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $r) {
            Role::findOrCreate($r, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->cm = User::factory()->create();
        $this->cm->assignRole('CreditManager');
    }

    private function makeProcess(): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug' => 'funding-pending-validation',
                'name' => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $this->cm->id,
            'stage'              => 'Simulação banco',
            'priority'           => 'media',
            'number'             => 'TST-' . uniqid(),
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Habitação',
            'requested_capital' => 100000,
        ]);
        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name' => 'João Silva', 'email' => 'joao@teste.pt',
            'phone_number' => '912345678', 'first_holder' => true,
        ])->save();

        return $proposal->fresh();
    }

    /**
     * Uma coluna de banco na forma exata que buildSimMapPayload() emite.
     *
     * @param  array<string, string>  $expenses  células a sobrepor
     */
    private function bank(string $name, array $expenses = []): array
    {
        return [
            'name' => $name,
            'loan_amount' => '90000',
            'expenses' => array_merge([
                'valorAquisicao' => '100000', 'valorEmprestimo' => '90000',
                'prestacao' => '350,00€', 'duracao' => '30',
                'seguroVida' => '', 'seguroVidaFonte' => '', 'multirriscos' => '',
                'outrasObrigacoes' => '', 'custosOperacao' => '',
                'impostosEscritura' => '', 'impostosEscrituraProprio' => '',
                'despesasTotais' => '',
            ], $expenses),
            'rates' => ['spread' => '1,00', 'euribor' => '2,00', 'estruturaTaxa' => ''],
        ];
    }

    /** @param array<int, array> $banks */
    private function payload(array $banks, ?string $shared = null, array $extra = []): array
    {
        $scenario = ['name' => 'Cenário 1', 'type' => null, 'banks' => $banks];
        if ($shared !== null) {
            $scenario['impostos_escritura_comum'] = $shared;
        }

        return array_merge(['scenarios' => [$scenario]], $extra);
    }

    private function url(Proposal $p): string
    {
        return route('process.update-simulation-map', ['id' => $p->id]);
    }

    /**
     * bank => impostos_escritura, com a célula vazia normalizada para "".
     * (O ConvertEmptyStringsToNull do Laravel transforma uma célula vazia do
     * payload em NULL antes de chegar ao controlador — é assim desde sempre
     * para todas as células do mapa.)
     *
     * @return array<string, string>
     */
    private function taxes(Proposal $p): array
    {
        return FundingSimulationMap::where('proposal_id', $p->id)
            ->get()
            ->mapWithKeys(fn ($m) => [$m->bank_name => (string) $m->impostos_escritura])
            ->all();
    }

    /**
     * AC1 — escrever o IMT numa coluna preenche as restantes colunas do mesmo
     * cenário. O editor escreve o valor comum; o servidor materializa-o em
     * todas as linhas, e é por isso que o PDF, a página do cliente e o
     * FineReportWriter continuam a ler `impostos_escritura` sem saber da regra.
     */
    public function test_o_valor_comum_desce_a_todas_as_colunas_do_cenario(): void
    {
        $p = $this->makeProcess();

        $this->actingAs($this->cm)
            ->patchJson($this->url($p), $this->payload(
                [$this->bank('CGD'), $this->bank('BPI'), $this->bank('SANTANDER')],
                '8.500,00€'
            ))
            ->assertOk();

        $this->assertEquals(
            ['CGD' => '8.500,00€', 'BPI' => '8.500,00€', 'SANTANDER' => '8.500,00€'],
            $this->taxes($p)
        );

        // E o cenário passa a ter o valor comum, para o editor o voltar a ler.
        $scenarios = SimulationMapService::scenariosFor($p->fresh());
        $this->assertSame('8.500,00€', $scenarios[0]['impostos_escritura_comum']);
        $this->assertFalse($scenarios[0]['banks'][0]['impostos_escritura_proprio']);
    }

    /**
     * AC2 — alterar o valor numa coluna específica sobrepõe-se, e vê-se que
     * está diferente (`impostos_escritura_proprio`, que o editor mostra como
     * "valor próprio").
     */
    public function test_uma_coluna_com_valor_proprio_nao_segue_o_comum(): void
    {
        $p = $this->makeProcess();

        $this->actingAs($this->cm)
            ->patchJson($this->url($p), $this->payload([
                $this->bank('CGD'),
                $this->bank('BPI', [
                    'impostosEscritura' => '9.100,00€',
                    'impostosEscrituraProprio' => '1',
                ]),
                $this->bank('SANTANDER'),
            ], '8.500,00€'))
            ->assertOk();

        $this->assertEquals(
            ['CGD' => '8.500,00€', 'BPI' => '9.100,00€', 'SANTANDER' => '8.500,00€'],
            $this->taxes($p)
        );

        $banks = collect(SimulationMapService::scenariosFor($p->fresh())[0]['banks'])
            ->keyBy('bank_name');
        $this->assertTrue($banks['BPI']['impostos_escritura_proprio']);
        $this->assertFalse($banks['CGD']['impostos_escritura_proprio']);
    }

    /**
     * "Incluindo as colunas que forem acrescentadas depois": a coluna nova
     * chega sem valor de impostos e sai da gravação com o valor do cenário.
     */
    public function test_uma_coluna_acrescentada_depois_recebe_o_valor_comum(): void
    {
        $p = $this->makeProcess();

        $this->actingAs($this->cm)
            ->patchJson($this->url($p), $this->payload(
                [$this->bank('CGD'), $this->bank('BPI')],
                '8.500,00€'
            ))
            ->assertOk();

        $this->actingAs($this->cm)
            ->patchJson($this->url($p), $this->payload(
                [$this->bank('CGD'), $this->bank('BPI'), $this->bank('UCI')],
                '8.500,00€'
            ))
            ->assertOk();

        $this->assertSame('8.500,00€', $this->taxes($p)['UCI']);
    }

    /**
     * As DESPESAS da escritura continuam de cada banco. Se propagassem, todas
     * as colunas subiam por igual e desaparecia a diferença entre bancos — que
     * é a única coisa que um mapa de comparação existe para mostrar.
     */
    public function test_as_despesas_da_escritura_nao_propagam(): void
    {
        $p = $this->makeProcess();

        $this->actingAs($this->cm)
            ->patchJson($this->url($p), $this->payload([
                $this->bank('CGD', ['custosOperacao' => '915,00€', 'outrasObrigacoes' => '202,80€']),
                $this->bank('BPI'),
                $this->bank('SANTANDER'),
            ], '8.500,00€'))
            ->assertOk();

        $rows = FundingSimulationMap::where('proposal_id', $p->id)->get()->keyBy('bank_name');

        $this->assertSame('915,00€', $rows['CGD']->custos_operacao);
        $this->assertSame('202,80€', $rows['CGD']->outras_obrigacoes);
        foreach (['BPI', 'SANTANDER'] as $bank) {
            $this->assertSame('', (string) $rows[$bank]->custos_operacao,
                "as despesas de escritura do {$bank} não podem vir da coluna da CGD");
            $this->assertSame('', (string) $rows[$bank]->outras_obrigacoes,
                "os custos contratuais do {$bank} não podem vir da coluna da CGD");
        }
        // ... e os impostos, esses, são iguais nas três.
        $this->assertEquals(
            ['CGD' => '8.500,00€', 'BPI' => '8.500,00€', 'SANTANDER' => '8.500,00€'],
            $this->taxes($p)
        );
    }

    /**
     * O valor extraído de QUALQUER FINE do cenário alimenta a linha comum. Aqui
     * a FINE é do BPI (é o BPI que tem coluna quando ela é analisada) e o valor
     * aparece na CGD e no Santander — que é exatamente o que faltava.
     */
    public function test_o_valor_extraido_de_uma_fine_alimenta_todas_as_colunas(): void
    {
        $p = $this->makeProcess();

        // O que a extração da FINE do BPI produz para a linha dos impostos.
        $mapped = (new FineFieldMapper())->normalize([
            'mutuante_nome' => ['value' => 'Banco BPI', 'confidence' => 0.9],
            'cenarios' => [[
                'despesas_escritura' => ['value' => '915', 'confidence' => 0.8],
                'impostos_escritura' => ['value' => '8500', 'confidence' => 0.8],
            ]],
        ])['scenarios'][0]['mapped'];

        $fineTax = $mapped['impostosEscritura']['value'];
        $this->assertSame('8500,00€', $fineTax);

        // O editor aplica-a: os impostos vão para o valor COMUM do cenário e as
        // despesas de escritura ficam só na coluna do banco da FINE.
        $this->actingAs($this->cm)
            ->patchJson($this->url($p), $this->payload([
                $this->bank('CGD'),
                $this->bank('BPI', ['custosOperacao' => $mapped['custosOperacao']['value']]),
                $this->bank('SANTANDER'),
            ], $fineTax))
            ->assertOk();

        $this->assertEquals(
            ['CGD' => '8500,00€', 'BPI' => '8500,00€', 'SANTANDER' => '8500,00€'],
            $this->taxes($p)
        );

        $rows = FundingSimulationMap::where('proposal_id', $p->id)->get()->keyBy('bank_name');
        $this->assertSame('915,00€', $rows['BPI']->custos_operacao);
        $this->assertSame('', (string) $rows['CGD']->custos_operacao);
    }

    /**
     * "A mais recente ganha": a FINE seguinte (outro banco, outro valor)
     * substitui a linha comum e desce outra vez a todas as colunas.
     */
    public function test_a_fine_mais_recente_ganha_a_linha_comum(): void
    {
        $p = $this->makeProcess();
        $banks = [$this->bank('CGD'), $this->bank('BPI'), $this->bank('SANTANDER')];

        $this->actingAs($this->cm)->patchJson($this->url($p), $this->payload($banks, '8.500,00€'))->assertOk();
        $this->actingAs($this->cm)->patchJson($this->url($p), $this->payload($banks, '8.750,00€'))->assertOk();

        $this->assertEquals(
            ['CGD' => '8.750,00€', 'BPI' => '8.750,00€', 'SANTANDER' => '8.750,00€'],
            $this->taxes($p)
        );
    }

    /**
     * Nenhuma reescrita de dados: um mapa gravado ANTES do LF-1150 (payload sem
     * valor comum, o que um bundle antigo em cache ainda envia) mantém os
     * valores por coluna tal como estão. A propagação vale a partir da próxima
     * edição.
     */
    public function test_um_payload_sem_valor_comum_nao_toca_nas_colunas(): void
    {
        $p = $this->makeProcess();

        $this->actingAs($this->cm)
            ->patchJson($this->url($p), $this->payload([
                $this->bank('CGD', ['impostosEscritura' => '8.500,00€']),
                $this->bank('BPI'),
            ]))
            ->assertOk();

        $this->assertEquals(['CGD' => '8.500,00€', 'BPI' => ''], $this->taxes($p));
        $this->assertNull(SimulationMapService::scenariosFor($p->fresh())[0]['impostos_escritura_comum']);
    }

    /**
     * Um valor comum EM BRANCO também não apaga o que a coluna traz — é o
     * estado em que um mapa antigo chega ao servidor na primeira gravação
     * depois do deploy (o editor lê "sem valor comum" e reenvia as células como
     * estão). Limpar os impostos continua a ser possível: o editor limpa as
     * células, e são as células que chegam vazias.
     */
    public function test_um_valor_comum_vazio_nao_apaga_as_colunas(): void
    {
        $p = $this->makeProcess();

        $this->actingAs($this->cm)
            ->patchJson($this->url($p), $this->payload([
                $this->bank('CGD', ['impostosEscritura' => '8.500,00€']),
                $this->bank('BPI'),
            ], ''))
            ->assertOk();

        $this->assertEquals(['CGD' => '8.500,00€', 'BPI' => ''], $this->taxes($p));
    }

    /**
     * 08/09 — o editor voltou a tratar os impostos COLUNA A COLUNA (o Selo sobre
     * o crédito muda com o montante que cada banco aprova) e envia sempre o
     * valor comum VAZIO. O servidor tem de guardar cada célula tal e qual: três
     * bancos, três valores diferentes, nenhum a arrastar os outros.
     */
    public function test_editor_0809_valores_diferentes_por_coluna_persistem_tal_e_qual(): void
    {
        $p = $this->makeProcess();

        $this->actingAs($this->cm)
            ->patchJson($this->url($p), $this->payload([
                $this->bank('CGD', ['impostosEscritura' => '10.822,02€']),
                $this->bank('BPI', ['impostosEscritura' => '11.230,00€']),
                $this->bank('SANTANDER'),
            ], ''))
            ->assertOk();

        $this->assertEquals(
            ['CGD' => '10.822,02€', 'BPI' => '11.230,00€', 'SANTANDER' => ''],
            $this->taxes($p)
        );
        $scenarios = SimulationMapService::scenariosFor($p->fresh());
        $this->assertNull($scenarios[0]['impostos_escritura_comum']);
    }

    /**
     * Cenários diferentes têm valores comuns diferentes — a propagação é DENTRO
     * do cenário, nunca entre separadores.
     */
    public function test_a_propagacao_nao_atravessa_cenarios(): void
    {
        $p = $this->makeProcess();

        $this->actingAs($this->cm)
            ->patchJson($this->url($p), ['scenarios' => [
                [
                    'name' => 'Cenário 1', 'type' => 'mista',
                    'impostos_escritura_comum' => '8.500,00€',
                    'banks' => [$this->bank('CGD'), $this->bank('BPI')],
                ],
                [
                    'name' => 'Cenário 2', 'type' => 'fixa',
                    'impostos_escritura_comum' => '',
                    'banks' => [$this->bank('CGD'), $this->bank('BPI')],
                ],
            ]])
            ->assertOk();

        $scenarios = SimulationMapService::scenariosFor($p->fresh());
        $this->assertSame('8.500,00€', $scenarios[0]['impostos_escritura_comum']);
        $this->assertNull($scenarios[1]['impostos_escritura_comum']);
        foreach ($scenarios[0]['banks'] as $bank) {
            $this->assertSame('8.500,00€', $bank['impostos_escritura']);
        }
        foreach ($scenarios[1]['banks'] as $bank) {
            $this->assertSame('', (string) $bank['impostos_escritura']);
        }
    }
}

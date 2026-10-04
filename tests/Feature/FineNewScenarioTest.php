<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BankContact;
use App\Models\BankFine;
use App\Models\BusinessSector;
use App\Models\FineExtraction;
use App\Models\FundingProposal;
use App\Models\FundingSimulationMap;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Fine\FineReportWriter;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\SimulationMapService;
use App\Support\SimulationScenarioType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1467 — a caixa de conflito da FINE tem três saídas honestas:
 *  - Substituir (a versão atualizada da mesma FINE);
 *  - Nova coluna neste cenário (`new_offer`, o que o LF-100380 já fazia);
 *  - Novo cenário (`new_scenario`): outro caso do mesmo tipo de taxa, com tabela
 *    e nome próprios («Taxa mista 2»), identificado por uma `scenario_key`.
 *
 * Os cenários de sempre (chave NULL) comportam-se exatamente como antes; as
 * suites LF-100380 / LF-100181 / LF-343 provam-no sem alterações.
 */
class FineNewScenarioTest extends TestCase
{
    use RefreshDatabase;

    private User $gc;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        config(['services.fine.enabled' => true]);
        Storage::fake('private');
        Storage::fake('public');

        $this->gc = User::factory()->create();
        $this->gc->assignRole('CreditManager');
    }

    private function makeProposal(): Proposal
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

        return Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id' => $this->gc->id,
            'stage' => 'Novo',
            'priority' => 'media',
            'number' => 'TST-' . uniqid(),
        ]);
    }

    private function bank(string $name = 'Caixa Geral de Depósitos'): BankContact
    {
        return BankContact::firstOrCreate(['bank_name' => $name], ['email' => strtolower(substr($name, 0, 3)) . '@invalid.example']);
    }

    private function extraction(Proposal $p, string $file, ?string $type = 'mista'): FineExtraction
    {
        $path = "fines/{$p->id}/{$file}";
        Storage::disk('private')->put($path, '%PDF-1.4 ' . $file);

        return FineExtraction::create([
            'proposal_id' => $p->id,
            'status' => 'completed',
            'stored_path' => $path,
            'original_filename' => $file,
            'bank_name' => 'CGD',
            'extracted' => [],
            'confidence' => [],
            'mapped' => [],
            'scenarios' => $type === null ? [] : [['type' => $type, 'label' => SimulationScenarioType::label($type)]],
            'raw_response' => '{}',
        ]);
    }

    private function submit(Proposal $p, FineExtraction $e, array $extra = [], string $bankName = 'Caixa Geral de Depósitos')
    {
        $bank = $this->bank($bankName);

        return $this->actingAs($this->gc)->postJson(
            route('process.fines.submit-analysed', $p->id),
            $extra + ['extraction_id' => $e->id, 'bank_contact_id' => $bank->id, 'bank_name' => $bank->bank_name, 'scenario_type' => 'mista']
        );
    }

    private function withFirstFine(Proposal $p): BankFine
    {
        $this->submit($p, $this->extraction($p, 'cgd-aquisicao.pdf'))->assertOk();

        return BankFine::where('proposal_id', $p->id)->sole();
    }

    // ---- as três vias --------------------------------------------------------

    public function test_a_new_scenario_keeps_both_fines_in_separate_scenarios(): void
    {
        $p = $this->makeProposal();
        $first = $this->withFirstFine($p);

        $res = $this->submit($p, $this->extraction($p, 'cgd-obras.pdf'), ['fine_action' => 'new_scenario', 'scenario_name' => 'Taxa mista 2']);

        $res->assertOk();
        $key = $res->json('bank_fine.scenario_key');
        $this->assertNotEmpty($key);
        $this->assertSame([], $res->json('replaced_fine_ids'));
        $second = BankFine::findOrFail($res->json('bank_fine.id'));
        // Âncora: a FINE nova é a PRINCIPAL da CGD no cenário novo (sem offer_label),
        // com a chave; a primeira nem foi tocada.
        $this->assertSame($key, $second->scenario_key);
        $this->assertNull($second->offer_label);
        $this->assertSame('mista', $second->scenario_type);
        $this->assertNull($first->fresh()->scenario_key);
        Storage::disk('private')->assertExists($first->path);
        Storage::disk('private')->assertExists($second->path);
    }

    public function test_new_column_is_todays_new_offer_and_stays_in_the_same_scenario(): void
    {
        $p = $this->makeProposal();
        $first = $this->withFirstFine($p);

        $res = $this->submit($p, $this->extraction($p, 'cgd-obras.pdf'), ['fine_action' => 'new_offer', 'offer_label' => 'Aquisição + obras']);

        $res->assertOk();
        $this->assertSame('Caixa Geral de Depósitos – Aquisição + obras', $res->json('bank_fine.offer_label'));
        // Mesmo cenário: nenhuma chave.
        $this->assertNull($res->json('bank_fine.scenario_key'));
        $this->assertSame([null, null], BankFine::where('proposal_id', $p->id)->orderBy('id')->pluck('scenario_key')->all());
        $this->assertNotNull($first->fresh());
    }

    public function test_replace_still_replaces_only_the_chosen_fine(): void
    {
        $p = $this->makeProposal();
        $first = $this->withFirstFine($p);

        $res = $this->submit($p, $this->extraction($p, 'cgd-nova-versao.pdf'), ['fine_action' => 'replace', 'replace_fine_id' => $first->id]);

        $res->assertOk();
        $this->assertSame([$first->id], $res->json('replaced_fine_ids'));
        $this->assertNull(BankFine::find($first->id));
        $this->assertNull($res->json('bank_fine.scenario_key'));
        $this->assertSame(1, BankFine::where('proposal_id', $p->id)->count());
    }

    public function test_without_a_choice_the_conflict_is_still_refused(): void
    {
        $p = $this->makeProposal();
        $this->withFirstFine($p);

        $this->submit($p, $this->extraction($p, 'cgd-obras.pdf'))->assertStatus(409)->assertJsonPath('code', 'fine_conflict');
        $this->assertSame(1, BankFine::where('proposal_id', $p->id)->count());
    }

    public function test_a_new_scenario_needs_a_name(): void
    {
        $p = $this->makeProposal();
        $this->withFirstFine($p);

        $this->submit($p, $this->extraction($p, 'cgd-obras.pdf'), ['fine_action' => 'new_scenario'])
            ->assertStatus(422)->assertJsonValidationErrors('scenario_name');
        $this->submit($p, $this->extraction($p, 'cgd-obras2.pdf'), ['fine_action' => 'new_scenario', 'scenario_name' => str_repeat('x', 61)])
            ->assertStatus(422)->assertJsonValidationErrors('scenario_name');
        $this->assertSame(1, BankFine::where('proposal_id', $p->id)->count());
    }

    public function test_a_different_banks_fine_enters_the_new_scenario_and_conflicts_only_there(): void
    {
        $p = $this->makeProposal();
        $this->withFirstFine($p);
        $this->baseMap($p);
        $key = $this->submit($p, $this->extraction($p, 'cgd-obras.pdf'), ['fine_action' => 'new_scenario', 'scenario_name' => 'Taxa mista 2'])
            ->json('bank_fine.scenario_key');

        // O BPI entra no cenário novo sem escolha nenhuma (o lugar dele está vazio)…
        $bpi = $this->submit($p, $this->extraction($p, 'bpi.pdf'), ['scenario_key' => $key], 'Banco BPI');
        $bpi->assertOk();
        $this->assertSame($key, $bpi->json('bank_fine.scenario_key'));
        // …e uma 2.ª FINE da CGD no cenário de sempre continua a ter conflito com a
        // primeira, não com a do cenário novo.
        $again = $this->submit($p, $this->extraction($p, 'cgd-3.pdf'));
        $again->assertStatus(409);
        $this->assertCount(1, $again->json('existing'));
        // E no cenário novo a CGD também conflita (com a FINE dela, não com a outra).
        $inNew = $this->submit($p, $this->extraction($p, 'cgd-4.pdf'), ['scenario_key' => $key]);
        $inNew->assertStatus(409);
        $this->assertCount(1, $inNew->json('existing'));
    }

    private function baseMap(Proposal $p): void
    {
        FundingSimulationMap::create(['proposal_id' => $p->id, 'scenario_index' => 0, 'scenario_type' => 'mista', 'bank_name' => 'CGD', 'prestacao' => '800,00']);
    }

    public function test_a_new_scenario_creates_its_tab_with_the_fine_in_the_same_request(): void
    {
        $p = $this->makeProposal();
        $this->withFirstFine($p);
        $this->baseMap($p);

        $res = $this->submit($p, $this->extraction($p, 'cgd-obras.pdf'), ['fine_action' => 'new_scenario', 'scenario_name' => 'Aquisição + obras']);

        $res->assertOk();
        $key = $res->json('bank_fine.scenario_key');
        $this->assertSame($key, $res->json('scenario.key'));
        $this->assertSame('Aquisição + obras', $res->json('scenario.name'));
        // O separador existe sem nenhum autosave: chave, nome, banco e FINE de origem.
        $scenarios = SimulationMapService::scenariosFor($p);
        $this->assertCount(2, $scenarios);
        $this->assertSame($key, $scenarios[1]['key']);
        $this->assertSame('Aquisição + obras', $scenarios[1]['type_label']);
        $this->assertSame((int) $res->json('bank_fine.id'), (int) $scenarios[1]['banks'][0]['source_bank_fine_id']);
        $this->assertSame((int) FundingSimulationMap::where('proposal_id', $p->id)->max('id'), $res->json('scenario.map_version'));
        // A FINE alimenta o separador novo.
        $this->assertSame(['Caixa Geral de Depósitos' => (int) $res->json('bank_fine.id')], SimulationMapService::finesForScenario($p, $scenarios[1]));
    }

    public function test_two_new_scenarios_with_the_same_name_get_distinct_names(): void
    {
        $p = $this->makeProposal();
        $this->withFirstFine($p);
        $this->baseMap($p);
        $this->submit($p, $this->extraction($p, 'a.pdf'), ['fine_action' => 'new_scenario', 'scenario_name' => 'Obras'])->assertOk();
        $second = $this->submit($p, $this->extraction($p, 'b.pdf'), ['fine_action' => 'new_scenario', 'scenario_name' => ' obras ']);

        $second->assertOk();
        $this->assertSame('obras (2)', $second->json('scenario.name'));
    }

    public function test_a_target_key_the_saved_map_does_not_have_is_refused(): void
    {
        $p = $this->makeProposal();
        $this->baseMap($p);

        $res = $this->submit($p, $this->extraction($p, 'x.pdf'), ['scenario_key' => 'nonexistent']);

        $res->assertStatus(422);
        $this->assertSame(0, BankFine::where('proposal_id', $p->id)->count());
    }

    public function test_an_orphan_key_never_serves_a_base_column_and_the_next_save_makes_it_an_extra_offer(): void
    {
        $p = $this->makeProposal();
        $this->baseMap($p);
        $orphan = BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'CGD', 'scenario_type' => 'mista', 'scenario_key' => 'gone', 'path' => 'x/o.pdf']);

        // A coluna CGD do base tem números que esta FINE não produziu.
        $this->assertSame([], SimulationMapService::finesForScenario($p, SimulationMapService::scenariosFor($p)[0]));

        $this->actingAs($this->gc)->patchJson(route('process.update-simulation-map', ['id' => $p->id]), $this->mapPayload([['name' => '', 'type' => 'mista', 'key' => null, 'banks' => ['CGD']]]))->assertOk();
        $this->assertNull($orphan->fresh()->scenario_key);
        $this->assertSame('CGD – Outro cenário', $orphan->fresh()->offer_label);
    }

    public function test_the_name_of_an_extra_tab_is_never_blank_nor_a_duplicate_on_autosave(): void
    {
        $p = $this->makeProposal();
        $url = route('process.update-simulation-map', ['id' => $p->id]);
        $this->actingAs($this->gc)->patchJson($url, $this->mapPayload([
            ['name' => '', 'type' => 'mista', 'key' => null, 'banks' => ['CGD']],
            ['name' => '', 'type' => 'mista', 'key' => 'k1', 'banks' => ['CGD']],
            ['name' => 'Taxa mista', 'type' => 'mista', 'key' => 'k2', 'banks' => ['CGD']],
        ]))->assertOk();

        // Vazio = «<tipo> <n>», nunca o rótulo do base; «Taxa mista» é o base e leva sufixo.
        // («Taxa mista (2)» normaliza igual a «Taxa mista 2», já tomado: (3).)
        $this->assertSame(['Taxa mista 2', 'Taxa mista (3)'], array_slice(array_column(SimulationMapService::scenariosFor($p), 'type_label'), 1));
    }

    public function test_the_autosave_returns_the_names_it_corrected_so_the_editor_shows_them(): void
    {
        $p = $this->makeProposal();
        $res = $this->actingAs($this->gc)->patchJson(route('process.update-simulation-map', ['id' => $p->id]), $this->mapPayload([
            ['name' => '', 'type' => 'mista', 'key' => null, 'banks' => ['CGD']],
            ['name' => 'Obras', 'type' => 'mista', 'key' => 'k1', 'banks' => ['CGD']],
            ['name' => 'obras ', 'type' => 'mista', 'key' => 'k2', 'banks' => ['CGD']],
        ]))->assertOk();

        $this->assertSame(['k2' => 'obras (2)'], $res->json('scenario_names'));
    }

    public function test_a_new_scenario_named_like_the_base_tab_gets_a_suffix(): void
    {
        $p = $this->makeProposal();
        $this->withFirstFine($p);
        $this->baseMap($p);

        $res = $this->submit($p, $this->extraction($p, 'b.pdf'), ['fine_action' => 'new_scenario', 'scenario_name' => 'taxa mista']);

        $res->assertOk();
        $this->assertSame('taxa mista (2)', $res->json('scenario.name'));
    }

    public function test_a_new_scenario_on_a_process_without_a_saved_map_saves_the_base_and_the_new_tab(): void
    {
        $p = $this->makeProposal();
        $first = $this->withFirstFine($p);

        $res = $this->submit($p, $this->extraction($p, 'b.pdf'), ['fine_action' => 'new_scenario', 'scenario_name' => 'Obras']);

        $res->assertOk();
        $scenarios = SimulationMapService::scenariosFor($p);
        $this->assertSame([null, $res->json('scenario.key')], array_column($scenarios, 'key'));
        $this->assertSame(0, $res->json('scenario.base_version'));
        $this->assertSame((int) FundingSimulationMap::where('proposal_id', $p->id)->max('id'), $res->json('scenario.map_version'));
        // Cada FINE no seu cenário: a nova nunca cai no base ao lado da primeira.
        $this->assertSame([$first->id], array_values(SimulationMapService::finesForScenario($p, $scenarios[0])));
        $this->assertSame([(int) $res->json('bank_fine.id')], array_values(SimulationMapService::finesForScenario($p, $scenarios[1])));
    }

    public function test_a_new_scenario_reports_the_version_before_its_tab_and_a_stale_token_still_conflicts(): void
    {
        $p = $this->makeProposal();
        $this->withFirstFine($p);
        $this->baseMap($p);
        $url = route('process.update-simulation-map', ['id' => $p->id]);
        // A GC A carregou esta versão; a GC B grava depois dela.
        $staleA = (int) FundingSimulationMap::where('proposal_id', $p->id)->max('id');
        $this->actingAs($this->gc)->patchJson($url, $this->mapPayload([['name' => '', 'type' => 'mista', 'key' => null, 'banks' => ['CGD', 'BPI']]]) + ['base_version' => $staleA])->assertOk();
        $afterB = (int) FundingSimulationMap::where('proposal_id', $p->id)->max('id');

        $res = $this->submit($p, $this->extraction($p, 'b.pdf'), ['fine_action' => 'new_scenario', 'scenario_name' => 'Obras']);

        // A versão de antes do separador é a de B, não a de A: o editor de A não a adota.
        $this->assertSame($afterB, $res->json('scenario.base_version'));
        $this->assertNotSame($staleA, $res->json('scenario.base_version'));
        // E o autosave de A com o seu token continua a dar 409 (não apaga o BPI de B).
        $this->actingAs($this->gc)->patchJson($url, $this->mapPayload([['name' => '', 'type' => 'mista', 'key' => null, 'banks' => ['CGD']]]) + ['base_version' => $staleA])
            ->assertStatus(409);
        $this->assertTrue(FundingSimulationMap::where('proposal_id', $p->id)->where('bank_name', 'BPI')->exists());
    }

    // ---- nome editável e persistido, nos separadores -------------------------

    private function mapPayload(array $scenarios): array
    {
        return ['scenarios' => array_map(fn ($s) => array_merge($s, ['impostos_escritura_comum' => '', 'banks' => array_map(fn ($b) => [
            'name' => $b,
            'loan_amount' => '90000',
            'expenses' => ['valorAquisicao' => '100000', 'valorEmprestimo' => '90000', 'prestacao' => '350,00', 'duracao' => '30', 'despesasTotais' => '350,00'],
            'rates' => ['spread' => '1,00', 'euribor' => '2,00'],
        ], $s['banks'])]), $scenarios)];
    }

    public function test_the_scenario_key_and_a_renamed_name_survive_the_autosave(): void
    {
        $p = $this->makeProposal();
        $url = route('process.update-simulation-map', ['id' => $p->id]);
        $scenarios = [
            ['name' => '', 'type' => 'mista', 'key' => null, 'banks' => ['CGD']],
            ['name' => 'Taxa mista 2', 'type' => 'mista', 'key' => 'abc123', 'banks' => ['CGD']],
        ];
        $this->actingAs($this->gc)->patchJson($url, $this->mapPayload($scenarios))->assertOk();

        $rows = SimulationMapService::scenariosFor($p);
        $this->assertSame([null, 'abc123'], array_column($rows, 'key'));
        $this->assertSame([null, 'Taxa mista 2'], array_column($rows, 'name'));
        // O cenário extra mostra o NOME; o de sempre, o tipo.
        $this->assertSame(['Taxa mista', 'Taxa mista 2'], array_column($rows, 'type_label'));

        // Renomear mais tarde: a mesma chave, outro nome.
        $scenarios[1]['name'] = 'Aquisição + obras';
        $this->actingAs($this->gc)->patchJson($url, $this->mapPayload($scenarios))->assertOk();
        $rows = SimulationMapService::scenariosFor($p);
        $this->assertSame('abc123', $rows[1]['key']);
        $this->assertSame('Aquisição + obras', $rows[1]['type_label']);
    }

    public function test_deleting_a_scenario_tab_sends_its_fines_back_to_the_base_scenario(): void
    {
        $p = $this->makeProposal();
        $url = route('process.update-simulation-map', ['id' => $p->id]);
        $scenarios = [
            ['name' => '', 'type' => 'mista', 'key' => null, 'banks' => ['CGD']],
            ['name' => 'Taxa mista 2', 'type' => 'mista', 'key' => 'k2', 'banks' => ['CGD', 'BPI', 'BCP']],
        ];
        $this->actingAs($this->gc)->patchJson($url, $this->mapPayload($scenarios))->assertOk();
        $ids = [];
        foreach (['CGD', 'BPI', 'BCP'] as $bank) {
            $ids[] = BankFine::create(['proposal_id' => $p->id, 'bank_name' => $bank, 'scenario_type' => 'mista', 'scenario_key' => 'k2', 'path' => "x/{$bank}.pdf"])->id;
        }
        // Âncora: antes de apagar, o base não vê nenhuma.
        $this->assertSame([], SimulationMapService::finesForScenario($p, SimulationMapService::scenariosFor($p)[0]));

        // A GC apaga o separador: o autosave seguinte já não o traz.
        $this->actingAs($this->gc)->patchJson($url, $this->mapPayload([
            ['name' => '', 'type' => 'mista', 'key' => null, 'banks' => ['CGD', 'BPI', 'BCP']],
        ]))->assertOk();

        $this->assertSame([null, null, null], BankFine::whereIn('id', $ids)->orderBy('id')->pluck('scenario_key')->all());
        // Voltam como ofertas extra «<banco> – <cenário>», nunca como a principal
        // das colunas do base (escritas sem FINE): o base não lhes serve nenhuma.
        $this->assertSame(['CGD – Taxa mista 2', 'BPI – Taxa mista 2', 'BCP – Taxa mista 2'], BankFine::whereIn('id', $ids)->orderBy('id')->pluck('offer_label')->all());
        $base = SimulationMapService::scenariosFor($p)[0];
        $this->assertSame([], SimulationMapService::finesForScenario($p, $base));
        // E a lista «FINEs submetidas» já não as marca como de um cenário extra.
        $this->assertSame([], array_filter(BankFine::whereIn('id', $ids)->pluck('scenario_key')->all()));
    }

    /** Um banco no payload do autosave, com números (ou vazio) e a FINE de origem. */
    private function payloadBank(string $name, ?int $sourceFineId = null, bool $withValues = true): array
    {
        $expenses = $withValues
            ? ['valorAquisicao' => '100000', 'valorEmprestimo' => '90000', 'prestacao' => '350,00', 'seguroVida' => '40,00', 'multirriscos' => '20,00', 'duracao' => '30', 'despesasTotais' => '350,00']
            : ['valorAquisicao' => '100000', 'prestacao' => ''];
        if ($sourceFineId !== null) {
            $expenses['sourceBankFineId'] = (string) $sourceFineId;
        }

        return ['name' => $name, 'expenses' => $expenses, 'rates' => $withValues ? ['spread' => '1,00', 'euribor' => '2,00'] : ['spread' => '']];
    }

    /**
     * Revisão B r2 HIGH: o base tem a FINE principal da CGD (aquisição); o cenário
     * extra «Obras» tem outra da CGD e uma do BPI. Apagar «Obras» não pode trocar
     * a FINE que o cliente abre na coluna CGD do base.
     */
    public function test_deleting_a_tab_whose_fine_collides_with_the_base_main_keeps_the_main_and_adds_an_extra_column(): void
    {
        $p = $this->makeProposal();
        $url = route('process.update-simulation-map', ['id' => $p->id]);
        $main = BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'Caixa Geral de Depósitos', 'scenario_type' => 'mista', 'path' => 'x/aq.pdf']);
        $obras = BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'Caixa Geral de Depósitos', 'scenario_type' => 'mista', 'scenario_key' => 'k2', 'path' => 'x/ob.pdf']);
        $bpi = BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'BPI', 'scenario_type' => 'mista', 'scenario_key' => 'k2', 'path' => 'x/bpi.pdf']);
        $this->actingAs($this->gc)->patchJson($url, ['scenarios' => [
            ['name' => '', 'type' => 'mista', 'key' => null, 'impostos_escritura_comum' => '', 'banks' => [$this->payloadBank('CGD', $main->id), $this->payloadBank('BPI', null, false)]],
            ['name' => 'Obras', 'type' => 'mista', 'key' => 'k2', 'impostos_escritura_comum' => '', 'banks' => [$this->payloadBank('CGD', $obras->id), $this->payloadBank('BPI', $bpi->id)]],
        ]])->assertOk();

        // A GC apaga «Obras».
        $res = $this->actingAs($this->gc)->patchJson($url, ['scenarios' => [
            ['name' => '', 'type' => 'mista', 'key' => null, 'impostos_escritura_comum' => '', 'banks' => [$this->payloadBank('CGD', $main->id), $this->payloadBank('BPI', null, false)]],
        ]])->assertOk();

        $this->assertEqualsCanonicalizing([$obras->id, $bpi->id], $res->json('returned_fine_ids'));
        // A principal continua a principal; a que volta é uma coluna extra com o nome do cenário.
        $this->assertNull($main->fresh()->offer_label);
        $this->assertNull($obras->fresh()->scenario_key);
        $this->assertSame('CGD – Obras', $obras->fresh()->offer_label);
        // O BPI também volta como oferta extra (nunca como a principal da coluna BPI vazia).
        $this->assertSame('BPI – Obras', $bpi->fresh()->offer_label);

        // As colunas das duas vêm com elas, com os valores e ligadas à FINE.
        $base = SimulationMapService::scenariosFor($p)[0];
        $this->assertSame(['CGD', 'BPI', 'CGD – Obras', 'BPI – Obras'], array_column($base['banks'], 'bank_name'));
        $this->assertSame(['CGD' => $main->id, 'CGD – Obras' => $obras->id, 'BPI – Obras' => $bpi->id], SimulationMapService::finesForScenario($p, $base));
        // O cliente: «Ver FINE» de cada coluna abre a SUA FINE; a coluna BPI vazia não tem link,
        // mas o BPI não é «ainda não enviou a FINE».
        $client = SimulationMapService::clientScenarios($p->fresh())['scenarios'];
        $this->assertSame(['CGD' => $main->id, 'CGD – Obras' => $obras->id, 'BPI – Obras' => $bpi->id], $client[0]['finesByBank']);
        $this->assertNotContains('BPI', array_keys($client[0]['finesByBank']));
    }

    /** Revisão A r3 MED-1: a coluna BPI do base foi escrita à mão (sem FINE). */
    public function test_a_returning_fine_that_does_not_collide_never_backs_a_hand_typed_base_column(): void
    {
        $p = $this->makeProposal();
        $url = route('process.update-simulation-map', ['id' => $p->id]);
        $bpi = BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'BPI', 'scenario_type' => 'mista', 'scenario_key' => 'k2', 'path' => 'x/bpi.pdf']);
        $obrasBpi = $this->payloadBank('BPI', $bpi->id);
        $obrasBpi['expenses']['prestacao'] = '999,00';
        $this->actingAs($this->gc)->patchJson($url, ['scenarios' => [
            ['name' => '', 'type' => 'mista', 'key' => null, 'impostos_escritura_comum' => '', 'banks' => [$this->payloadBank('BPI')]],
            ['name' => 'Obras', 'type' => 'mista', 'key' => 'k2', 'impostos_escritura_comum' => '', 'banks' => [$obrasBpi]],
        ]])->assertOk();
        $before = SimulationMapService::clientScenarios($p->fresh())['scenarios'][0]['finesByBank'];

        $this->actingAs($this->gc)->patchJson($url, ['scenarios' => [
            ['name' => '', 'type' => 'mista', 'key' => null, 'impostos_escritura_comum' => '', 'banks' => [$this->payloadBank('BPI')]],
        ]])->assertOk();

        $this->assertSame([], $before);
        $this->assertSame('BPI – Obras', $bpi->fresh()->offer_label);
        $this->assertNull($bpi->fresh()->scenario_key);
        $client = SimulationMapService::clientScenarios($p->fresh())['scenarios'][0];
        // A coluna escrita à mão continua sem FINE; a oferta que voltou é a sua coluna, com os seus números.
        $this->assertSame(['BPI – Obras' => $bpi->id], $client['finesByBank']);
        $copied = collect($client['banks'])->firstWhere('bank_name', 'BPI – Obras');
        $this->assertSame('999,00', $copied['prestacao']);
        $this->assertSame('350,00', collect($client['banks'])->firstWhere('bank_name', 'BPI')['prestacao']);
    }

    /**
     * Revisão A r4 MED: o autosave que apaga o separador devolve as colunas
     * copiadas; o editor junta-as e o autosave seguinte, com a versão nova,
     * leva-as — ficam. Também os impostos: os do separador apagado (LOW-1).
     */
    public function test_the_delete_response_carries_the_copied_columns_and_a_save_with_them_keeps_them(): void
    {
        $p = $this->makeProposal();
        $url = route('process.update-simulation-map', ['id' => $p->id]);
        $bpi = BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'BPI', 'scenario_type' => 'mista', 'scenario_key' => 'k2', 'path' => 'x/bpi.pdf']);
        $this->actingAs($this->gc)->patchJson($url, ['scenarios' => [
            ['name' => '', 'type' => 'mista', 'key' => null, 'impostos_escritura_comum' => '500,00', 'banks' => [$this->payloadBank('CGD')]],
            ['name' => 'Obras', 'type' => 'mista', 'key' => 'k2', 'impostos_escritura_comum' => '900,00', 'banks' => [$this->payloadBank('BPI', $bpi->id)]],
        ]])->assertOk();

        $res = $this->actingAs($this->gc)->patchJson($url, ['scenarios' => [
            ['name' => '', 'type' => 'mista', 'key' => null, 'impostos_escritura_comum' => '500,00', 'banks' => [$this->payloadBank('CGD')]],
        ]])->assertOk();

        $columns = $res->json('returned_columns');
        $this->assertCount(1, $columns);
        $this->assertSame('mista', $columns[0]['scenario_type']);
        $this->assertSame('BPI – Obras', $columns[0]['bank']['bank_name']);
        $this->assertSame($bpi->id, (int) $columns[0]['bank']['source_bank_fine_id']);
        $this->assertSame('350,00', $columns[0]['bank']['prestacao']);
        // Os impostos da coluna são os do separador «Obras», não o comum do base.
        $this->assertSame('900,00', $columns[0]['bank']['impostos_escritura']);
        $this->assertSame((int) FundingSimulationMap::where('proposal_id', $p->id)->max('id'), $res->json('version'));

        // O editor junta a coluna e grava logo a seguir com a versão nova: fica.
        $merged = $this->payloadBank('BPI – Obras', $bpi->id);
        $merged['expenses']['impostosEscritura'] = $columns[0]['bank']['impostos_escritura'];
        $this->actingAs($this->gc)->patchJson($url, ['base_version' => $res->json('version'), 'scenarios' => [
            ['name' => '', 'type' => 'mista', 'key' => null, 'impostos_escritura_comum' => '', 'banks' => [$this->payloadBank('CGD'), $merged]],
        ]])->assertOk();
        $base = SimulationMapService::scenariosFor($p)[0];
        $this->assertSame(['CGD', 'BPI – Obras'], array_column($base['banks'], 'bank_name'));
        $this->assertSame(['BPI – Obras' => $bpi->id], SimulationMapService::finesForScenario($p, $base));
    }

    public function test_a_returning_fine_without_values_in_the_deleted_tab_is_an_extra_offer_without_a_column(): void
    {
        $p = $this->makeProposal();
        $url = route('process.update-simulation-map', ['id' => $p->id]);
        $bpi = BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'BPI', 'scenario_type' => 'mista', 'scenario_key' => 'k2', 'path' => 'x/bpi.pdf']);
        $this->actingAs($this->gc)->patchJson($url, ['scenarios' => [
            ['name' => '', 'type' => 'mista', 'key' => null, 'impostos_escritura_comum' => '', 'banks' => [$this->payloadBank('CGD')]],
            ['name' => 'Obras', 'type' => 'mista', 'key' => 'k2', 'impostos_escritura_comum' => '', 'banks' => [$this->payloadBank('BPI', $bpi->id, false)]],
        ]])->assertOk();

        $this->actingAs($this->gc)->patchJson($url, ['scenarios' => [
            ['name' => '', 'type' => 'mista', 'key' => null, 'impostos_escritura_comum' => '', 'banks' => [$this->payloadBank('CGD')]],
        ]])->assertOk();

        $this->assertSame('BPI – Obras', $bpi->fresh()->offer_label);
        $this->assertSame(['CGD'], array_column(SimulationMapService::scenariosFor($p)[0]['banks'], 'bank_name'));
    }

    public function test_a_suffixed_name_is_never_suffixed_twice(): void
    {
        $p = $this->makeProposal();
        $this->withFirstFine($p);
        $this->baseMap($p);
        $this->submit($p, $this->extraction($p, 'a.pdf'), ['fine_action' => 'new_scenario', 'scenario_name' => 'taxa MISTA (2)'])->assertOk();

        $res = $this->submit($p, $this->extraction($p, 'b.pdf'), ['fine_action' => 'new_scenario', 'scenario_name' => 'Taxa mista (2)']);

        $this->assertSame('Taxa mista (3)', $res->json('scenario.name'));
    }

    public function test_a_returning_extra_column_with_a_taken_name_gets_a_suffix(): void
    {
        $p = $this->makeProposal();
        $url = route('process.update-simulation-map', ['id' => $p->id]);
        BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'CGD', 'scenario_type' => 'mista', 'path' => 'x/aq.pdf']);
        BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'CGD', 'scenario_type' => 'mista', 'offer_label' => 'CGD – Obras', 'path' => 'x/o1.pdf']);
        $back = BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'CGD', 'scenario_type' => 'mista', 'scenario_key' => 'k2', 'path' => 'x/o2.pdf']);
        $this->actingAs($this->gc)->patchJson($url, $this->mapPayload([
            ['name' => '', 'type' => 'mista', 'key' => null, 'banks' => ['CGD']],
            ['name' => 'Obras', 'type' => 'mista', 'key' => 'k2', 'banks' => ['CGD']],
        ]))->assertOk();

        $this->actingAs($this->gc)->patchJson($url, $this->mapPayload([['name' => '', 'type' => 'mista', 'key' => null, 'banks' => ['CGD']]]))->assertOk();

        $this->assertSame('CGD – Obras (2)', $back->fresh()->offer_label);
    }

    public function test_an_orphan_fine_never_takes_the_base_main_column_and_the_next_save_makes_it_an_extra_column(): void
    {
        $p = $this->makeProposal();
        $main = BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'CGD', 'scenario_type' => 'mista', 'path' => 'x/aq.pdf']);
        FundingSimulationMap::create(['proposal_id' => $p->id, 'scenario_index' => 0, 'scenario_type' => 'mista'] + $this->filled('CGD', ['source_bank_fine_id' => $main->id]));
        // Mais recente, com uma chave que o mapa gravado não tem.
        $orphan = BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'CGD', 'scenario_type' => 'mista', 'scenario_key' => 'gone', 'path' => 'x/o.pdf']);

        $this->assertSame(['CGD' => $main->id], SimulationMapService::finesForScenario($p, SimulationMapService::scenariosFor($p)[0]));

        $this->actingAs($this->gc)->patchJson(route('process.update-simulation-map', ['id' => $p->id]), ['scenarios' => [
            ['name' => '', 'type' => 'mista', 'key' => null, 'impostos_escritura_comum' => '', 'banks' => [$this->payloadBank('CGD', $main->id)]],
        ]])->assertOk();

        $this->assertNull($orphan->fresh()->scenario_key);
        $this->assertSame('CGD – Outro cenário', $orphan->fresh()->offer_label);
        $this->assertNull($main->fresh()->offer_label);
    }

    public function test_a_save_that_never_had_the_key_does_not_strip_a_fresh_new_scenario_fine(): void
    {
        // O autosave que começou antes de o separador existir não leva a chave: a
        // FINE do «Novo cenário» acabado de submeter não pode perdê-la.
        $p = $this->makeProposal();
        $url = route('process.update-simulation-map', ['id' => $p->id]);
        $fresh = BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'CGD', 'scenario_type' => 'mista', 'scenario_key' => 'novo', 'path' => 'x/n.pdf']);

        $this->actingAs($this->gc)->patchJson($url, $this->mapPayload([['name' => '', 'type' => 'mista', 'key' => null, 'banks' => ['CGD']]]))->assertOk();

        $this->assertSame('novo', $fresh->fresh()->scenario_key);
    }

    public function test_a_malformed_scenario_key_is_refused(): void
    {
        $p = $this->makeProposal();
        $scenarios = [['name' => 'X', 'type' => 'mista', 'key' => '../etc "x"', 'banks' => ['CGD']]];
        $this->actingAs($this->gc)->patchJson(route('process.update-simulation-map', ['id' => $p->id]), $this->mapPayload($scenarios))
            ->assertStatus(422);
    }

    // ---- cliente, relatório, Mida -------------------------------------------

    private function filled(string $name, array $extra = []): array
    {
        return $extra + ['bank_name' => $name, 'prestacao' => '800,00', 'duracao' => '30', 'seguro_vida' => '40,00', 'multirriscos' => '20,00'];
    }

    /** Dois cenários «Taxa mista»: o de sempre com a FINE A, o extra com a FINE B. */
    private function twoMistaScenarios(Proposal $p): array
    {
        $a = BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'CGD', 'scenario_type' => 'mista', 'path' => 'x/a.pdf']);
        $b = BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'CGD', 'scenario_type' => 'mista', 'scenario_key' => 'k2', 'path' => 'x/b.pdf']);
        FundingSimulationMap::create(['proposal_id' => $p->id, 'scenario_index' => 0, 'scenario_type' => 'mista']
            + $this->filled('CGD', ['source_bank_fine_id' => $a->id]));
        FundingSimulationMap::create(['proposal_id' => $p->id, 'scenario_index' => 1, 'scenario_type' => 'mista', 'scenario_key' => 'k2', 'scenario_name' => 'Taxa mista 2']
            + $this->filled('CGD', ['prestacao' => '950,00', 'source_bank_fine_id' => $b->id]));

        return [$a, $b];
    }

    public function test_each_scenario_resolves_only_its_own_fine(): void
    {
        $p = $this->makeProposal();
        [$a, $b] = $this->twoMistaScenarios($p);
        $scenarios = SimulationMapService::scenariosFor($p);

        $this->assertSame(['CGD' => $a->id], SimulationMapService::finesForScenario($p, $scenarios[0]));
        $this->assertSame(['CGD' => $b->id], SimulationMapService::finesForScenario($p, $scenarios[1]));
    }

    public function test_an_untyped_legacy_fine_serves_the_usual_scenario_but_never_an_extra_one(): void
    {
        $p = $this->makeProposal();
        $legacy = BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'CGD', 'scenario_type' => null, 'path' => 'x/legacy.pdf']);
        FundingSimulationMap::create(['proposal_id' => $p->id, 'scenario_index' => 0, 'scenario_type' => 'mista'] + $this->filled('CGD'));
        FundingSimulationMap::create(['proposal_id' => $p->id, 'scenario_index' => 1, 'scenario_type' => 'mista', 'scenario_key' => 'k2', 'scenario_name' => 'Taxa mista 2'] + $this->filled('CGD'));
        $scenarios = SimulationMapService::scenariosFor($p);

        $this->assertSame(['CGD' => $legacy->id], SimulationMapService::finesForScenario($p, $scenarios[0]));
        $this->assertSame([], SimulationMapService::finesForScenario($p, $scenarios[1]));
    }

    public function test_the_client_choice_page_gets_the_new_scenario_with_its_name_and_its_fine(): void
    {
        $p = $this->makeProposal();
        [$a, $b] = $this->twoMistaScenarios($p);
        $details = FundingProposal::create(['proposal_id' => $p->id, 'financing_type' => 'Aquisição', 'requested_capital' => 200000]);
        (new AccountHolder())->forceFill(['funding_proposal_id' => $details->id, 'name' => 'Teste', 'email' => 'e2e@invalid.example', 'phone_number' => '910000000', 'first_holder' => true])->save();
        $p->forceFill(['stage' => 'Simulação de Bancos Enviada', 'bank_choice_token' => 'tok-' . $p->id . str_repeat('x', 40), 'bank_choice_sent_at' => now(), 'bank_choice_scenario_index' => 0])->save();

        $client = SimulationMapService::clientScenarios($p->fresh(), 0)['scenarios'];

        $this->assertCount(2, $client);
        $this->assertSame(['Taxa mista', 'Taxa mista 2'], array_column($client, 'label'));
        $this->assertSame([$a->id], array_values($client[0]['finesByBank']));
        $this->assertSame([$b->id], array_values($client[1]['finesByBank']));
        // Os dois têm impressão digital diferente: o link enviado distingue-os.
        $this->assertNotSame(
            SimulationMapService::scenarioFingerprint($client[0]),
            SimulationMapService::scenarioFingerprint($client[1])
        );
        // E o cliente pode escolher o banco do cenário novo.
        $this->post(route('public.bank-choice.choose', ['token' => $p->bank_choice_token]), ['bank_name' => 'CGD', 'scenario_index' => 1])
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_the_report_and_mida_describe_the_new_scenario_by_its_name(): void
    {
        $p = $this->makeProposal();
        $this->twoMistaScenarios($p);

        $captured = new \stdClass();
        $provider = new class($captured) implements MidaProvider {
            public function __construct(private \stdClass $captured)
            {
            }

            public function chat(array $messages, array $tools = []): array
            {
                foreach ($messages as $m) {
                    if (($m['role'] ?? null) === 'user') {
                        $this->captured->user = $m['content'];
                    }
                }

                return ['content' => 'Na CGD a prestação mensal é de 950,00€.', 'tool_calls' => [], 'finish_reason' => 'stop', 'prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0];
            }

            public function name(): string
            {
                return 'fake-model';
            }
        };
        (new FineReportWriter($provider))->writeFor($p, 1);

        $this->assertStringContainsString('CENÁRIO APROVADO (fonte única dos números): Taxa mista 2', $captured->user);
    }

    public function test_legacy_scenarios_without_a_key_keep_their_type_label_even_with_a_stale_name(): void
    {
        $p = $this->makeProposal();
        FundingSimulationMap::create(['proposal_id' => $p->id, 'scenario_index' => 0, 'scenario_type' => 'mista', 'scenario_name' => 'Cenário 1']
            + $this->filled('CGD'));

        $s = SimulationMapService::scenariosFor($p)[0];

        $this->assertNull($s['key']);
        $this->assertSame('Taxa mista', $s['type_label']);
    }
}

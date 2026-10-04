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

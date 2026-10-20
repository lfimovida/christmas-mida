<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\FundingSimulationMap;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\SimulationMapService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Package AA — LF-100112: the filled simulation-map scenarios reach the CLIENT
 * on the public bank-choice page, not only the single scenario the GC had
 * active when it sent (bank_choice_scenario_index).
 *
 * Rules under test:
 *  - every FILLED scenario is surfaced; empty scenarios never are;
 *  - LF-1090: a scenario is labelled only when more than one is filled;
 *  - the GC still controls what is sent — bank_choice_scenario_index only picks
 *    the tab shown first, it never hides the others;
 *  - the client may pick a bank shown in ANY surfaced scenario.
 */
class BankChoiceScenariosTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'CreditManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');
    }

    /**
     * A funding process with a choice token and the given scenarios.
     *
     * @param  array<int, array{index:int, name?:string, type?:?string, banks:array<int, array<string,mixed>>}>  $scenarios
     * @param  ?array<int, string>  $banksWithFine  Which bank names get a FINE (LF-100234 requires one to be
     *     selectable). Null (default) gives every non-pseudo bank a FINE, so tests written before this gate
     *     existed keep exercising their own concern (value-less columns, pseudo-bank, scenario resolution, …)
     *     unaffected by it. Pass an explicit list (possibly empty) to test the FINE gate itself.
     */
    private function makeProcess(array $scenarios, int $sentIndex = 0, string $stage = 'Simulação de Bancos Enviada', ?array $banksWithFine = null): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $this->creditManager->id,
            'stage'              => $stage,
            'priority'           => 'media',
            'number'             => 'TST-' . uniqid(),
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Transferência',
            'requested_capital' => 100000,
        ]);

        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'João Silva',
            'email'               => 'joao@teste.pt',
            'phone_number'        => '912345678',
            'first_holder'        => true,
        ])->save();

        foreach ($scenarios as $sc) {
            foreach ($sc['banks'] as $bank) {
                FundingSimulationMap::create(array_merge([
                    'proposal_id'    => $proposal->id,
                    'scenario_index' => $sc['index'],
                    'scenario_name'  => $sc['name'] ?? null,
                    'scenario_type'  => $sc['type'] ?? null,
                ], $bank));
            }
        }

        $proposal->forceFill([
            'bank_choice_token'          => 'tok-' . $proposal->id . str_repeat('x', 40),
            'bank_choice_sent_at'        => now(),
            'bank_choice_scenario_index' => $sentIndex,
        ])->save();

        $banksToFine = $banksWithFine;
        if ($banksToFine === null) {
            $banksToFine = [];
            foreach ($scenarios as $sc) {
                foreach ($sc['banks'] as $bank) {
                    $name = trim((string) ($bank['bank_name'] ?? ''));
                    if ($name !== '' && \App\Support\BankNameMatcher::canonical($name) !== \App\Support\BankNameMatcher::PSEUDO_BANK) {
                        $banksToFine[] = $name;
                    }
                }
            }
        }
        foreach (array_unique($banksToFine) as $bankName) {
            \App\Models\BankFine::create([
                'proposal_id' => $proposal->id,
                'bank_name'   => $bankName,
                'path'        => 'test/fake-fine.pdf',
            ]);
        }

        return $proposal->fresh();
    }

    /**
     * A COMPARABLE bank column: every component of the recurring monthly total
     * (prestação + seguro de vida + multirriscos) is filled in, plus the term.
     * Anything less is not a comparison — see
     * test_a_scenario_with_no_comparable_column_is_not_published().
     */
    private function filledBank(string $name, string $prestacao = '350,00€'): array
    {
        return [
            'bank_name'    => $name,
            'prestacao'    => $prestacao,
            'duracao'      => '30',
            'seguro_vida'  => '40,00€',
            'multirriscos' => '20,00€',
        ];
    }

    // -- Surfacing ----------------------------------------------------------

    public function test_all_filled_scenarios_reach_the_client(): void
    {
        $proposal = $this->makeProcess([
            ['index' => 0, 'type' => 'fixa', 'banks' => [$this->filledBank('CGD'), $this->filledBank('BPI')]],
            ['index' => 1, 'type' => 'variavel_6m', 'banks' => [$this->filledBank('SANTANDER')]],
        ]);

        $this->get(route('public.bank-choice.show', ['token' => $proposal->bank_choice_token]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Public/BankChoice')
                ->has('scenarios', 2)
                // LF-1090: com mais do que um cenário, cada um é rotulado.
                ->where('scenarios.0.label', 'Taxa fixa')
                ->where('scenarios.1.label', 'Taxa variável 6 meses')
                ->where('defaultScenarioIndex', 0)
            );
    }

    /**
     * LF-100233 — o id da FINE de origem de cada coluna é proveniência interna:
     * a página pública (sem autenticação) recebe o banco e os valores, não o id.
     */
    public function test_the_source_fine_id_never_reaches_the_public_page(): void
    {
        $proposal = $this->makeProcess([
            ['index' => 0, 'type' => 'fixa', 'banks' => [$this->filledBank('CGD') + ['source_bank_fine_id' => 42]]],
        ]);

        $this->get(route('public.bank-choice.show', ['token' => $proposal->bank_choice_token]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                // Âncora: a coluna chega, com os valores.
                ->where('scenarios.0.banks.0.bank_name', 'CGD')
                ->where('scenarios.0.banks.0.prestacao', '350,00€')
                ->missing('scenarios.0.banks.0.source_bank_fine_id')
            );
    }

    public function test_a_single_filled_scenario_has_no_label_lf1090(): void
    {
        $proposal = $this->makeProcess([
            ['index' => 0, 'type' => 'fixa', 'banks' => [$this->filledBank('CGD'), $this->filledBank('BPI')]],
        ]);

        $this->get(route('public.bank-choice.show', ['token' => $proposal->bank_choice_token]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('scenarios', 1)
                // Um cenário único não é um "cenário" a nomear (LF-1090).
                ->where('scenarios.0.label', null)
                ->where('scenarioLabel', null)
            );
    }

    public function test_empty_scenarios_are_never_surfaced(): void
    {
        $proposal = $this->makeProcess([
            ['index' => 0, 'type' => 'fixa', 'banks' => [$this->filledBank('CGD')]],
            // Cenário vazio: só a coluna do banco, sem valores.
            ['index' => 1, 'type' => 'mista', 'banks' => [['bank_name' => 'BPI']]],
        ]);

        $this->get(route('public.bank-choice.show', ['token' => $proposal->bank_choice_token]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('scenarios', 1)
                ->where('scenarios.0.type', 'fixa')
                // Com um só cenário preenchido, volta a não haver rótulo.
                ->where('scenarios.0.label', null)
            );
    }

    public function test_default_scenario_index_is_a_position_not_the_raw_index(): void
    {
        // Índices NÃO contíguos (0 e 5) com o enviado = 5. defaultScenarioIndex
        // tem de ser a POSIÇÃO na lista (1), não o índice bruto (5) — só assim se
        // distingue posição de índice.
        $proposal = $this->makeProcess([
            ['index' => 0, 'type' => 'fixa', 'banks' => [$this->filledBank('CGD')]],
            ['index' => 5, 'type' => 'variavel_6m', 'banks' => [$this->filledBank('SANTANDER')]],
        ], sentIndex: 5);

        $this->get(route('public.bank-choice.show', ['token' => $proposal->bank_choice_token]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('scenarios', 2)
                ->where('defaultScenarioIndex', 1)
                // O prop de compat aponta para o cenário enviado.
                ->where('scenario.type', 'variavel_6m')
            );
    }

    // -- Choosing across scenarios ------------------------------------------

    public function test_the_client_may_choose_a_bank_from_a_non_default_scenario(): void
    {
        // Aba enviada (0) tem CGD/BPI; o outro cenário (1) tem NOVOBANCO.
        $proposal = $this->makeProcess([
            ['index' => 0, 'type' => 'fixa', 'banks' => [$this->filledBank('CGD'), $this->filledBank('BPI')]],
            ['index' => 1, 'type' => 'variavel_6m', 'banks' => [$this->filledBank('NOVOBANCO')]],
        ], sentIndex: 0);

        $this->post(route('public.bank-choice.choose', ['token' => $proposal->bank_choice_token]), [
            'bank_name' => 'NOVOBANCO',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('NOVOBANCO', $proposal->fresh()->selected_bank_name);
    }

    public function test_a_bank_in_no_scenario_and_the_pseudo_bank_are_still_refused(): void
    {
        $proposal = $this->makeProcess([
            ['index' => 0, 'type' => 'fixa', 'banks' => [$this->filledBank('CGD')]],
            ['index' => 1, 'type' => 'variavel_6m', 'banks' => [$this->filledBank('SANTANDER')]],
        ]);

        foreach (['Banco Inventado', 'ATUAL'] as $bad) {
            $this->post(route('public.bank-choice.choose', ['token' => $proposal->bank_choice_token]), [
                'bank_name' => $bad,
            ])->assertSessionHasErrors('bank_name');
        }

        $this->assertNull($proposal->fresh()->selected_bank_name);
    }

    public function test_a_bank_only_present_in_an_empty_scenario_is_refused(): void
    {
        // NOVOBANCO só existe num cenário vazio → não é uma escolha válida,
        // porque esse cenário nunca chega ao cliente.
        $proposal = $this->makeProcess([
            ['index' => 0, 'type' => 'fixa', 'banks' => [$this->filledBank('CGD')]],
            ['index' => 1, 'type' => 'mista', 'banks' => [['bank_name' => 'NOVOBANCO']]],
        ]);

        $this->post(route('public.bank-choice.choose', ['token' => $proposal->bank_choice_token]), [
            'bank_name' => 'NOVOBANCO',
        ])->assertSessionHasErrors('bank_name');

        $this->assertNull($proposal->fresh()->selected_bank_name);
    }

    // -- BLOCKER 1: legacy maps stay reachable ------------------------------

    public function test_a_legacy_map_with_real_numbers_still_reaches_the_client(): void
    {
        // Mapa antigo: além da coluna legada "Valor do crédito" (guardada em
        // `mensalidade`, que o editor atual já não escreve) traz as parcelas
        // reais da comparação. O portão de envio do #190 deixa este mapa ser
        // ENVIADO, por isso a página do cliente tem de o mostrar, não escondê-lo.
        $proposal = $this->makeProcess([
            ['index' => 0, 'banks' => [
                array_merge($this->filledBank('CGD'), ['mensalidade' => '150000,00€']),
                array_merge($this->filledBank('BPI'), ['mensalidade' => '148000,00€']),
            ]],
        ]);

        $this->get(route('public.bank-choice.show', ['token' => $proposal->bank_choice_token]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('scenarios', 1));

        // E o cliente consegue escolher — outrora ficava trancado.
        $this->post(route('public.bank-choice.choose', ['token' => $proposal->bank_choice_token]), [
            'bank_name'      => 'CGD',
            'scenario_index' => 0,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('CGD', $proposal->fresh()->selected_bank_name);
    }

    // -- H1: a scenario that cannot be compared is never published ----------

    public function test_a_scenario_with_no_comparable_column_is_not_published(): void
    {
        // Um mapa legado onde o ÚNICO valor por banco é a coluna legada "Valor
        // do crédito": nenhuma parcela do total mensal está preenchida, por isso
        // a página do cliente mostrava uma tabela de comparação cujos totais em
        // destaque eram todos 0,00€. Não é uma comparação — não é publicável.
        $proposal = $this->makeProcess([
            ['index' => 0, 'banks' => [
                ['bank_name' => 'CGD', 'mensalidade' => '150000,00€'],
                ['bank_name' => 'BPI', 'mensalidade' => '148000,00€'],
            ]],
        ]);

        $this->get(route('public.bank-choice.show', ['token' => $proposal->bank_choice_token]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('scenarios', 0));

        // E a escolha fecha-se com ela: nada foi apresentado para escolher.
        $this->post(route('public.bank-choice.choose', ['token' => $proposal->bank_choice_token]), [
            'bank_name'      => 'CGD',
            'scenario_index' => 0,
        ])->assertSessionHasErrors('bank_name');

        $this->assertNull($proposal->fresh()->selected_bank_name);
    }

    public function test_a_scenario_with_only_a_prestacao_is_not_published(): void
    {
        // O caso que o LF-100112 alargou: bastava UMA célula não herdada para o
        // cenário chegar ao cliente. Um separador com só a prestação escrita
        // apresentava "Despesas Totais" a somar seguro de vida e multirriscos
        // como se fossem zero.
        $proposal = $this->makeProcess([
            ['index' => 0, 'type' => 'fixa', 'banks' => [$this->filledBank('CGD')]],
            ['index' => 1, 'type' => 'mista', 'banks' => [['bank_name' => 'BPI', 'prestacao' => '300,00€']]],
        ]);

        $this->get(route('public.bank-choice.show', ['token' => $proposal->bank_choice_token]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('scenarios', 1)
                ->where('scenarios.0.type', 'fixa')
            );

        $this->post(route('public.bank-choice.choose', ['token' => $proposal->bank_choice_token]), [
            'bank_name'      => 'BPI',
            'scenario_index' => 1,
        ])->assertSessionHasErrors('bank_name');
    }

    public function test_a_hand_typed_zero_keeps_a_column_comparable(): void
    {
        // Um 0 escrito pela GC é uma AFIRMAÇÃO ("este banco não cobra isto") e
        // não pode ser confundido com uma célula por preencher — é a saída de
        // emergência para uma parcela que genuinamente não se aplica.
        $proposal = $this->makeProcess([
            ['index' => 0, 'type' => 'fixa', 'banks' => [[
                'bank_name'    => 'CGD',
                'prestacao'    => '350,00€',
                'duracao'      => '30',
                'seguro_vida'  => '0,00€',
                'multirriscos' => '0,00€',
            ]]],
        ]);

        $this->get(route('public.bank-choice.show', ['token' => $proposal->bank_choice_token]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('scenarios', 1));

        $this->post(route('public.bank-choice.choose', ['token' => $proposal->bank_choice_token]), [
            'bank_name'      => 'CGD',
            'scenario_index' => 0,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('CGD', $proposal->fresh()->selected_bank_name);
    }

    public function test_the_client_still_sees_a_column_whose_life_insurance_quote_failed(): void
    {
        // O cenário do incidente: a cotação SOAP da Real Vida falha para o BPI e
        // a célula fica em branco de propósito, para a GC preencher à mão. O
        // cenário continua publicável (o CGD é comparável) e a coluna do BPI
        // continua a chegar ao cliente — o que muda é que o total dela não é
        // apresentado como se fosse comparável (ver a suite JS).
        $proposal = $this->makeProcess([
            ['index' => 0, 'type' => 'fixa', 'banks' => [
                $this->filledBank('CGD'),
                ['bank_name' => 'BPI', 'prestacao' => '340,00€', 'duracao' => '30', 'multirriscos' => '20,00€'],
            ]],
        ]);

        $this->get(route('public.bank-choice.show', ['token' => $proposal->bank_choice_token]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('scenarios', 1)
                ->where('scenarios.0.banks.1.bank_name', 'BPI')
                ->where('scenarios.0.banks.1.seguro_vida', null)
            );
    }

    // -- M1: the figures are dated as what they are --------------------------

    public function test_the_page_dates_the_figures_and_the_send_separately(): void
    {
        $proposal = $this->makeProcess([
            ['index' => 0, 'type' => 'fixa', 'banks' => [$this->filledBank('CGD')]],
        ]);

        $this->get(route('public.bank-choice.show', ['token' => $proposal->bank_choice_token]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                // A data de envio continua lá — mas como data de envio.
                ->where('sentAt', $proposal->bank_choice_sent_at->format('d-m-Y'))
                // E os números têm a sua própria data.
                ->has('figuresAsOf')
                ->where('figuresChangedSinceSent', false)
            );
    }

    public function test_a_map_edited_after_the_send_says_so(): void
    {
        $proposal = $this->makeProcess([
            ['index' => 0, 'type' => 'fixa', 'banks' => [$this->filledBank('CGD')]],
        ]);

        // O envio foi ontem; a GC voltou a gravar o mapa hoje (o mapa é
        // apagado-e-recriado a cada gravação automática).
        $proposal->forceFill(['bank_choice_sent_at' => now()->subDay()])->save();
        FundingSimulationMap::where('proposal_id', $proposal->id)->update(['updated_at' => now()]);

        $this->get(route('public.bank-choice.show', ['token' => $proposal->bank_choice_token]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('figuresChangedSinceSent', true)
                ->where('sentAt', now()->subDay()->format('d-m-Y'))
            );
    }

    // -- M2: a renumbered scenario is never silently substituted -------------

    public function test_a_deleted_sent_scenario_shows_the_unavailable_state(): void
    {
        // A GC enviou o cenário 1; entretanto apagou-o. O índice 1 já não
        // existe, e a página mostrava o cenário da posição 0 como se fosse o
        // enviado.
        $proposal = $this->makeProcess([
            ['index' => 0, 'type' => 'fixa', 'banks' => [$this->filledBank('CGD')]],
        ], sentIndex: 1);

        $this->get(route('public.bank-choice.show', ['token' => $proposal->bank_choice_token]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('scenarioUnavailable', true)
                ->has('scenarios', 0)
                ->where('scenario', null)
            );

        // E nada se confirma a partir dela.
        $this->post(route('public.bank-choice.choose', ['token' => $proposal->bank_choice_token]), [
            'bank_name'      => 'CGD',
            'scenario_index' => 0,
        ])->assertSessionHasErrors('bank_name');

        $this->assertNull($proposal->fresh()->selected_bank_name);
    }

    public function test_a_renumbered_index_holding_a_different_scenario_is_refused(): void
    {
        // O caso perigoso: o índice AINDA EXISTE mas passou a ser outro produto.
        // A GC enviou "Taxa fixa" no índice 1; apagou o separador de cima, e o
        // que era "Taxa variável 6 meses" ficou com o índice 1. O cliente abria
        // o link de uma taxa fixa e via uma variável — e a escolha era validada
        // contra a substituta, por isso passava.
        $proposal = $this->makeProcess([
            ['index' => 1, 'type' => 'variavel_6m', 'banks' => [$this->filledBank('CGD')]],
        ], sentIndex: 1);
        $proposal->forceFill(['bank_choice_scenario_fingerprint' => 'type:fixa'])->save();

        $this->get(route('public.bank-choice.show', ['token' => $proposal->bank_choice_token]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('scenarioUnavailable', true)->has('scenarios', 0));

        // Sem scenario_index (página em cache) também não passa: o link inteiro
        // deixou de identificar uma simulação.
        $this->post(route('public.bank-choice.choose', ['token' => $proposal->bank_choice_token]), [
            'bank_name' => 'CGD',
        ])->assertSessionHasErrors('bank_name');

        $this->assertNull($proposal->fresh()->selected_bank_name);
    }

    public function test_the_fingerprint_of_an_untyped_scenario_never_carries_its_name(): void
    {
        // LF-100522: o nome do separador pode ser o do cliente.
        $scenario = ['index' => 0, 'name' => '  Joana Martins ', 'banks' => []];
        $fp = SimulationMapService::scenarioFingerprint($scenario);

        $this->assertStringNotContainsString('Joana', $fp);
        $this->assertSame('name#' . hash('sha256', 'Joana Martins'), $fp);
        // Estável: o mesmo nome (com espaços a mais) dá a mesma impressão; outro nome, outra.
        $this->assertSame($fp, SimulationMapService::scenarioFingerprint(['name' => 'Joana Martins']));
        $this->assertNotSame($fp, SimulationMapService::scenarioFingerprint(['name' => 'Outro']));
        // Cenários com tipo mantêm a forma de sempre.
        $this->assertSame('type:fixa', SimulationMapService::scenarioFingerprint(['type' => 'fixa', 'name' => 'Joana']));
    }

    public function test_fingerprint_matching_accepts_the_legacy_name_form(): void
    {
        $scenario = ['name' => 'Multiopções A'];

        $this->assertTrue(SimulationMapService::fingerprintMatches('name:Multiopções A', $scenario));
        $this->assertTrue(SimulationMapService::fingerprintMatches(SimulationMapService::scenarioFingerprint($scenario), $scenario));
        $this->assertFalse(SimulationMapService::fingerprintMatches('name:Outra', $scenario));
        $this->assertFalse(SimulationMapService::fingerprintMatches('name#' . hash('sha256', 'Outra'), $scenario));
        // O formato antigo só vale para cenários SEM tipo.
        $this->assertFalse(SimulationMapService::fingerprintMatches('name:Multiopções A', ['type' => 'fixa', 'name' => 'Multiopções A']));
    }

    public function test_the_page_recognises_a_sent_untyped_scenario_in_both_forms(): void
    {
        foreach (['name:Opção B', 'name#' . hash('sha256', 'Opção B')] as $stored) {
            $proposal = $this->makeProcess([
                ['index' => 0, 'name' => 'Opção A', 'banks' => [$this->filledBank('BPI')]],
                ['index' => 1, 'name' => 'Opção B', 'banks' => [$this->filledBank('CGD')]],
            ], sentIndex: 1);
            $proposal->forceFill(['bank_choice_scenario_fingerprint' => $stored])->save();

            $this->get(route('public.bank-choice.show', ['token' => $proposal->bank_choice_token]))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('scenarioUnavailable', false)
                    ->where('defaultScenarioIndex', 1));
        }
    }

    public function test_the_page_refuses_a_renumbered_untyped_scenario(): void
    {
        $proposal = $this->makeProcess([
            ['index' => 1, 'name' => 'Opção C', 'banks' => [$this->filledBank('CGD')]],
        ], sentIndex: 1);
        $proposal->forceFill(['bank_choice_scenario_fingerprint' => 'name#' . hash('sha256', 'Opção B')])->save();

        $this->get(route('public.bank-choice.show', ['token' => $proposal->bank_choice_token]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('scenarioUnavailable', true));
    }

    public function test_the_migration_hashes_stored_name_fingerprints_and_is_idempotent(): void
    {
        $proposal = $this->makeProcess([
            ['index' => 0, 'name' => 'Opção A', 'banks' => [$this->filledBank('BPI')]],
        ]);
        $typed = $this->makeProcess([
            ['index' => 0, 'type' => 'fixa', 'banks' => [$this->filledBank('BPI')]],
        ]);
        $proposal->forceFill([
            'bank_choice_scenario_fingerprint'   => 'name: Joana Martins ',
            'bank_selected_scenario_fingerprint' => 'name:Joana Martins',
        ])->save();
        $typed->forceFill(['bank_choice_scenario_fingerprint' => 'type:fixa'])->save();

        $migration = require base_path('database/migrations/2026_10_20_120000_hash_name_scenario_fingerprints_on_proposals.php');
        $migration->up();
        $migration->up();

        $expected = 'name#' . hash('sha256', 'Joana Martins');
        $fresh = $proposal->fresh();
        $this->assertSame($expected, $fresh->bank_choice_scenario_fingerprint);
        $this->assertSame($expected, $fresh->bank_selected_scenario_fingerprint);
        $this->assertSame('type:fixa', $typed->fresh()->bank_choice_scenario_fingerprint);
    }

    public function test_the_migration_rewrites_every_row_across_several_pages(): void
    {
        $now = now();
        $status = new ProposalStatus();
        $status->forceFill(['slug' => 'mig-test', 'name' => 'Mig', 'business_sector_id' => 2])->save();
        for ($i = 1; $i <= 11; $i++) {
            DB::table('proposals')->insert([
                'business_sector_id' => 2, 'proposal_status_id' => $status->id, 'stage' => 'x', 'priority' => 'media', 'number' => 'MIG-' . $i,
                'bank_choice_scenario_fingerprint' => 'name:Cliente ' . $i,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $migration = require base_path('database/migrations/2026_10_20_120000_hash_name_scenario_fingerprints_on_proposals.php');
        $migration->chunk = 3;
        $migration->up();

        $this->assertSame(0, DB::table('proposals')->where('number', 'like', 'MIG-%')->where('bank_choice_scenario_fingerprint', 'like', 'name:%')->count());
        $this->assertSame(11, DB::table('proposals')->where('number', 'like', 'MIG-%')->where('bank_choice_scenario_fingerprint', 'like', 'name#%')->count());
    }

    public function test_the_sent_scenario_still_there_is_shown_normally(): void
    {
        // Contraprova: com a impressão digital a bater certo nada muda.
        $proposal = $this->makeProcess([
            ['index' => 0, 'type' => 'mista', 'banks' => [$this->filledBank('BPI')]],
            ['index' => 1, 'type' => 'fixa', 'banks' => [$this->filledBank('CGD')]],
        ], sentIndex: 1);
        $proposal->forceFill(['bank_choice_scenario_fingerprint' => 'type:fixa'])->save();

        $this->get(route('public.bank-choice.show', ['token' => $proposal->bank_choice_token]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('scenarioUnavailable', false)
                ->has('scenarios', 2)
                ->where('defaultScenarioIndex', 1)
                ->where('scenario.type', 'fixa')
            );

        $this->post(route('public.bank-choice.choose', ['token' => $proposal->bank_choice_token]), [
            'bank_name'      => 'CGD',
            'scenario_index' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('CGD', $proposal->fresh()->selected_bank_name);
    }

    public function test_a_link_sent_before_the_fingerprint_existed_still_works(): void
    {
        // Retrocompatibilidade: sem impressão digital guardada só se verifica o
        // índice — os links já enviados continuam a funcionar.
        $proposal = $this->makeProcess([
            ['index' => 0, 'type' => 'fixa', 'banks' => [$this->filledBank('CGD')]],
        ], sentIndex: 0);
        $this->assertNull($proposal->bank_choice_scenario_fingerprint);

        $this->get(route('public.bank-choice.show', ['token' => $proposal->bank_choice_token]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('scenarioUnavailable', false)->has('scenarios', 1));
    }

    public function test_a_process_with_no_map_renders_without_error(): void
    {
        $proposal = $this->makeProcess([]);

        $this->get(route('public.bank-choice.show', ['token' => $proposal->bank_choice_token]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('scenarios', 0)
                ->where('defaultScenarioIndex', 0)
                ->where('scenario', null)
                ->where('scenarioLabel', null)
                ->where('finesByBank', [])
            );
    }

    // -- HIGH 2: the chosen scenario is recorded ----------------------------

    public function test_the_chosen_scenario_is_recorded_when_a_bank_sits_in_two_tabs(): void
    {
        // CGD em dois cenários com valores diferentes; o cliente escolhe-o a
        // partir do cenário 1 (taxa variável). O que se guarda tem de identificar
        // ESSE cenário, não o que a GC enviou.
        $proposal = $this->makeProcess([
            ['index' => 0, 'type' => 'fixa', 'banks' => [$this->filledBank('CGD', '600,00€')]],
            ['index' => 1, 'type' => 'variavel_6m', 'banks' => [$this->filledBank('CGD', '450,00€')]],
        ], sentIndex: 0);

        $this->post(route('public.bank-choice.choose', ['token' => $proposal->bank_choice_token]), [
            'bank_name'      => 'CGD',
            'scenario_index' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $fresh = $proposal->fresh();
        $this->assertSame('CGD', $fresh->selected_bank_name);
        // O cenário que o cliente escolheu (1), distinto do enviado (0).
        $this->assertSame(1, (int) $fresh->bank_selected_scenario_index);
        $this->assertSame(0, (int) $fresh->bank_choice_scenario_index);
        // LF-1109: and WHICH scenario that position held, so a later renumbering
        // cannot move the map highlight onto another offer.
        $this->assertSame('type:variavel_6m', $fresh->bank_selected_scenario_fingerprint);

        $history = \App\Models\ProposalStatusHistory::where('proposal_id', $proposal->id)->latest('id')->first();
        $this->assertStringContainsString('Taxa variável 6 meses', (string) $history?->description);
    }

    public function test_a_scenario_index_the_client_cannot_be_on_is_refused(): void
    {
        $proposal = $this->makeProcess([
            ['index' => 0, 'type' => 'fixa', 'banks' => [$this->filledBank('CGD')]],
        ]);

        // Cenário 9 não existe / não é publicável.
        $this->post(route('public.bank-choice.choose', ['token' => $proposal->bank_choice_token]), [
            'bank_name'      => 'CGD',
            'scenario_index' => 9,
        ])->assertSessionHasErrors('bank_name');

        $this->assertNull($proposal->fresh()->selected_bank_name);
    }

    public function test_choosing_without_a_scenario_index_still_works_via_the_union(): void
    {
        // Página antiga em cache: sem scenario_index, valida-se pela união e não
        // se regista o cenário. A escolha continua a funcionar.
        $proposal = $this->makeProcess([
            ['index' => 0, 'type' => 'fixa', 'banks' => [$this->filledBank('CGD')]],
            ['index' => 1, 'type' => 'variavel_6m', 'banks' => [$this->filledBank('SANTANDER')]],
        ]);

        $this->post(route('public.bank-choice.choose', ['token' => $proposal->bank_choice_token]), [
            'bank_name' => 'SANTANDER',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $fresh = $proposal->fresh();
        $this->assertSame('SANTANDER', $fresh->selected_bank_name);
        $this->assertNull($fresh->bank_selected_scenario_index);
    }

    // -- HIGH 3 / MED 5: value-less & pseudo columns are not choices --------

    public function test_a_value_less_column_is_not_selectable(): void
    {
        // CGD tem números; BPI é uma coluna sem valores de comparação (só o nome).
        $proposal = $this->makeProcess([
            ['index' => 0, 'type' => 'fixa', 'banks' => [$this->filledBank('CGD'), ['bank_name' => 'BPI']]],
        ]);

        $this->assertContains('CGD', SimulationMapService::selectableBankNames($proposal));
        $this->assertNotContains('BPI', SimulationMapService::selectableBankNames($proposal));

        $this->post(route('public.bank-choice.choose', ['token' => $proposal->bank_choice_token]), [
            'bank_name'      => 'BPI',
            'scenario_index' => 0,
        ])->assertSessionHasErrors('bank_name');

        $this->assertNull($proposal->fresh()->selected_bank_name);
    }

    public function test_the_pseudo_bank_however_spelled_is_never_selectable(): void
    {
        // "ATUAL." com pontuação: canonicaliza para o pseudo-banco, logo nunca
        // é uma opção — mesmo tendo números.
        $proposal = $this->makeProcess([
            ['index' => 0, 'banks' => [$this->filledBank('ATUAL.'), $this->filledBank('CGD')]],
        ]);

        $this->assertSame('ATUAL', \App\Support\BankNameMatcher::canonical('ATUAL.'));
        $this->assertNotContains('ATUAL.', SimulationMapService::selectableBankNames($proposal));

        $this->post(route('public.bank-choice.choose', ['token' => $proposal->bank_choice_token]), [
            'bank_name'      => 'ATUAL.',
            'scenario_index' => 0,
        ])->assertSessionHasErrors('bank_name');

        $this->assertNull($proposal->fresh()->selected_bank_name);
    }

    // -- LF-100234: a bank without a FINE is not a choice -------------------

    public function test_a_bank_without_a_fine_is_not_selectable(): void
    {
        // CGD tem FINE; BPI tem os mesmos valores completos mas nenhuma FINE
        // associada — o caso exato do feedback do cliente.
        $proposal = $this->makeProcess([
            ['index' => 0, 'type' => 'fixa', 'banks' => [$this->filledBank('CGD'), $this->filledBank('BPI')]],
        ], banksWithFine: ['CGD']);

        $this->assertContains('CGD', SimulationMapService::selectableBankNames($proposal));
        $this->assertNotContains('BPI', SimulationMapService::selectableBankNames($proposal));

        $this->post(route('public.bank-choice.choose', ['token' => $proposal->bank_choice_token]), [
            'bank_name'      => 'BPI',
            'scenario_index' => 0,
        ])->assertSessionHasErrors('bank_name');

        $this->assertNull($proposal->fresh()->selected_bank_name);

        // O banco com FINE continua uma escolha válida.
        $this->post(route('public.bank-choice.choose', ['token' => $proposal->bank_choice_token]), [
            'bank_name'      => 'CGD',
            'scenario_index' => 0,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('CGD', $proposal->fresh()->selected_bank_name);
    }

    public function test_a_bank_without_a_fine_cannot_be_forced_through_the_no_scenario_fallback(): void
    {
        // Mesmo sem indicar o cenário (o caminho da união de bancos), a
        // ausência de FINE continua a recusar a escolha — o gate vive no
        // conjunto de bancos selecionáveis, não apenas na validação por índice.
        $proposal = $this->makeProcess([
            ['index' => 0, 'type' => 'fixa', 'banks' => [$this->filledBank('SANTANDER')]],
        ], banksWithFine: []);

        $this->post(route('public.bank-choice.choose', ['token' => $proposal->bank_choice_token]), [
            'bank_name' => 'SANTANDER',
        ])->assertSessionHasErrors('bank_name');

        $this->assertNull($proposal->fresh()->selected_bank_name);
    }

    public function test_a_bank_name_with_incidental_whitespace_still_matches_its_fine(): void
    {
        // O nome da coluna vem de texto livre digitado pela GC — "CGD " com um
        // espaço a mais é a mesma FINE de "CGD", não um banco sem FINE.
        // finesForScenario() guarda o mapa banco→FINE pela chave em BRUTO (sem
        // trim); a comparação em selectableBanksInScenario() tem de ser
        // canónica, não por igualdade exata da chave, ou um espaço incidental
        // esconderia uma FINE que existe.
        $proposal = $this->makeProcess([
            ['index' => 0, 'type' => 'fixa', 'banks' => [$this->filledBank('CGD ')]],
        ], banksWithFine: ['CGD']);

        $this->assertContains('CGD', SimulationMapService::selectableBankNames($proposal));

        $this->post(route('public.bank-choice.choose', ['token' => $proposal->bank_choice_token]), [
            'bank_name'      => 'CGD ',
            'scenario_index' => 0,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('CGD', $proposal->fresh()->selected_bank_name);
    }

    // -- Per-scenario per-bank money (the whole point of the card) ----------

    public function test_each_scenario_carries_its_own_per_bank_numbers(): void
    {
        $proposal = $this->makeProcess([
            ['index' => 0, 'type' => 'fixa', 'banks' => [
                $this->filledBank('CGD', '600,00€'),
                $this->filledBank('BPI', '610,00€'),
            ]],
            ['index' => 1, 'type' => 'variavel_6m', 'banks' => [
                $this->filledBank('CGD', '450,00€'),
                $this->filledBank('BPI', '455,00€'),
            ]],
        ]);

        $this->get(route('public.bank-choice.show', ['token' => $proposal->bank_choice_token]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('scenarios.0.banks.0.bank_name', 'CGD')
                ->where('scenarios.0.banks.0.prestacao', '600,00€')
                ->where('scenarios.0.banks.1.prestacao', '610,00€')
                ->where('scenarios.1.banks.0.prestacao', '450,00€')
                ->where('scenarios.1.banks.1.prestacao', '455,00€')
            );
    }
}

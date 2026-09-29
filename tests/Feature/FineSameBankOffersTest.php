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
use App\Services\RgpdConsentWithdrawalService;
use App\Services\SimulationMapService;
use App\Support\SimulationScenarioType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100380 — duas FINEs do mesmo banco com o mesmo tipo de taxa.
 *
 * Reportado pela L&F (LFS.04.002): a CGD mandou uma FINE de aquisição e outra de
 * aquisição + obras, ambas em taxa mista. O de-dup por banco + cenário
 * (LF-100181) apagava a primeira ao submeter a segunda. Agora:
 *  - coincidir banco + cenário nunca apaga nada sozinho: sem escolha, 409;
 *  - «substituir» apaga só a FINE escolhida (o comportamento de antes);
 *  - «novo cenário de comparação» guarda as duas, e a nova tem o seu nome
 *    (offer_label), que é o cabeçalho da sua coluna no mapa;
 *  - o mapa, a página do cliente e o rascunho da Mida tratam as duas colunas
 *    da CGD como duas ofertas, cada uma com a sua FINE.
 */
class FineSameBankOffersTest extends TestCase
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

    private function cgd(): BankContact
    {
        return BankContact::firstOrCreate(['bank_name' => 'Caixa Geral de Depósitos'], ['email' => 'cgd@invalid.example']);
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

    private function submit(Proposal $p, FineExtraction $e, array $extra = [])
    {
        $bank = $this->cgd();

        return $this->actingAs($this->gc)->postJson(
            route('process.fines.submit-analysed', $p->id),
            $extra + ['extraction_id' => $e->id, 'bank_contact_id' => $bank->id, 'bank_name' => $bank->bank_name, 'scenario_type' => 'mista']
        );
    }

    /** O estado do bug: a FINE de aquisição da CGD já submetida em taxa mista. */
    private function withFirstFine(Proposal $p): BankFine
    {
        $this->submit($p, $this->extraction($p, 'cgd-aquisicao.pdf'))->assertOk();

        return BankFine::where('proposal_id', $p->id)->sole();
    }

    // ---- o envio -------------------------------------------------------------

    public function test_a_second_fine_of_the_same_bank_and_scenario_without_a_choice_deletes_nothing(): void
    {
        $p = $this->makeProposal();
        $first = $this->withFirstFine($p);

        $res = $this->submit($p, $this->extraction($p, 'cgd-obras.pdf'));

        // Âncora: o servidor diz porquê e mostra a FINE que lá está.
        $res->assertStatus(409)->assertJsonPath('code', 'fine_conflict');
        $this->assertSame([$first->id], array_column($res->json('existing'), 'id'));
        // E nada foi apagado nem criado.
        $this->assertSame([$first->id], BankFine::where('proposal_id', $p->id)->pluck('id')->all());
        Storage::disk('private')->assertExists($first->path);
    }

    public function test_choosing_a_new_comparison_scenario_keeps_both_fines(): void
    {
        $p = $this->makeProposal();
        $first = $this->withFirstFine($p);
        $second = $this->extraction($p, 'cgd-obras.pdf');

        $res = $this->submit($p, $second, ['fine_action' => 'new_offer', 'offer_label' => 'Aquisição + obras']);

        $res->assertOk();
        // O nome que a GC escreveu ganha o banco à frente: a coluna continua da CGD.
        $this->assertSame('Caixa Geral de Depósitos – Aquisição + obras', $res->json('bank_fine.offer_label'));
        $this->assertSame([], $res->json('replaced_fine_ids'));
        $rows = BankFine::where('proposal_id', $p->id)->orderBy('id')->get();
        $this->assertSame([$first->id, (int) $res->json('bank_fine.id')], $rows->pluck('id')->all());
        $this->assertSame([null, 'Caixa Geral de Depósitos – Aquisição + obras'], $rows->pluck('offer_label')->all());
        $this->assertSame(['mista', 'mista'], $rows->pluck('scenario_type')->all());
        Storage::disk('private')->assertExists($first->path);
        Storage::disk('private')->assertExists($second->stored_path);
    }

    public function test_a_label_that_already_names_the_bank_is_kept_as_typed(): void
    {
        $p = $this->makeProposal();
        $this->withFirstFine($p);

        $res = $this->submit($p, $this->extraction($p, 'cgd-obras.pdf'), ['fine_action' => 'new_offer', 'offer_label' => '  CGD –  Aquisição + obras ']);

        $res->assertOk();
        $this->assertSame('CGD – Aquisição + obras', $res->json('bank_fine.offer_label'));
    }

    public function test_a_label_that_is_only_the_bank_or_already_taken_is_refused(): void
    {
        $p = $this->makeProposal();
        $first = $this->withFirstFine($p);
        $ok = $this->submit($p, $this->extraction($p, 'cgd-obras.pdf'), ['fine_action' => 'new_offer', 'offer_label' => 'CGD – Obras']);
        $ok->assertOk();

        foreach (['CGD', 'Caixa Geral', 'cgd – obras', 'CGD ATUAL'] as $label) {
            $res = $this->submit($p, $this->extraction($p, 'cgd-3-' . md5($label) . '.pdf'), ['fine_action' => 'new_offer', 'offer_label' => $label]);
            $res->assertStatus(422);
        }
        $this->assertSame(2, BankFine::where('proposal_id', $p->id)->count());
        $this->assertTrue(BankFine::whereKey($first->id)->exists());
    }

    public function test_choosing_replace_replaces_only_the_chosen_fine_and_remaps_the_map(): void
    {
        $p = $this->makeProposal();
        $first = $this->withFirstFine($p);
        $offer = (int) $this->submit($p, $this->extraction($p, 'cgd-obras.pdf'), ['fine_action' => 'new_offer', 'offer_label' => 'Aquisição + obras'])->json('bank_fine.id');
        $mainCol = FundingSimulationMap::create(['proposal_id' => $p->id, 'scenario_index' => 0, 'scenario_type' => 'mista', 'bank_name' => 'CGD', 'source_bank_fine_id' => $first->id]);
        $offerCol = FundingSimulationMap::create(['proposal_id' => $p->id, 'scenario_index' => 0, 'scenario_type' => 'mista', 'bank_name' => 'Caixa Geral de Depósitos – Aquisição + obras', 'source_bank_fine_id' => $offer]);

        // Uma versão corrigida da oferta de obras substitui SÓ essa.
        $fixed = $this->extraction($p, 'cgd-obras-v2.pdf');
        $res = $this->submit($p, $fixed, ['fine_action' => 'replace', 'replace_fine_id' => $offer]);

        $res->assertOk();
        $newId = (int) $res->json('bank_fine.id');
        $this->assertSame([$offer], $res->json('replaced_fine_ids'));
        // A substituta herda o nome da oferta que substituiu.
        $this->assertSame('Caixa Geral de Depósitos – Aquisição + obras', $res->json('bank_fine.offer_label'));
        $this->assertEqualsCanonicalizing([$first->id, $newId], BankFine::where('proposal_id', $p->id)->pluck('id')->all());
        $this->assertSame($newId, (int) $offerCol->fresh()->source_bank_fine_id);
        $this->assertSame($first->id, (int) $mainCol->fresh()->source_bank_fine_id);
        Storage::disk('private')->assertExists($first->path);
        Storage::disk('private')->assertMissing("fines/{$p->id}/cgd-obras.pdf");
    }

    public function test_replace_keeps_todays_behaviour_for_the_main_fine(): void
    {
        $p = $this->makeProposal();
        $first = $this->withFirstFine($p);

        $res = $this->submit($p, $this->extraction($p, 'cgd-aquisicao-v2.pdf'), ['fine_action' => 'replace', 'replace_fine_id' => $first->id]);

        $res->assertOk();
        $this->assertSame([$first->id], $res->json('replaced_fine_ids'));
        $this->assertNull($res->json('bank_fine.offer_label'));
        $this->assertSame([(int) $res->json('bank_fine.id')], BankFine::where('proposal_id', $p->id)->pluck('id')->all());
        Storage::disk('private')->assertMissing($first->path);
    }

    public function test_replace_cannot_reach_a_fine_outside_this_bank_and_scenario(): void
    {
        $p = $this->makeProposal();
        $first = $this->withFirstFine($p);
        // Um processo vizinho com a sua FINE da CGD, também em taxa mista.
        $neighbour = $this->makeProposal();
        $theirs = $this->withFirstFine($neighbour);
        // E, neste processo, uma FINE da CGD noutro cenário.
        $fixa = (int) $this->submit($p, $this->extraction($p, 'cgd-fixa.pdf', 'fixa'), ['scenario_type' => 'fixa'])->json('bank_fine.id');

        foreach ([$theirs->id, $fixa] as $target) {
            $this->submit($p, $this->extraction($p, 'cgd-x-' . $target . '.pdf'), ['fine_action' => 'replace', 'replace_fine_id' => $target])
                ->assertStatus(422);
        }

        // Âncora: as três continuam lá, com os ficheiros.
        $this->assertTrue(BankFine::whereKey($first->id)->exists());
        $this->assertTrue(BankFine::whereKey($theirs->id)->exists());
        $this->assertTrue(BankFine::whereKey($fixa)->exists());
        Storage::disk('private')->assertExists($theirs->path);
    }

    public function test_a_stale_replace_gets_the_current_slot_back(): void
    {
        // Revisão r1 F6: outra GC apagou a FINE entretanto — o 422 traz o lugar
        // tal como está, para o diálogo voltar a perguntar.
        $p = $this->makeProposal();
        $first = $this->withFirstFine($p);
        $gone = (int) $this->submit($p, $this->extraction($p, 'cgd-obras.pdf'), ['fine_action' => 'new_offer', 'offer_label' => 'Obras'])->json('bank_fine.id');
        BankFine::whereKey($gone)->delete();

        $res = $this->submit($p, $this->extraction($p, 'cgd-obras-v2.pdf'), ['fine_action' => 'replace', 'replace_fine_id' => $gone]);

        $res->assertStatus(422)->assertJsonPath('code', 'fine_conflict');
        $this->assertSame([$first->id], array_column($res->json('existing'), 'id'));
    }

    public function test_the_offer_name_starts_from_the_column_the_gc_chose(): void
    {
        // Revisão r1 F7: o diálogo mostra «CGD – Obras»; o servidor gravava
        // «Caixa Geral de Depósitos – Obras». E um cabeçalho de OUTRO banco
        // nunca serve de prefixo (revisão r4 F6).
        $p = $this->makeProposal();
        $this->withFirstFine($p);

        $res = $this->submit($p, $this->extraction($p, 'cgd-obras.pdf'), ['bank_name' => 'CGD', 'fine_action' => 'new_offer', 'offer_label' => 'Obras']);
        $this->assertSame('CGD – Obras', $res->assertOk()->json('bank_fine.offer_label'));

        $odd = $this->submit($p, $this->extraction($p, 'cgd-terreno.pdf'), ['bank_name' => 'BPI', 'fine_action' => 'new_offer', 'offer_label' => 'Terreno']);
        $this->assertSame('Caixa Geral de Depósitos – Terreno', $odd->assertOk()->json('bank_fine.offer_label'));
    }

    public function test_the_extracted_purpose_is_returned_short_and_clean(): void
    {
        $purpose = new \ReflectionMethod(\App\Http\Controllers\ProcessManagementController::class, 'finePurpose');
        $purpose->setAccessible(true);

        $this->assertSame('Aquisição e obras', $purpose->invoke(null, ['finalidade' => ['value' => "  Aquisição \n e obras ", 'raw' => null]]));
        $this->assertNull($purpose->invoke(null, ['finalidade' => ['value' => null]]));
        $this->assertNull($purpose->invoke(null, []));
        $this->assertSame(80, mb_strlen($purpose->invoke(null, ['finalidade' => str_repeat('á', 200)])));
    }

    public function test_with_the_main_fine_gone_the_next_one_is_the_main_offer_again(): void
    {
        // Revisão r8 F2: A (principal) + B («CGD – Obras»); A é apagada. A
        // próxima FINE da CGD neste cenário é a principal — sem 409 que só
        // deixasse «substituir B» (apagar a oferta de obras) ou outro nome.
        $p = $this->makeProposal();
        $a = $this->withFirstFine($p);
        $b = (int) $this->submit($p, $this->extraction($p, 'cgd-obras.pdf'), ['fine_action' => 'new_offer', 'offer_label' => 'Obras'])->json('bank_fine.id');
        $a->delete();

        $res = $this->submit($p, $this->extraction($p, 'cgd-aquisicao-v2.pdf'));

        $res->assertOk();
        $this->assertNull($res->json('bank_fine.offer_label'));
        $this->assertTrue(BankFine::whereKey($b)->exists());

        // «main» explícito com uma principal viva: 409, nada muda.
        $this->submit($p, $this->extraction($p, 'cgd-aquisicao-v3.pdf'), ['fine_action' => 'main'])->assertStatus(409);
        $this->assertSame(2, BankFine::where('proposal_id', $p->id)->count());
    }

    public function test_a_renamed_or_free_text_column_is_still_the_same_bank_slot(): void
    {
        // Revisão r10 F1: com a coluna principal renomeada para «CGD –
        // AQUISIÇÃO», o diálogo não encontra o contacto pelo nome exato e o envio
        // chega sem bank_contact_id. Continua a ser a CGD: 409, nada criado.
        $p = $this->makeProposal();
        $first = $this->withFirstFine($p);
        // E uma FINE antiga da CGD submetida por uma coluna sem contacto.
        $legacy = BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'CGD', 'scenario_type' => 'mista', 'path' => 'x/legacy.pdf']);

        $res = $this->actingAs($this->gc)->postJson(route('process.fines.submit-analysed', $p->id), [
            'extraction_id' => $this->extraction($p, 'cgd-obras.pdf')->id,
            'bank_name' => 'CGD – AQUISIÇÃO',
            'scenario_type' => 'mista',
        ]);

        $res->assertStatus(409);
        $this->assertEqualsCanonicalizing([$first->id, $legacy->id], array_column($res->json('existing'), 'id'));
        $this->assertSame(2, BankFine::where('proposal_id', $p->id)->count());
    }

    public function test_the_current_loan_column_is_never_the_slot_of_that_banks_offers(): void
    {
        // Revisão r11 M1: numa Transferência, «BCP ATUAL» é o empréstimo atual
        // do cliente. Uma FINE da oferta do BCP no mesmo cenário não entra em
        // conflito com ela (nem a pode substituir), e vice-versa.
        $p = $this->makeProposal();
        $bcp = BankContact::firstOrCreate(['bank_name' => 'Millennium BCP']);
        $atual = $this->actingAs($this->gc)->postJson(route('process.fines.submit-analysed', $p->id), [
            'extraction_id' => $this->extraction($p, 'bcp-atual.pdf')->id, 'bank_name' => 'BCP ATUAL', 'scenario_type' => 'mista',
        ])->assertOk()->json('bank_fine.id');

        $offer = $this->actingAs($this->gc)->postJson(route('process.fines.submit-analysed', $p->id), [
            'extraction_id' => $this->extraction($p, 'bcp-oferta.pdf')->id, 'bank_contact_id' => $bcp->id, 'bank_name' => 'BCP', 'scenario_type' => 'mista',
        ]);

        $offer->assertOk();
        $this->assertNull($offer->json('bank_fine.offer_label'));
        $this->assertTrue(BankFine::whereKey($atual)->exists());
        // E uma coluna sem contacto exato fica ligada ao banco que designa.
        $this->assertNull(BankFine::findOrFail($atual)->bank_contact_id);
        $cgdCol = $this->actingAs($this->gc)->postJson(route('process.fines.submit-analysed', $p->id), [
            'extraction_id' => $this->extraction($p, 'cgd-hab.pdf')->id, 'bank_name' => 'CGD HABITAÇÃO', 'scenario_type' => 'mista',
        ])->assertOk();
        $stored = BankFine::findOrFail($cgdCol->json('bank_fine.id'));
        $this->assertNotNull($stored->bank_contact_id);
        $this->assertTrue(\App\Support\BankNameMatcher::matches(BankContact::findOrFail($stored->bank_contact_id)->bank_name, 'CGD'));
        $this->assertSame(BankContact::findOrFail($stored->bank_contact_id)->bank_name, $stored->bank_name);
    }

    public function test_a_first_fine_in_an_empty_slot_needs_no_choice(): void
    {
        $p = $this->makeProposal();

        $res = $this->submit($p, $this->extraction($p, 'cgd-aquisicao.pdf'));

        $res->assertOk();
        $this->assertNull($res->json('bank_fine.offer_label'));
        $this->assertSame(1, BankFine::where('proposal_id', $p->id)->count());
    }

    // ---- o mapa e a página do cliente ----------------------------------------

    private function filled(string $name, array $extra = []): array
    {
        return $extra + ['bank_name' => $name, 'prestacao' => '800,00', 'duracao' => '30', 'seguro_vida' => '40,00', 'multirriscos' => '20,00'];
    }

    /** Um mapa com as duas colunas da CGD, cada uma com a FINE que a preencheu. */
    private function twoOfferMap(Proposal $p, bool $tracked = true): array
    {
        $main = BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'CGD', 'scenario_type' => 'mista', 'path' => 'x/a.pdf']);
        $offer = BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'CGD', 'scenario_type' => 'mista', 'offer_label' => 'CGD – Aquisição + obras', 'path' => 'x/b.pdf']);
        FundingSimulationMap::create(['proposal_id' => $p->id, 'scenario_index' => 0, 'scenario_type' => 'mista']
            + $this->filled('CGD', ['prestacao' => '800,00', 'source_bank_fine_id' => $tracked ? $main->id : null]));
        FundingSimulationMap::create(['proposal_id' => $p->id, 'scenario_index' => 0, 'scenario_type' => 'mista']
            + $this->filled('CGD – Aquisição + obras', ['prestacao' => '950,00', 'source_bank_fine_id' => $tracked ? $offer->id : null]));

        return [$main, $offer];
    }

    public function test_each_cgd_column_resolves_its_own_fine(): void
    {
        $p = $this->makeProposal();
        [$main, $offer] = $this->twoOfferMap($p);

        $scenario = SimulationMapService::scenariosFor($p)[0];
        $fines = SimulationMapService::finesForScenario($p, $scenario);

        $this->assertSame(['CGD' => $main->id, 'CGD – Aquisição + obras' => $offer->id], $fines);
    }

    public function test_untracked_columns_still_resolve_by_the_offer_name(): void
    {
        // Um mapa sem proveniência (colunas escritas à mão): a coluna da oferta
        // encontra a sua FINE pelo nome, e a principal nunca apanha a da oferta
        // — mesmo sendo esta a mais recente.
        $p = $this->makeProposal();
        [$main, $offer] = $this->twoOfferMap($p, tracked: false);

        $fines = SimulationMapService::finesForScenario($p, SimulationMapService::scenariosFor($p)[0]);

        $this->assertSame(['CGD' => $main->id, 'CGD – Aquisição + obras' => $offer->id], $fines);
    }

    public function test_a_column_whose_fine_was_deleted_does_not_borrow_the_other_offer(): void
    {
        $p = $this->makeProposal();
        [$main, $offer] = $this->twoOfferMap($p);
        $offer->delete();

        $fines = SimulationMapService::finesForScenario($p, SimulationMapService::scenariosFor($p)[0]);

        // Âncora: a CGD principal mantém a sua.
        $this->assertSame($main->id, $fines['CGD'] ?? null);
        $this->assertArrayNotHasKey('CGD – Aquisição + obras', $fines);
    }

    public function test_the_client_sees_and_may_choose_either_cgd_offer(): void
    {
        $p = $this->makeProposal();
        $this->twoOfferMap($p);
        $details = FundingProposal::create(['proposal_id' => $p->id, 'financing_type' => 'Aquisição', 'requested_capital' => 200000]);
        (new AccountHolder())->forceFill(['funding_proposal_id' => $details->id, 'name' => 'E2E Teste FINE', 'email' => 'e2e@invalid.example', 'phone_number' => '910000000', 'first_holder' => true])->save();
        $p->forceFill(['stage' => 'Simulação de Bancos Enviada', 'bank_choice_token' => 'tok-' . $p->id . str_repeat('x', 40), 'bank_choice_sent_at' => now(), 'bank_choice_scenario_index' => 0])->save();

        $scenario = SimulationMapService::clientScenarios($p->fresh(), 0)['scenarios'][0];
        $this->assertSame(['CGD', 'CGD – AQUISIÇÃO + OBRAS'], SimulationMapService::selectableBanksInScenario($scenario));

        $this->post(route('public.bank-choice.choose', ['token' => $p->bank_choice_token]), [
            'bank_name' => 'CGD – Aquisição + obras',
            'scenario_index' => 0,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('CGD – Aquisição + obras', $p->fresh()->selected_bank_name);
    }

    public function test_an_offer_column_without_a_fine_is_not_selectable_because_of_the_other_one(): void
    {
        $p = $this->makeProposal();
        [, $offer] = $this->twoOfferMap($p);
        $offer->delete();

        $scenario = SimulationMapService::clientScenarios($p, 0)['scenarios'][0];

        $this->assertSame(['CGD'], SimulationMapService::selectableBanksInScenario($scenario));
    }

    public function test_an_extra_offer_column_never_gets_the_main_offer_fine_by_name(): void
    {
        // Revisão r2 M1: a coluna da oferta carimbada com a FINE da oferta, mas
        // num separador de OUTRO cenário (a FINE foi aplicada a dois
        // separadores): não fica com a FINE principal desse separador.
        $p = $this->makeProposal();
        $fixaMain = BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'CGD', 'scenario_type' => 'fixa', 'path' => 'x/a.pdf']);
        $mistaMain = BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'CGD', 'scenario_type' => 'mista', 'path' => 'x/c.pdf']);
        $mistaOffer = BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'CGD', 'scenario_type' => 'mista', 'offer_label' => 'CGD – Obras', 'path' => 'x/b.pdf']);
        FundingSimulationMap::create(['proposal_id' => $p->id, 'scenario_index' => 0, 'scenario_type' => 'fixa'] + $this->filled('CGD', ['source_bank_fine_id' => $fixaMain->id]));
        FundingSimulationMap::create(['proposal_id' => $p->id, 'scenario_index' => 0, 'scenario_type' => 'fixa'] + $this->filled('CGD – OBRAS', ['source_bank_fine_id' => $mistaOffer->id]));
        // E, com uma oferta a mais viva no separador, um cabeçalho de oferta
        // escrito à mão sem FINE própria não é a coluna principal (revisão r2 M2).
        FundingSimulationMap::create(['proposal_id' => $p->id, 'scenario_index' => 1, 'scenario_type' => 'mista'] + $this->filled('CGD'));
        FundingSimulationMap::create(['proposal_id' => $p->id, 'scenario_index' => 1, 'scenario_type' => 'mista'] + $this->filled('CGD – OBRAS'));
        FundingSimulationMap::create(['proposal_id' => $p->id, 'scenario_index' => 1, 'scenario_type' => 'mista'] + $this->filled('CGD – TERRENO'));

        [$fixa, $mista] = SimulationMapService::scenariosFor($p);

        // Âncora: a coluna principal tem a sua.
        $this->assertSame(['CGD' => $fixaMain->id], SimulationMapService::finesForScenario($p, $fixa));
        $this->assertSame(['CGD' => $mistaMain->id, 'CGD – OBRAS' => $mistaOffer->id], SimulationMapService::finesForScenario($p, $mista));
    }

    public function test_a_column_stamped_with_another_scenarios_main_fine_is_not_this_tabs_main_column(): void
    {
        // Revisão r9 I1 / r11 I1: «CGD – FIXA» carimbada com a principal da
        // taxa fixa, num separador mista com uma oferta a mais da CGD — não é a
        // coluna principal deste separador.
        $p = $this->makeProposal();
        $fixa = BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'CGD', 'scenario_type' => 'fixa', 'path' => 'x/f.pdf']);
        [$main, $offer] = $this->twoOfferMap($p);
        FundingSimulationMap::create(['proposal_id' => $p->id, 'scenario_index' => 0, 'scenario_type' => 'mista'] + $this->filled('CGD – FIXA', ['source_bank_fine_id' => $fixa->id]));

        $fines = SimulationMapService::finesForScenario($p, SimulationMapService::scenariosFor($p)[0]);

        $this->assertSame(['CGD' => $main->id, 'CGD – Aquisição + obras' => $offer->id], $fines);
    }

    public function test_hand_made_columns_of_a_bank_without_extra_offers_keep_their_fine(): void
    {
        // Revisão r4 F2: o dump de produção tem colunas «CGD/125.000» e
        // «CGD/160.000» feitas à mão, sem proveniência. Sem ofertas a mais,
        // continuam a resolver a FINE da CGD pelo nome, como em main.
        $p = $this->makeProposal();
        $fine = BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'CGD', 'scenario_type' => 'mista', 'path' => 'x/a.pdf']);
        FundingSimulationMap::create(['proposal_id' => $p->id, 'scenario_index' => 0, 'scenario_type' => 'mista'] + $this->filled('CGD/125.000'));
        FundingSimulationMap::create(['proposal_id' => $p->id, 'scenario_index' => 0, 'scenario_type' => 'mista'] + $this->filled('CGD/160.000'));

        $scenario = SimulationMapService::clientScenarios($p, 0)['scenarios'][0];

        $this->assertSame(['CGD/125.000' => $fine->id, 'CGD/160.000' => $fine->id], $scenario['finesByBank']);
        $this->assertSame(['CGD/125.000', 'CGD/160.000'], SimulationMapService::selectableBanksInScenario($scenario));
    }

    public function test_a_renamed_main_column_keeps_the_main_fine(): void
    {
        // Revisão r7 N1 / r8 F1: com «CGD – Aquisição + obras» ao lado, a GC
        // renomeia «CGD» para «CGD – AQUISIÇÃO» (a proveniência fica). A coluna
        // continua a ser a principal: com FINE, selecionável.
        $p = $this->makeProposal();
        [$main, $offer] = $this->twoOfferMap($p);
        FundingSimulationMap::where('proposal_id', $p->id)->where('bank_name', 'CGD')->update(['bank_name' => 'CGD – AQUISIÇÃO']);

        $scenario = SimulationMapService::clientScenarios($p, 0)['scenarios'][0];

        $this->assertSame(['CGD – AQUISIÇÃO' => $main->id, 'CGD – Aquisição + obras' => $offer->id], $scenario['finesByBank']);
        $this->assertSame(['CGD – AQUISIÇÃO', 'CGD – AQUISIÇÃO + OBRAS'], SimulationMapService::selectableBanksInScenario($scenario));
    }

    public function test_a_stamped_column_whose_fine_moved_to_another_bank_loses_it(): void
    {
        // Revisão r3 N2 / r4 F1: a coluna da CGD carimbada com uma FINE que a
        // GC depois associou ao BPI não pode mostrar ao cliente a FINE do BPI.
        $p = $this->makeProposal();
        [$main, $offer] = $this->twoOfferMap($p);
        FundingSimulationMap::create(['proposal_id' => $p->id, 'scenario_index' => 0, 'scenario_type' => 'mista'] + $this->filled('BPI'));
        $bpi = BankContact::firstOrCreate(['bank_name' => 'BPI']);

        $this->actingAs($this->gc)->patch(route('process.fines.assign-bank', ['id' => $p->id, 'fineId' => $offer->id]), ['bank_contact_id' => $bpi->id])
            ->assertRedirect()->assertSessionHasNoErrors();

        $fines = SimulationMapService::finesForScenario($p, SimulationMapService::scenariosFor($p)[0]);
        // A FINE do BPI nunca aparece na coluna da CGD, e a coluna que era da
        // oferta fica sem FINE (o rascunho da Mida exclui-a).
        $this->assertSame(['CGD' => $main->id, 'BPI' => $offer->id], $fines);

        $draft = (new FineReportWriter($this->fakeProvider('Resumo por banco.', new \stdClass())))->writeFor($p, 0);
        $this->assertSame(['CGD – Aquisição + obras'], $draft['excluded_banks']);
    }

    public function test_a_reissued_main_fine_wins_over_the_one_recorded_on_the_column(): void
    {
        // Revisão r5 R1 / r6 F1: «most recent wins» (MED-1). A coluna «CGD»
        // carimbada com a FINE A; o banco reemite e a B entra pelo
        // carregamento manual (que não apaga nem carimba). O cliente vê a B.
        $p = $this->makeProposal();
        $a = BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'CGD', 'scenario_type' => 'mista', 'path' => 'x/a.pdf']);
        FundingSimulationMap::create(['proposal_id' => $p->id, 'scenario_index' => 0, 'scenario_type' => 'mista'] + $this->filled('CGD', ['source_bank_fine_id' => $a->id]));
        FundingSimulationMap::create(['proposal_id' => $p->id, 'scenario_index' => 0, 'scenario_type' => 'mista'] + $this->filled('CGD HABITAÇÃO', ['source_bank_fine_id' => $a->id]));
        $b = BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'CGD', 'scenario_type' => 'mista', 'path' => 'x/b.pdf']);

        $this->assertSame(['CGD' => $b->id, 'CGD HABITAÇÃO' => $b->id], SimulationMapService::finesForScenario($p, SimulationMapService::scenariosFor($p)[0]));

        // Uma coluna que não é só o banco, carimbada com uma FINE entretanto
        // apagada, fica sem FINE (pode ter sido uma oferta a mais; o rascunho
        // da Mida também a exclui) — a «CGD» continua com a B.
        $a->delete();
        $this->assertSame(['CGD' => $b->id], SimulationMapService::finesForScenario($p, SimulationMapService::scenariosFor($p)[0]));
    }

    public function test_a_bare_column_whose_recorded_fine_was_deleted_finds_the_new_one_by_name(): void
    {
        // Revisão r3 N5 / r4 F3: CGD carimbada com a FINE 1 → apagada → nova
        // FINE da CGD pelo carregamento manual (que não carimba colunas).
        $p = $this->makeProposal();
        $old = BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'CGD', 'scenario_type' => 'mista', 'path' => 'x/a.pdf']);
        FundingSimulationMap::create(['proposal_id' => $p->id, 'scenario_index' => 0, 'scenario_type' => 'mista'] + $this->filled('CGD', ['source_bank_fine_id' => $old->id]));
        $old->delete();
        $new = BankFine::create(['proposal_id' => $p->id, 'bank_name' => 'CGD', 'scenario_type' => 'mista', 'path' => 'x/b.pdf']);

        $this->assertSame(['CGD' => $new->id], SimulationMapService::finesForScenario($p, SimulationMapService::scenariosFor($p)[0]));
    }

    public function test_moving_an_offer_fine_to_another_bank_drops_its_offer_name(): void
    {
        $p = $this->makeProposal();
        $this->withFirstFine($p);
        $offerId = (int) $this->submit($p, $this->extraction($p, 'cgd-obras.pdf'), ['fine_action' => 'new_offer', 'offer_label' => 'Obras'])->json('bank_fine.id');
        $bpi = BankContact::firstOrCreate(['bank_name' => 'BPI']);

        $this->actingAs($this->gc)->patch(route('process.fines.assign-bank', ['id' => $p->id, 'fineId' => $offerId]), ['bank_contact_id' => $bpi->id])
            ->assertRedirect()->assertSessionHasNoErrors();

        $moved = BankFine::findOrFail($offerId);
        $this->assertSame('BPI', $moved->bank_name);
        $this->assertNull($moved->offer_label);
    }

    // ---- the manual upload (no analysis) — validation 29/09, finding 3 ------

    private function uploadManually(Proposal $p, string $file, array $extra = [])
    {
        return $this->actingAs($this->gc)->post(route('process.fines.upload', $p->id), $extra + [
            'file' => \Illuminate\Http\UploadedFile::fake()->create($file, 10, 'application/pdf'),
            'bank_contact_id' => $this->cgd()->id,
            'scenario_type' => 'mista',
        ]);
    }

    public function test_a_manual_upload_into_a_taken_slot_without_a_choice_writes_nothing(): void
    {
        $p = $this->makeProposal();
        $first = $this->withFirstFine($p);

        $this->uploadManually($p, 'cgd-obras.pdf')->assertSessionHasErrors('fine_action');

        $this->assertSame([$first->id], BankFine::where('proposal_id', $p->id)->pluck('id')->all());
    }

    public function test_a_manual_upload_can_be_a_new_comparison_scenario(): void
    {
        $p = $this->makeProposal();
        $first = $this->withFirstFine($p);

        $this->uploadManually($p, 'cgd-obras.pdf', ['fine_action' => 'new_offer', 'offer_label' => 'Obras'])->assertSessionHasNoErrors();

        $fines = BankFine::where('proposal_id', $p->id)->orderBy('id')->get();
        $this->assertCount(2, $fines);
        $this->assertNull($fines[0]->offer_label);
        $this->assertSame('Caixa Geral de Depósitos – Obras', $fines[1]->offer_label);
        $this->assertTrue(Storage::disk('private')->exists($first->path));
    }

    public function test_a_manual_upload_replaces_only_the_chosen_fine_and_repoints_its_column(): void
    {
        $p = $this->makeProposal();
        $first = $this->withFirstFine($p);
        $column = FundingSimulationMap::create(['proposal_id' => $p->id, 'scenario_index' => 0, 'scenario_type' => 'mista', 'bank_name' => 'CGD', 'source_bank_fine_id' => $first->id]);

        $this->uploadManually($p, 'cgd-v2.pdf', ['fine_action' => 'replace', 'replace_fine_id' => $first->id])->assertSessionHasNoErrors();

        $new = BankFine::where('proposal_id', $p->id)->sole();
        $this->assertNotSame($first->id, $new->id);
        $this->assertFalse(Storage::disk('private')->exists($first->path));
        $this->assertSame($new->id, (int) $column->fresh()->source_bank_fine_id);
    }

    /** Validation 29/09 (finding 2): moving an offer never duplicates its name in the new scenario. */
    public function test_moving_an_offer_to_a_scenario_where_its_name_exists_is_refused(): void
    {
        $p = $this->makeProposal();
        $this->withFirstFine($p);
        $offerId = (int) $this->submit($p, $this->extraction($p, 'cgd-obras.pdf'), ['fine_action' => 'new_offer', 'offer_label' => 'Obras'])->json('bank_fine.id');
        $label = BankFine::findOrFail($offerId)->offer_label;
        // The same offer name already lives in «fixa», under the bank's contact.
        BankFine::create(['proposal_id' => $p->id, 'bank_contact_id' => $this->cgd()->id, 'bank_name' => $this->cgd()->bank_name, 'scenario_type' => 'fixa', 'offer_label' => $label, 'path' => "fines/{$p->id}/fixa.pdf", 'original_name' => 'fixa.pdf', 'size' => 1]);

        $this->actingAs($this->gc)->patch(route('process.fines.assign-bank', ['id' => $p->id, 'fineId' => $offerId]), ['scenario_type' => 'fixa'])
            ->assertSessionHasErrors('scenario_type');

        $this->assertSame('mista', BankFine::findOrFail($offerId)->scenario_type);
    }

    /** Validation 29/09 (finding 2): the same rule when the bank was saved under a free-text column name. */
    public function test_moving_an_offer_sees_the_same_bank_saved_under_a_free_text_name(): void
    {
        $p = $this->makeProposal();
        $this->withFirstFine($p);
        $offerId = (int) $this->submit($p, $this->extraction($p, 'cgd-obras.pdf'), ['fine_action' => 'new_offer', 'offer_label' => 'Obras'])->json('bank_fine.id');
        $label = BankFine::findOrFail($offerId)->offer_label;
        // «CGD» typed in a map column, no contact: still the CGD slot.
        BankFine::create(['proposal_id' => $p->id, 'bank_contact_id' => null, 'bank_name' => 'CGD', 'scenario_type' => 'fixa', 'offer_label' => $label, 'path' => "fines/{$p->id}/fixa.pdf", 'original_name' => 'fixa.pdf', 'size' => 1]);

        $this->actingAs($this->gc)->patch(route('process.fines.assign-bank', ['id' => $p->id, 'fineId' => $offerId]), ['scenario_type' => 'fixa'])
            ->assertSessionHasErrors('scenario_type');

        $this->assertSame(1, BankFine::where('proposal_id', $p->id)->where('scenario_type', 'fixa')->where('offer_label', $label)->count());
    }

    // ---- o rascunho da Mida --------------------------------------------------

    private function fakeProvider(string $reply, \stdClass $captured): MidaProvider
    {
        return new class($captured, $reply) implements MidaProvider {
            public function __construct(private \stdClass $captured, private string $reply)
            {
            }

            public function chat(array $messages, array $tools = []): array
            {
                foreach ($messages as $m) {
                    if (($m['role'] ?? null) === 'user') {
                        $this->captured->user = $m['content'];
                    }
                }

                return ['content' => $this->reply, 'tool_calls' => [], 'finish_reason' => 'stop', 'prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0];
            }

            public function name(): string
            {
                return 'fake-model';
            }
        };
    }

    public function test_the_mida_draft_carries_both_cgd_offers_with_their_own_acquisition_value(): void
    {
        $p = $this->makeProposal();
        [$main, $offer] = $this->twoOfferMap($p);
        FundingSimulationMap::where('proposal_id', $p->id)->where('bank_name', 'CGD')->update(['valor_aquisicao' => '200.000,00']);
        FundingSimulationMap::where('proposal_id', $p->id)->where('bank_name', 'CGD – Aquisição + obras')->update(['valor_aquisicao' => '235.000,00']);

        $draft = "Na CGD, com um valor de aquisição de 200.000€, a prestação mensal é de 800,00€.\n\n"
            . 'Na CGD – Aquisição + obras, com um valor de aquisição de 235.000€, a prestação mensal é de 950,00€.';
        $captured = new \stdClass();
        $result = (new FineReportWriter($this->fakeProvider($draft, $captured)))->writeFor($p, 0);

        // As duas ofertas seguem para o modelo, nenhuma é «órfã» da outra.
        $this->assertSame([], $result['excluded_banks']);
        $this->assertStringContainsString('- Banco: CGD – Aquisição + obras', $captured->user);
        $this->assertMatchesRegularExpression('/- Banco: CGD\R/u', $captured->user);
        // E o valor de aquisição de cada uma é o da SUA coluna (antes, «CGD –
        // Aquisição + obras» nomeava também a coluna «CGD» e o rascunho era
        // rejeitado por um valor de aquisição «que não é o do Banco CGD»).
        $this->assertStringContainsString('235.000€', $result['draft']);
    }

    public function test_a_bare_cgd_mention_may_carry_either_cgd_offer_but_never_another_value(): void
    {
        // Revisão r1 F1: o modelo escreve «Na CGD, para aquisição e obras, …
        // 235.000€». Com duas propostas da CGD, «CGD» sozinho pode ser qualquer
        // uma — o valor tem de ser o de UMA delas.
        $make = function (): Proposal {
            $p = $this->makeProposal();
            $this->twoOfferMap($p);
            // O montante do empréstimo (260.000) é um número do mapa, mas não
            // um valor de aquisição de nenhuma das duas propostas.
            FundingSimulationMap::where('proposal_id', $p->id)->where('bank_name', 'CGD')->update(['valor_aquisicao' => '200.000,00', 'loan_amount' => '260.000,00']);
            FundingSimulationMap::where('proposal_id', $p->id)->where('bank_name', 'CGD – Aquisição + obras')->update(['valor_aquisicao' => '235.000,00']);

            return $p;
        };
        $captured = new \stdClass();
        $ok = (new FineReportWriter($this->fakeProvider('Na CGD, para aquisição e obras, com um valor de aquisição de 235.000€, a prestação mensal é de 950,00€.', $captured)))->writeFor($make(), 0);
        $this->assertStringContainsString('235.000€', $ok['draft']);
        // O prompt pede o nome exato de cada coluna.
        $this->assertStringContainsString('há mais do que uma proposta do mesmo banco («CGD» e «CGD – Aquisição + obras»)', $captured->user);

        // Revisão r3 N3: a linha não traz algarismos — um «2%» inventado continua recusado.
        $invented = null;
        try {
            (new FineReportWriter($this->fakeProvider('Na CGD a TAN é de 2% e a prestação mensal é de 800,00€.', new \stdClass())))->writeFor($make(), 0);
        } catch (\RuntimeException $e) {
            $invented = $e->getMessage();
        }
        $this->assertStringContainsString('(2%)', (string) $invented);

        $message = null;
        try {
            (new FineReportWriter($this->fakeProvider('Na CGD, com um valor de aquisição de 260.000€, a prestação mensal é de 800,00€.', new \stdClass())))->writeFor($make(), 0);
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
        }
        $this->assertStringContainsString('Valor de Aquisição', (string) $message);
    }

    public function test_with_both_cgd_columns_renamed_a_bare_cgd_may_be_either_but_a_full_name_is_strict(): void
    {
        // Revisão r10 F3.
        $make = function (): Proposal {
            $p = $this->makeProposal();
            $this->twoOfferMap($p);
            FundingSimulationMap::where('proposal_id', $p->id)->where('bank_name', 'CGD')->update(['bank_name' => 'CGD – Aquisição', 'valor_aquisicao' => '200.000,00']);
            FundingSimulationMap::where('proposal_id', $p->id)->where('bank_name', 'CGD – Aquisição + obras')->update(['valor_aquisicao' => '235.000,00']);

            return $p;
        };
        $ok = (new FineReportWriter($this->fakeProvider('Na CGD, com um valor de aquisição de 235.000€, a prestação mensal é de 950,00€.', new \stdClass())))->writeFor($make(), 0);
        $this->assertStringContainsString('235.000€', $ok['draft']);

        $message = null;
        try {
            (new FineReportWriter($this->fakeProvider('Na CGD – Aquisição + obras, com um valor de aquisição de 200.000€, a prestação mensal é de 950,00€.', new \stdClass())))->writeFor($make(), 0);
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
        }
        $this->assertStringContainsString('CGD – Aquisição + obras', (string) $message);
    }

    public function test_deleting_one_offer_excludes_only_that_column_from_the_draft(): void
    {
        $p = $this->makeProposal();
        [, $offer] = $this->twoOfferMap($p);
        $offer->delete();

        $captured = new \stdClass();
        $result = (new FineReportWriter($this->fakeProvider('Resumo por banco.', $captured)))->writeFor($p, 0);

        $this->assertSame(['CGD – Aquisição + obras'], $result['excluded_banks']);
        $this->assertMatchesRegularExpression('/- Banco: CGD\R/u', $captured->user);
    }

    // ---- RGPD ----------------------------------------------------------------

    public function test_the_consent_withdrawal_purge_clears_the_offer_label(): void
    {
        $p = $this->makeProposal();
        $this->withFirstFine($p);
        $this->submit($p, $this->extraction($p, 'cgd-obras.pdf'), ['fine_action' => 'new_offer', 'offer_label' => 'Obras da casa da Maria'])->assertOk();
        $neighbour = $this->makeProposal();
        $this->withFirstFine($neighbour);
        $this->submit($neighbour, $this->extraction($neighbour, 'cgd-obras.pdf'), ['fine_action' => 'new_offer', 'offer_label' => 'Obras vizinho'])->assertOk();

        // O cliente escolheu a oferta a mais: o nome dela ficou em selected_bank_name.
        $p->forceFill(['selected_bank_name' => 'Caixa Geral de Depósitos – Obras da casa da Maria'])->save();
        $neighbour->forceFill(['selected_bank_name' => 'BPI'])->save();

        $purge = new \ReflectionMethod(RgpdConsentWithdrawalService::class, 'purgeFines');
        $purge->setAccessible(true);
        $purge->invoke(null, $p->fresh());

        // Âncora: a linha fica (auditoria), expurgada.
        $row = BankFine::where('proposal_id', $p->id)->whereNotNull('purged_at')->where('scenario_type', 'mista')->orderByDesc('id')->first();
        $this->assertNotNull($row?->purged_at);
        $this->assertSame(0, BankFine::where('proposal_id', $p->id)->whereNotNull('offer_label')->count());
        // Fica só o banco escolhido (o da FINE dessa oferta).
        $this->assertSame('Caixa Geral de Depósitos', $p->fresh()->selected_bank_name);
        // O processo vizinho fica intacto.
        $this->assertSame('Caixa Geral de Depósitos – Obras vizinho', BankFine::where('proposal_id', $neighbour->id)->whereNotNull('offer_label')->value('offer_label'));
        $this->assertSame('BPI', $neighbour->fresh()->selected_bank_name);
        // E um nome que já é só o banco fica como está.
        $purge->invoke(null, $neighbour->fresh());
        $this->assertSame('BPI', $neighbour->fresh()->selected_bank_name);
        // Revisão r3 N4 / r4 F4: um banco fora da tabela de aliases também
        // não guarda o texto livre da oferta.
        $third = $this->makeProposal();
        $third->forceFill(['selected_bank_name' => 'Banco CTT – obras da casa da Maria'])->save();
        $purge->invoke(null, $third->fresh());
        $this->assertStringNotContainsString('Maria', (string) $third->fresh()->selected_bank_name);
        $this->assertNotSame('', (string) $third->fresh()->selected_bank_name);
    }
}

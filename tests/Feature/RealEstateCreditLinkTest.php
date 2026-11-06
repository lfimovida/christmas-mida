<?php

namespace Tests\Feature;

use App\Models\Proposal;
use App\Models\RealEstateProcess;
use App\Models\User;
use App\Support\ProcessManagementAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * Ligação à análise de crédito — LF-100244 (ecrãs 55 e 56 do XD).
 *
 * Resposta da Margarida (09/09, Q7): ao entrar na etapa «Processo em Análise
 * de Crédito» mostra-se o que um consultor vê numa análise, e **o trabalho
 * passa para a Gestora de Crédito**.
 *
 * O que estes testes protegem:
 *
 *  1. **Liga, não duplica.** O que se cria é uma `proposals` do sector 2, com
 *     a Gestora atribuída pelas regras que já existem (LF-148), e o
 *     imobiliário guarda só o id. E o bloco de pós-commit vai todo: sem ele o
 *     processo fica invisível para a triagem e sem RGPD (o aviso que a
 *     conversão de lead deixou escrito).
 *  2. **O que o ecrã mostra é lido ao vivo**, nunca copiado.
 *  3. **O «Aceder aqui» só existe para quem consegue mesmo entrar** — senão
 *     era o «Ver» sem destino da F3 outra vez.
 */
class RealEstateCreditLinkTest extends TestCase
{
    use RefreshDatabase, MakesRealEstateProcesses;

    private User $consultant;

    private RealEstateProcess $process;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        $this->pinBusinessSectorIds();
        $this->seed(\Database\Seeders\ProposalStatusSeeder::class);
        Storage::fake('private');
        Storage::fake('public');

        $this->consultant = $this->userWithRole('RealEstateAgent');
        $this->process = $this->makeAdvertisedProcess($this->consultant);
    }

    // ------------------------------------------- dentro da empresa (ecrã 56)

    public function test_the_handoff_opens_a_real_credit_process_for_the_buyer(): void
    {
        $offer = $this->acceptedOffer();

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.open-credit-analysis', ['id' => $this->process->id]))
            ->assertSessionHasNoErrors();

        $proposal = Proposal::where('business_sector_id', 2)->firstOrFail();
        $process = $this->process->fresh();

        $this->assertSame($proposal->id, (int) $process->credit_proposal_id);
        $this->assertSame(RealEstateProcess::CREDIT_MODE_INTERNAL, $process->credit_mode);
        $this->assertSame($this->consultant->id, (int) $process->credit_handoff_by);
        $this->assertNotNull($process->credit_handoff_at);

        // O cliente do crédito é o COMPRADOR, não o proprietário.
        $holder = $proposal->proposalDetails->accountHolders->first();
        $this->assertSame($offer->buyer_name, $holder->name);
        $this->assertSame($offer->buyer_email, $holder->email);
        $this->assertNotSame($this->process->owner_name, $holder->name);

        // E o capital pedido, por omissão, é o valor da proposta.
        $this->assertEquals((float) $offer->amount, (float) $proposal->proposalDetails->requested_capital);
    }

    /**
     * O bloco de pós-commit que a conversão de lead avisa que não se pode
     * saltar: sem ele o processo fica fora da triagem das Gestoras.
     */
    public function test_the_handoff_follows_the_lf148_assignment_rules(): void
    {
        $gc = $this->userWithRole('CreditTeamManager');
        $this->consultant->forceFill(['default_credit_manager_id' => $gc->id])->save();
        $this->acceptedOffer();

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.open-credit-analysis', ['id' => $this->process->id]))
            ->assertSessionHasNoErrors();

        $proposal = Proposal::where('business_sector_id', 2)->firstOrFail();

        $this->assertSame($gc->id, (int) $proposal->credit_manager_id);
        // «RGPD enviado» e não «Novo»: é a prova de que o bloco de pós-commit
        // correu — é o pedido de consentimento que empurra a etapa.
        $this->assertSame('RGPD enviado', $proposal->stage);
        $this->assertDatabaseHas('proposal_rgpd_consents', ['proposal_id' => $proposal->id]);
        // O histórico diz de onde veio. A linha da criação não é a última —
        // a atribuição da Gestora escreve outra a seguir —, por isso procura-se
        // em vez de se assumir a ordem.
        $this->assertTrue(
            $proposal->proposalStatusHistory()->get()
                ->contains(fn ($h) => str_contains((string) $h->description, $this->process->number)),
            'O histórico do processo de crédito devia nomear o processo de imobiliário de origem.'
        );
    }

    public function test_the_handoff_is_idempotent(): void
    {
        $this->acceptedOffer();

        foreach ([1, 2] as $_) {
            $this->actingAs($this->consultant)
                ->post(route('real-estate.process.open-credit-analysis', ['id' => $this->process->id]))
                ->assertSessionHasNoErrors();
        }

        $this->assertSame(1, Proposal::where('business_sector_id', 2)->count());
    }

    /**
     * Two requests that both loaded the process before either opened credit —
     * a double click, or two consultants at once. The first test above goes
     * through the controller, which reloads the process each time, so it could
     * not see this: here the second call gets the STALE model.
     */
    public function test_a_second_open_with_a_stale_process_reuses_the_first(): void
    {
        $offer = $this->acceptedOffer();
        $staleA = RealEstateProcess::find($this->process->id);
        $staleB = RealEstateProcess::find($this->process->id);

        $first = \App\Services\RealEstateCreditHandoff::open($staleA, $offer, $this->consultant);
        $second = \App\Services\RealEstateCreditHandoff::open($staleB, $offer, $this->consultant);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Proposal::where('business_sector_id', 2)->count());
        $this->assertSame($first->id, (int) $this->process->fresh()->credit_proposal_id);
        // The stale model now tells the truth too.
        $this->assertSame($first->id, (int) $staleB->credit_proposal_id);
    }

    /** A database failure is logged and the consultant sees a plain sentence, never SQL. */
    public function test_a_database_failure_is_logged_and_never_shown_raw(): void
    {
        $this->acceptedOffer();
        \Illuminate\Support\Facades\Log::spy();

        Proposal::creating(function () {
            throw new \Illuminate\Database\QueryException('mysql', 'insert into `proposals` (`secret_column`) values (?)', [1], new \Exception('SQLSTATE[23000]: boom'));
        });

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.open-credit-analysis', ['id' => $this->process->id]))
            ->assertSessionHasErrors('credit');

        $message = session('errors')->first('credit');
        $this->assertSame('Não foi possível abrir o processo de crédito. Tenta novamente.', $message);
        $this->assertStringNotContainsString('SQLSTATE', $message);
        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')->once();
        $this->assertSame(0, Proposal::where('business_sector_id', 2)->count());
    }

    public function test_there_is_no_handoff_without_a_deal(): void
    {
        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.open-credit-analysis', ['id' => $this->process->id]))
            ->assertSessionHasErrors('credit');

        $this->assertSame(0, Proposal::where('business_sector_id', 2)->count());
    }

    public function test_a_buyer_without_any_contact_cannot_be_handed_over(): void
    {
        $offer = $this->makeRegisteredOffer($this->process, ['buyer_email' => null, 'buyer_phone' => null]);
        $this->accept($offer);

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.open-credit-analysis', ['id' => $this->process->id]))
            ->assertSessionHasErrors('credit');
    }

    /** A escolha do proprietário chega para abrir a análise; não é preciso aceitar. */
    public function test_an_offer_chosen_by_the_owner_is_enough_to_open_the_analysis(): void
    {
        $offer = $this->makeRegisteredOffer($this->process);
        $request = \App\Models\RealEstateOfferChoiceRequest::dispatchForProcess(
            $this->process->fresh(), collect([$offer]), $this->consultant->id
        );
        $request->update(['chosen_offer_id' => $offer->id, 'chosen_at' => now()]);

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.open-credit-analysis', ['id' => $this->process->id]))
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Proposal::where('business_sector_id', 2)->count());
    }

    // -------------------------------------------- o que o ecrã diz (ao vivo)

    public function test_the_screen_reads_the_credit_process_live_and_never_a_copy(): void
    {
        $this->acceptedOffer();
        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.open-credit-analysis', ['id' => $this->process->id]));

        $this->assertSame('RGPD enviado', $this->creditPayload()['proposal']['stage']);

        // A etapa muda do lado do crédito; o imobiliário passa a dizer isso,
        // sem ninguém ter escrito nada no processo de imobiliário.
        Proposal::where('business_sector_id', 2)->firstOrFail()->forceFill(['stage' => 'Documentos Aprovados'])->save();

        $this->assertSame('Documentos Aprovados', $this->creditPayload()['proposal']['stage']);
        $this->assertDatabaseMissing('real_estate_processes', ['stage' => 'Documentos Aprovados']);
    }

    /**
     * LF-1628 validation (F3): the portal robot writes its entry/exit to the
     * credit process history; that is not a change to the process, so the
     * card's «Última alteração» does not move. A person's row still does.
     */
    public function test_the_portal_robot_rows_do_not_move_the_last_change_of_the_credit_card(): void
    {
        $this->acceptedOffer();
        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.open-credit-analysis', ['id' => $this->process->id]));
        $credit = Proposal::where('business_sector_id', 2)->firstOrFail();
        \App\Models\ProposalStatusHistory::create(['proposal_id' => $credit->id, 'proposal_status_id' => $credit->proposal_status_id, 'user_id' => $this->consultant->id, 'description' => 'Nota de teste.']);
        $before = $this->creditPayload()['proposal']['last_change_formatted'];
        $this->assertNotNull($before);

        $this->travel(2)->days();
        \App\Models\ProposalStatusHistory::create(['proposal_id' => $credit->id, 'proposal_status_id' => $credit->proposal_status_id, 'user_id' => null, 'description' => 'Robô dos portais: ligação ao Portal das Finanças terminada às 01-01-2026 10:00:00 sem entrada do robô (cancelada pelo cliente).']);
        $this->assertSame($before, $this->creditPayload()['proposal']['last_change_formatted']);

        // a platform row that is not the robot's still counts, as before
        \App\Models\ProposalStatusHistory::create(['proposal_id' => $credit->id, 'proposal_status_id' => $credit->proposal_status_id, 'user_id' => null, 'description' => 'Documentos enviados aos bancos.']);
        $this->assertSame(now()->format('d-m-Y H:i'), $this->creditPayload()['proposal']['last_change_formatted']);
    }

    /**
     * LF-100416 — com o processo de crédito aberto em «Propostas Recebidas»,
     * o cartão «Análise de Crédito» mandava mudar para «Processo em Análise de
     * Crédito» enquanto o cartão de etapa (pendingReason) dizia, e bem,
     * «CPCV»: o automatismo nunca salta o CPCV. Os dois cartões dizem agora o
     * mesmo passo; no CPCV o passo é a etapa do crédito; depois dela, nada.
     */
    public function test_the_credit_card_names_the_same_next_step_as_the_stage_card(): void
    {
        $this->acceptedOffer();
        $this->process->forceFill(['stage' => 'Propostas Recebidas'])->save();
        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.open-credit-analysis', ['id' => $this->process->id]))
            ->assertSessionHasNoErrors();
        $this->assertSame('Propostas Recebidas', $this->process->fresh()->stage, 'aberto antes do CPCV, espera');

        $hint = $this->creditPayload()['open_hint'];
        $stageCard = \App\Services\RealEstateStageAutoAdvance::pendingReason($this->process->fresh());

        // Âncora: o cartão de etapa diz «CPCV» — é a referência.
        $this->assertStringStartsWith('Passar a «CPCV» é contigo', $stageCard);
        $this->assertStringContainsString('Passar a «CPCV» é contigo', $hint);
        $this->assertStringNotContainsString('muda a etapa deste processo para «Processo em Análise de Crédito»', $hint);
        $this->assertStringContainsString('a seguir o processo avança sozinho', $hint);

        // Com o automatismo desligado não se promete o avanço sozinho.
        $this->process->forceFill(['auto_advance_enabled' => false])->save();
        $manual = $this->creditPayload()['open_hint'];
        $this->assertStringContainsString('Passar a «CPCV» é contigo', $manual);
        $this->assertStringNotContainsString('sozinho', $manual);

        // No CPCV (automatismo desligado, senão já teria avançado sozinho) o
        // passo é a etapa do crédito.
        $this->process->forceFill(['stage' => 'CPCV', 'auto_advance_enabled' => false])->save();
        $this->assertSame(
            'O processo de crédito já está aberto — muda a etapa deste processo para «Processo em Análise de Crédito».',
            $this->creditPayload()['open_hint']
        );

        // Já na etapa do crédito ou depois dela: não há passo a pedir.
        $this->process->forceFill(['stage' => RealEstateProcess::CREDIT_STAGE])->save();
        $this->assertNull($this->creditPayload()['open_hint']);
        $this->process->forceFill(['stage' => 'Escriturado'])->save();
        $this->assertNull($this->creditPayload()['open_hint']);
    }

    /**
     * Um Agente Imobiliário não entra em /processos hoje, e por isso não leva
     * um botão que lhe daria 404.
     */
    public function test_the_real_estate_agent_gets_no_link_he_cannot_follow(): void
    {
        $this->acceptedOffer();
        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.open-credit-analysis', ['id' => $this->process->id]));

        $this->assertFalse($this->creditPayload()['can_open_module']);
        // E a razão é mesmo essa: o módulo de crédito não o deixa entrar.
        $this->actingAs($this->consultant)->get('/processos')->assertNotFound();
    }

    /**
     * E o papel não chega: um Consultor abre /processos e ainda assim leva 404
     * num processo que não é dele. O link só aparece quando ABRE mesmo — é a
     * mesma consulta do módulo de crédito a responder à pergunta.
     */
    public function test_the_link_appears_only_when_it_actually_opens(): void
    {
        $handled = $this->userWithRole('Consultant');
        $stranger = $this->userWithRole('Consultant');

        // O processo de imobiliário passa a ser do Consultor, e é ele o
        // responsável do processo de crédito que se abrir.
        $this->process->forceFill(['assigned_user_id' => $handled->id, 'creator_id' => $handled->id])->save();
        $this->acceptedOffer();
        $this->actingAs($handled)
            ->post(route('real-estate.process.open-credit-analysis', ['id' => $this->process->id]))
            ->assertSessionHasNoErrors();

        $payload = $this->payloadFor($handled);
        $this->assertTrue($payload['can_open_module']);
        $this->actingAs($handled)->get($payload['proposal']['detail_url'])->assertOk();

        // Um Consultor de fora: vê o módulo, não vê ESTE processo. Sem link.
        $this->process->forceFill(['assigned_user_id' => $stranger->id])->save();
        $strangerPayload = $this->payloadFor($stranger);

        $this->assertFalse($strangerPayload['can_open_module']);
        $this->actingAs($stranger)->get($strangerPayload['proposal']['detail_url'])->assertNotFound();
    }

    /**
     * H2 — o papel não é a pergunta certa quando o utilizador tem mais do que um.
     *
     * `checkAccess()` lê `getRoleNames()->first()`; o `userSeesProposal()` lia
     * `hasAnyRole()`. Um MarketingDirector + CEO (o primeiro papel fora da
     * lista, o segundo dentro) passava numa e era recusado na outra: o link
     * desenhava-se e dava 404. É o «Ver» sem destino da F3, na funcionalidade
     * construída para o impedir.
     */
    public function test_a_user_with_two_roles_is_asked_the_same_question_as_the_door(): void
    {
        // Primeiro papel FORA da lista do crédito (mas DENTRO do imobiliário,
        // senão nem abria este processo), segundo DENTRO da lista do crédito.
        //
        // SuperAdmin e não RealEstateAgent porque o `getRoleNames()` ordena
        // pelo id do papel, e o RolesSeeder cria o SuperAdmin em primeiro e o
        // RealEstateAgent em último: com o Agente, o primeiro papel saía «CEO»
        // e o teste testava o contrário do que diz. Medido, não assumido.
        $twoRoles = $this->userWithRole('SuperAdmin');
        $twoRoles->assignRole('CEO');
        $twoRoles = $twoRoles->fresh();

        // A premissa do teste, afirmada e não assumida: se a ordem dos papéis
        // mudar, isto fica vermelho em vez de o teste ficar vazio.
        $this->assertSame('SuperAdmin', $twoRoles->getRoleNames()->first());
        $this->assertNotContains('SuperAdmin', ProcessManagementAccess::ROLES);
        $this->assertTrue($twoRoles->hasAnyRole(ProcessManagementAccess::ROLES));

        // **É ELE o responsável do processo**, e é ele que abre o crédito: o
        // `getFilteredProposalsQuery()` diria que sim (a proposta é dele), por
        // isso o único que o pode travar é o predicado do papel.
        //
        // Sem isto o teste era vazio: com o processo do consultor, a consulta
        // recusava sozinha e o predicado nunca chegava a ser carregado — medido
        // pelo revisor, que repôs o defeito e viu a classe inteira ficar verde.
        $this->process->forceFill([
            'assigned_user_id' => $twoRoles->id,
            'creator_id' => $twoRoles->id,
        ])->save();
        $this->acceptedOffer();

        $this->actingAs($twoRoles)
            ->post(route('real-estate.process.open-credit-analysis', ['id' => $this->process->id]))
            ->assertSessionHasNoErrors();

        $proposal = Proposal::where('business_sector_id', 2)->firstOrFail();
        $this->assertSame($twoRoles->id, (int) $proposal->creator_id);

        // A porta recusa-o — pelo papel, e só pelo papel.
        $this->actingAs($twoRoles)->get('/processos')->assertNotFound();
        $this->actingAs($twoRoles)
            ->get(route('process.detail', ['processId' => $proposal->id]))
            ->assertNotFound();

        // Por isso o ecrã não lhe pode oferecer o link.
        $this->assertFalse($this->payloadFor($twoRoles)['can_open_module']);
    }

    /**
     * A matriz completa do acesso a `/processos` vive no
     * ProcessManagementAccessMatrixTest (L3). Aqui fica só o que esta fatia
     * promete: o imobiliário não alargou a lista.
     */
    public function test_this_slice_did_not_widen_the_credit_access_list(): void
    {
        $this->assertContains('Consultant', ProcessManagementAccess::ROLES);
        $this->assertNotContains('RealEstateAgent', ProcessManagementAccess::ROLES);
        $this->assertNotContains('RealEstateManager', ProcessManagementAccess::ROLES);
    }

    /**
     * H1 — a guarda que o `updateCreditMode` anuncia tem de valer na porta do
     * lado. Sem isto, o upload do «crédito aprovado» punha `credit_mode` em
     * «externa» com uma `proposals` do sector 2 ainda aberta, com Gestora
     * atribuída e RGPD disparado — um órfão a um clique de distância no mesmo
     * ecrã.
     */
    public function test_the_approval_upload_cannot_orphan_an_open_credit_process(): void
    {
        $this->acceptedOffer();
        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.open-credit-analysis', ['id' => $this->process->id]))
            ->assertSessionHasNoErrors();

        // A porta da frente já recusava.
        $this->actingAs($this->consultant)
            ->patch(route('real-estate.process.update-credit-mode', ['id' => $this->process->id]), [
                'credit_mode' => RealEstateProcess::CREDIT_MODE_EXTERNAL,
            ])
            ->assertSessionHasErrors('credit_mode');

        // A do lado também tem de recusar.
        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.upload-credit-approval', ['id' => $this->process->id]), [
                'file' => UploadedFile::fake()->create('aprovacao.pdf', 30, 'application/pdf'),
            ])
            ->assertSessionHasErrors('file');

        $process = $this->process->fresh();
        $this->assertSame(RealEstateProcess::CREDIT_MODE_INTERNAL, $process->credit_mode);
        $this->assertNull($process->credit_approval_document_id);
        $this->assertDatabaseMissing('documents', ['document_type' => 'credit_approval']);
    }

    /**
     * M1 — aceitar OUTRA proposta depois da entrega deixava duas verdades: o
     * ecrã mostrava o comprador B e o processo de crédito tinha o A como
     * titular, sem forma de corrigir (o `open()` é idempotente).
     */
    public function test_accepting_a_different_offer_after_the_handoff_is_refused(): void
    {
        $first = $this->acceptedOffer();
        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.open-credit-analysis', ['id' => $this->process->id]))
            ->assertSessionHasNoErrors();

        $second = $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Bruno Outro', 'amount' => 235000]);

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.accept-offer', ['id' => $this->process->id, 'offerId' => $second->id]))
            ->assertSessionHasErrors('offers');

        $this->assertNull($second->fresh()->accepted_at);
        $this->assertNotNull($first->fresh()->accepted_at);
        $this->assertSame($first->id, (int) $this->process->fresh()->credit_offer_id);
    }

    /** Aceitar de novo a MESMA proposta continua a passar — não é uma troca. */
    public function test_re_accepting_the_same_offer_after_the_handoff_still_works(): void
    {
        $offer = $this->acceptedOffer();
        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.open-credit-analysis', ['id' => $this->process->id]))
            ->assertSessionHasNoErrors();

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.accept-offer', ['id' => $this->process->id, 'offerId' => $offer->id]))
            ->assertSessionHasNoErrors();

        $this->assertNotNull($offer->fresh()->accepted_at);
    }

    // ------------------ H1 (2.ª ronda): o negócio não muda debaixo do crédito

    /**
     * A sequência que a enumeração das portas não apanhou, e que acaba com uma
     * acção de alguém de fora.
     *
     * aceitar A → abrir o crédito → **recusar A** (sem guarda) → **enviar ao
     * proprietário uma lista nova com B** (sem guarda) → **o proprietário
     * escolhe B pelo link público**.
     *
     * Antes: o `dealOffer()` caía no ramo da escolha e devolvia B — o ecrã
     * mostrava o comprador B ao lado de um processo de crédito cujo titular é
     * A. Era o estado do M1, pela porta do lado, com o último passo dado de
     * fora.
     *
     * A correcção não é uma quarta guarda: com o crédito aberto, o negócio **é**
     * o `credit_offer_id`. Uma autoridade, em vez de uma guarda por endpoint
     * que a porta seguinte volta a esquecer.
     */
    public function test_the_deal_cannot_change_under_an_open_credit_process(): void
    {
        $a = $this->acceptedOffer();
        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.open-credit-analysis', ['id' => $this->process->id]))
            ->assertSessionHasNoErrors();

        $b = $this->makeRegisteredOffer($this->process, ['buyer_name' => 'Bruno Outro', 'amount' => 236000]);

        // 1) recusar a proposta do crédito — não há guarda, e não se acrescenta.
        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.reject-offer', ['id' => $this->process->id, 'offerId' => $a->id]), [
                'reason' => 'O comprador mudou de ideias.',
            ])
            ->assertSessionHasNoErrors();

        // 2) enviar ao proprietário uma lista nova, só com a B.
        $request = \App\Models\RealEstateOfferChoiceRequest::dispatchForProcess(
            $this->process->fresh(), collect([$b]), $this->consultant->id
        );

        // 3) o proprietário escolhe a B pelo link público.
        $this->post(route('public.real-estate-offer-choice.choose', ['token' => $request->token]), ['offer_id' => $b->id])
            ->assertRedirect();
        $this->assertSame($b->id, (int) $request->fresh()->chosen_offer_id);

        // O negócio continua a ser o A — o que o processo de crédito diz.
        $process = $this->process->fresh();
        $this->assertSame($a->id, $process->dealOffer()?->id);
        $this->assertTrue($process->dealIsPinnedByCredit());

        // E os dois ecrãs concordam com o titular do processo de crédito.
        $props = $this->actingAs($this->consultant)
            ->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->viewData('page')['props']['process'];

        $this->assertSame($a->buyer_name, $props['credit']['deal']['buyer_name']);
        $this->assertSame($a->buyer_name, $props['cpcv']['deal']['buyer_name']);
        // E o que o ecrã diz é o que o outro módulo tem: o titular da proposta
        // de crédito. É a comparação que faltava — sem ela, os dois lados
        // podiam concordar entre si e discordar do crédito.
        $this->assertSame($a->buyer_name, $this->creditHolderName());
        $this->assertNotSame($b->buyer_name, $this->creditHolderName());
    }

    /**
     * A variante curta: recusar a proposta do crédito deixava o ecrã com um
     * crédito aberto e `deal: null` — menos grave, mas o mesmo buraco.
     *
     * Agora o negócio continua a ser ela, e o ecrã **diz que já não está em
     * vigor** em vez de fingir que não há negócio.
     */
    public function test_a_rejected_credit_offer_stays_the_deal_and_the_screen_says_it_is_not_live(): void
    {
        $a = $this->acceptedOffer();
        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.open-credit-analysis', ['id' => $this->process->id]))
            ->assertSessionHasNoErrors();

        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.reject-offer', ['id' => $this->process->id, 'offerId' => $a->id]), [
                'reason' => 'Desistiu.',
            ])
            ->assertSessionHasNoErrors();

        $props = $this->actingAs($this->consultant)
            ->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->viewData('page')['props']['process'];

        foreach (['credit', 'cpcv'] as $card) {
            $deal = $props[$card]['deal'];
            $this->assertNotNull($deal, $card);
            $this->assertSame($a->buyer_name, $deal['buyer_name'], $card);
            // O que torna isto honesto: o estado vai junto.
            $this->assertFalse($deal['is_live'], $card);
            $this->assertTrue($deal['pinned_by_credit'], $card);
            $this->assertSame('recusada', $deal['status'], $card);
        }
    }

    /** Sem crédito aberto, o negócio continua a ser derivado como antes. */
    public function test_without_a_credit_process_the_deal_is_still_derived(): void
    {
        $offer = $this->makeRegisteredOffer($this->process);
        $this->accept($offer);

        $this->assertSame($offer->id, $this->process->fresh()->dealOffer()?->id);
        $this->assertFalse($this->process->fresh()->dealIsPinnedByCredit());

        $offer->update(['rejected_at' => now()]);
        $this->assertNull($this->process->fresh()->dealOffer());
    }

    private function creditHolderName(): string
    {
        $proposal = Proposal::where('business_sector_id', 2)->firstOrFail();

        return $proposal->proposalDetails->accountHolders->first()->name;
    }

    // --------------------------------------------- fora da empresa (ecrã 55)

    public function test_the_external_route_stores_the_approval_on_the_private_disk(): void
    {
        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.upload-credit-approval', ['id' => $this->process->id]), [
                'file' => UploadedFile::fake()->create('aprovacao.pdf', 30, 'application/pdf'),
            ])
            ->assertSessionHasNoErrors();

        $process = $this->process->fresh();
        $document = $process->creditApprovalDocument;

        $this->assertSame(RealEstateProcess::CREDIT_MODE_EXTERNAL, $process->credit_mode);
        $this->assertFalse((bool) $document->is_public);
        $this->assertTrue(Storage::disk('private')->exists($document->path));
        $this->assertNull($document->house_id);
    }

    public function test_an_svg_is_never_accepted_as_a_credit_approval(): void
    {
        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.upload-credit-approval', ['id' => $this->process->id]), [
                'file' => UploadedFile::fake()->createWithContent('x.svg', '<svg onload="alert(1)"></svg>'),
            ])
            ->assertSessionHasErrors('file');

        $this->assertDatabaseMissing('documents', ['document_type' => 'credit_approval']);
    }

    /** Mudar de via com um processo de crédito aberto deixaria-o órfão. */
    public function test_the_route_cannot_be_switched_once_a_credit_process_exists(): void
    {
        $this->acceptedOffer();
        $this->actingAs($this->consultant)
            ->post(route('real-estate.process.open-credit-analysis', ['id' => $this->process->id]));

        $this->actingAs($this->consultant)
            ->patch(route('real-estate.process.update-credit-mode', ['id' => $this->process->id]), [
                'credit_mode' => RealEstateProcess::CREDIT_MODE_EXTERNAL,
            ])
            ->assertSessionHasErrors('credit_mode');

        $this->assertSame(RealEstateProcess::CREDIT_MODE_INTERNAL, $this->process->fresh()->credit_mode);
    }

    // --------------------------------------------------------- permissões

    public function test_a_director_who_only_watches_cannot_hand_the_process_over(): void
    {
        $this->acceptedOffer();
        $director = $this->userWithRole('OperationsDirector');

        $this->actingAs($director)
            ->post(route('real-estate.process.open-credit-analysis', ['id' => $this->process->id]))
            ->assertForbidden();

        $this->assertSame(0, Proposal::where('business_sector_id', 2)->count());
    }

    // ----------------------------------------------------------- helpers

    /**
     * Fixa os ids dos sectores de negócio.
     *
     * O módulo de crédito grava `business_sector_id = 2` à mão
     * (ProcessManagementController::store), e este serviço faz o mesmo para
     * ficar do lado do que já existe. O contador AUTO_INCREMENT do InnoDB
     * **não recua** com o rollback do RefreshDatabase: sem isto, o segundo
     * teste desta classe criava «Financiamentos» com o id 5 e a procura do
     * estado da proposta não encontrava nada. Quatro testes da main fixam
     * estes ids exactamente pela mesma razão.
     */
    private function pinBusinessSectorIds(): void
    {
        \App\Models\BusinessSector::query()->delete();

        foreach ([
            1 => ['name' => 'Seguros', 'slug' => 'insurances'],
            2 => ['name' => 'Financiamentos', 'slug' => 'fundings'],
            3 => ['name' => 'Imobiliário', 'slug' => 'real-estate'],
        ] as $id => $row) {
            \App\Models\BusinessSector::create($row + ['id' => $id]);
        }
    }

    private function acceptedOffer(): \App\Models\RealEstateOffer
    {
        $offer = $this->makeRegisteredOffer($this->process);
        $this->accept($offer);

        return $offer->fresh();
    }

    private function accept(\App\Models\RealEstateOffer $offer): void
    {
        $offer->update(['accepted_at' => now(), 'accepted_by' => $this->consultant->id]);
    }

    private function creditPayload(): array
    {
        return $this->payloadFor($this->consultant);
    }

    private function payloadFor(User $user): array
    {
        return $this->actingAs($user)
            ->get(route('real-estate.process.detail', ['id' => $this->process->id]))
            ->viewData('page')['props']['process']['credit'];
    }
}

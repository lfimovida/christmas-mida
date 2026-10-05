<?php

namespace Tests\Feature;

use App\Models\BankSendDraft;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalBankResponse;
use App\Models\ProposalEmailLog;
use App\Models\ProposalStatus;
use App\Models\ScheduledBankSend;
use App\Models\User;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Inertia;
use Tests\TestCase;

/**
 * "A etapa no menu lateral não atualiza sem F5" (LF-1087, anotação #22 do PDF
 * de 19-08-2026).
 *
 * A GC abre um processo em "RGPD enviado" e fica lá dentro. O cliente submete
 * os documentos, a etapa avança sozinha do lado do servidor, e a página aberta
 * não sabe de nada: o cartão da etapa só muda com F5 e o menu lateral só muda
 * saindo do processo.
 *
 * O lado do servidor deste fix são duas coisas, e é isso que estes testes
 * fixam:
 *   • uma assinatura do estado do processo (`stateRevision`), servida com a
 *     página e por um endpoint minúsculo que a página consulta de tempos a
 *     tempos — só quando ela muda é que vale a pena recarregar;
 *   • as props que descrevem onde o processo está (`proposal`, `stages`) têm de
 *     poder ser recarregadas sozinhas, num partial reload do Inertia, já com os
 *     valores novos.
 */
class ProcessDetailLiveSyncTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    protected function setUp(): void
    {
        parent::setUp();

        // O detalhe resolve nomes de papéis enquanto monta o payload.
        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');
    }

    private function makeProcess(string $stage = 'RGPD enviado'): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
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
        ]);

        FundingProposal::create([
            'proposal_id'       => $proposal->id,
            // LF-1142: tipo sem banco exclusivo. O «Crédito Pessoal» passou a ser o
            // produto exclusivo do Novo Banco (App\Support\BankEligibility) e este
            // teste exercita envios/escolhas noutros bancos.
            'financing_type'    => 'Nova Aquisição',
            'requested_capital' => 100000,
        ]);

        return $proposal->fresh();
    }

    /** Props do detalhe, como a página as recebe. */
    private function detailProps(Proposal $proposal): array
    {
        $response = $this->actingAs($this->creditManager)
            ->get("/processos/detalhe/{$proposal->id}");
        $response->assertOk();

        return $response->viewData('page')['props'];
    }

    private function stateRevision(Proposal $proposal): string
    {
        $response = $this->actingAs($this->creditManager)
            ->getJson("/processos/detalhe/{$proposal->id}/estado");
        $response->assertOk();

        return $response->json('revision');
    }

    /**
     * O menu lateral desenha-se a partir de duas props: a etapa do processo e a
     * lista de etapas com contagens. Ambas viajam com a página.
     */
    public function test_detail_ships_the_stage_and_the_side_menu_stage_counts(): void
    {
        $proposal = $this->makeProcess('RGPD enviado');

        $props = $this->detailProps($proposal);

        $this->assertSame('RGPD enviado', $props['proposal']['stage']);

        $counts = collect($props['stages'])->pluck('count', 'label');
        $this->assertSame(1, $counts['RGPD enviado'], 'O processo devia estar contado na sua etapa.');
        $this->assertSame(0, $counts['Documentos em validação']);
    }

    /** A página recebe a assinatura do estado com que foi construída. */
    public function test_detail_ships_a_state_revision_matching_the_watcher_endpoint(): void
    {
        $proposal = $this->makeProcess();

        $props = $this->detailProps($proposal);

        $this->assertNotEmpty($props['stateRevision']);
        $this->assertSame($props['stateRevision'], $this->stateRevision($proposal));
    }

    /** Sem novidade, a assinatura não muda — a página não recarrega à toa. */
    public function test_the_revision_is_stable_while_nothing_changes(): void
    {
        $proposal = $this->makeProcess();

        $this->assertSame($this->stateRevision($proposal), $this->stateRevision($proposal));
    }

    /**
     * O caso da Margarida: o cliente submete os documentos e a etapa avança sem
     * que a sessão aberta tenha feito nada. A assinatura tem de mudar.
     */
    public function test_the_revision_changes_when_the_client_submits_documents(): void
    {
        $proposal = $this->makeProcess('RGPD enviado');
        $before = $this->stateRevision($proposal);

        $document = new Document();
        $document->forceFill([
            'proposal_id'  => $proposal->id,
            'name'         => 'irs.pdf',
            'path'         => 'docs/irs.pdf',
            'submitted_at' => now(),
        ])->save();

        $proposal->stage = 'Documentos em validação';
        $proposal->save();

        $this->assertNotSame($before, $this->stateRevision($proposal));
        $this->assertSame(
            'Documentos em validação',
            $this->actingAs($this->creditManager)
                ->getJson("/processos/detalhe/{$proposal->id}/estado")
                ->json('stage')
        );
        $this->assertNotNull($document->id);
    }

    /**
     * O mesmo mecanismo cobre o cartão "agendado para X às Y" que só se limpava
     * com F5 (anotação #26): um envio agendado que sai muda a assinatura.
     */
    public function test_the_revision_changes_when_a_scheduled_bank_send_goes_out(): void
    {
        $proposal = $this->makeProcess();

        $send = new ScheduledBankSend();
        $send->forceFill([
            'proposal_id'  => $proposal->id,
            'status'       => 'pending',
            'scheduled_at' => now()->addHour(),
            'note'         => 'Lembrete agendado',
            'recipients'   => [['bank_name' => 'CGD', 'email' => 'cgd@teste.pt']],
            'document_ids' => [],
        ])->save();
        $before = $this->stateRevision($proposal);

        $send->forceFill(['status' => 'sent'])->save();
        ProposalEmailLog::create([
            'proposal_id'     => $proposal->id,
            'email_type_key'  => 'documents_sent_to_bank',
            'recipient_name'  => 'CGD',
            'recipient_email' => 'cgd@teste.pt',
            'subject'         => 'Pedido de simulação',
            'sent_at'         => now(),
        ]);

        $this->assertNotSame($before, $this->stateRevision($proposal));
    }

    /**
     * Marcar que um banco respondeu não toca na proposta — é uma linha noutra
     * tabela. Sem estar na conta, a caixa da comunicação com os bancos ficava
     * parada mesmo com a sentinela a funcionar.
     */
    public function test_the_revision_changes_when_a_bank_replies(): void
    {
        $proposal = $this->makeProcess();
        $before = $this->stateRevision($proposal);

        ProposalBankResponse::create([
            'proposal_id'  => $proposal->id,
            'bank_name'    => 'CGD',
            'responded_at' => now(),
        ]);

        $this->assertNotSame($before, $this->stateRevision($proposal));
    }

    /** LF-100372: an email read into the process refreshes an open email card. */
    public function test_the_revision_changes_when_an_email_enters_the_process(): void
    {
        $proposal = $this->makeProcess();
        $before = $this->stateRevision($proposal);

        \App\Models\ProcessEmail::create([
            'proposal_id'     => $proposal->id,
            'user_id'         => 1,
            'direction'       => 'in',
            'message_id_hash' => sha1('live-sync'),
            'subject'         => '[LF-1] FINE',
            'matched_by'      => 'token',
            'sent_at'         => now(),
        ]);

        $this->assertNotSame($before, $this->stateRevision($proposal));
    }

    /** O rascunho de envio aos bancos também viaja nas props sincronizadas. */
    public function test_the_revision_changes_when_the_bank_send_draft_moves(): void
    {
        $proposal = $this->makeProcess();
        $before = $this->stateRevision($proposal);

        $draft = new BankSendDraft();
        $draft->forceFill([
            'proposal_id' => $proposal->id,
            'note'        => 'Rascunho',
        ])->save();

        $this->assertNotSame($before, $this->stateRevision($proposal));
    }

    /**
     * As contagens do menu lateral são transversais: mexem quando QUALQUER
     * processo visível muda de etapa, não só este. Ou a assinatura reage a isso,
     * ou o menu passa a marcar a etapa certa com números errados ao lado.
     */
    public function test_the_revision_changes_when_another_visible_process_moves(): void
    {
        $proposal = $this->makeProcess('RGPD enviado');
        $other = $this->makeProcess('RGPD enviado');
        $before = $this->stateRevision($proposal);

        $other->stage = 'Documentos em validação';
        $other->save();

        $this->assertNotSame(
            $before,
            $this->stateRevision($proposal),
            'Um processo vizinho a mudar de etapa muda as contagens do menu lateral.'
        );
    }

    /**
     * O contrato que o frontend usa: um partial reload traz `proposal`, `stages`
     * e a assinatura já atualizadas, e só essas. É o que faz a etapa mudar no
     * cartão E no menu lateral sem sair do processo.
     */
    public function test_a_partial_reload_refreshes_the_props_that_feed_the_side_menu(): void
    {
        $proposal = $this->makeProcess('RGPD enviado');
        $revisionBefore = $this->detailProps($proposal)['stateRevision'];

        $proposal->stage = 'Documentos em validação';
        $proposal->save();

        $response = $this->actingAs($this->creditManager)
            ->withHeaders([
                'X-Inertia'                   => 'true',
                'X-Inertia-Version'           => Inertia::getVersion(),
                'X-Inertia-Partial-Component' => 'ProcessManagement/Detail',
                'X-Inertia-Partial-Data'      => 'proposal,stages,stateRevision',
            ])
            ->get("/processos/detalhe/{$proposal->id}");

        $response->assertOk();
        $props = $response->json('props');

        $this->assertSame('Documentos em validação', $props['proposal']['stage']);

        $counts = collect($props['stages'])->pluck('count', 'label');
        $this->assertSame(0, $counts['RGPD enviado'], 'A contagem da etapa antiga devia ter descido.');
        $this->assertSame(1, $counts['Documentos em validação']);

        $this->assertNotSame($revisionBefore, $props['stateRevision']);

        // Parcial a sério: o que não foi pedido não vem no fio.
        $this->assertArrayNotHasKey('bankContacts', $props);
        $this->assertArrayNotHasKey('issuers', $props);
    }

    /** A sentinela vê exatamente o que o detalhe deixa ver — nem mais um processo. */
    public function test_the_watcher_endpoint_is_scoped_to_visible_processes(): void
    {
        $proposal = $this->makeProcess();

        $outsider = User::factory()->create();
        $outsider->assignRole('Consultant');

        $this->actingAs($outsider)
            ->getJson("/processos/detalhe/{$proposal->id}/estado")
            ->assertNotFound();
    }

    /**
     * O teste que fecha a classe de bug toda desta costura.
     *
     * `LIVE_SYNC_PROPS` é uma lista de STRINGS no frontend. Um nome mal escrito,
     * ou uma prop que o controller renomeia, não parte nada: o partial reload
     * simplesmente não devolve aquela prop, e a caixa correspondente fica parada
     * no ecrã sem um único erro. Foi assim que o `bankChoice` ficou de fora — a
     * escolha do banco pelo cliente mexia a assinatura, a página recarregava,
     * dava a revisão por vista, e nunca trazia o cartão — e assim que as três
     * props da comunicação com os bancos (#189) quase entraram em falta.
     *
     * Por isso a lista é lida do próprio ficheiro e confrontada com as props que
     * a página serve de verdade. Se alguém acrescentar um nome que não existe, ou
     * mudar o nome de uma prop sincronizada, isto fica vermelho.
     */
    public function test_every_name_in_live_sync_props_is_a_real_detail_prop(): void
    {
        $source = file_get_contents(resource_path('js/Pages/ProcessManagement/Detail.jsx'));
        $this->assertIsString($source);

        preg_match('/const LIVE_SYNC_PROPS = \[(.*?)\];/s', $source, $match);
        $this->assertNotEmpty($match, 'Não encontrei a LIVE_SYNC_PROPS em Detail.jsx.');

        preg_match_all("/'([^']+)'/", $match[1], $names);
        $listed = $names[1];
        $this->assertGreaterThan(20, count($listed), 'A lista parece ter sido lida mal.');

        $props = $this->detailProps($this->makeProcess());

        foreach ($listed as $name) {
            $this->assertArrayHasKey(
                $name,
                $props,
                "LIVE_SYNC_PROPS pede '{$name}', mas o detalhe não serve nenhuma prop com esse nome. "
                . 'Um partial reload nunca a traria e a caixa que a usa ficaria parada.'
            );
        }

        // As quatro que a validação do #193 apanhou em falta, nomeadas para que
        // uma remoção distraída não passe só porque a lista continua grande.
        foreach (['bankChoice', 'banksAutoRemindersEnabled', 'banksFirstSentAt', 'canSendDocumentsToBanks', 'bankContacts'] as $name) {
            $this->assertContains($name, $listed, "'{$name}' tem de continuar sincronizada.");
        }
    }

    /**
     * A escolha do banco pelo cliente é o caso que mais dói: acontece FORA da
     * sessão da GC, e sai de colunas da própria proposta — portanto mexia a
     * assinatura na mesma. Aqui garante-se as duas metades: a assinatura mexe, e
     * um partial reload traz mesmo o cartão atualizado.
     */
    public function test_the_client_bank_choice_moves_the_revision_and_comes_back_on_a_partial_reload(): void
    {
        $proposal = $this->makeProcess('Simulação de Bancos Enviada');
        $revisionBefore = $this->stateRevision($proposal);

        $proposal->selected_bank_name = 'CGD';
        $proposal->bank_selected_at = now();
        $proposal->save();

        $this->assertNotSame($revisionBefore, $this->stateRevision($proposal));

        $response = $this->actingAs($this->creditManager)
            ->withHeaders([
                'X-Inertia'                   => 'true',
                'X-Inertia-Version'           => Inertia::getVersion(),
                'X-Inertia-Partial-Component' => 'ProcessManagement/Detail',
                'X-Inertia-Partial-Data'      => 'bankChoice,stateRevision',
            ])
            ->get("/processos/detalhe/{$proposal->id}");

        $response->assertOk();
        $this->assertSame('CGD', $response->json('props.bankChoice.selected_bank_name'));
    }

    /**
     * Desde o #189 o cadastro dos gestores de banco é PARTILHADO, portanto outra
     * GC a corrigir um contacto em Bancos Mutuantes muda o que se vê neste
     * processo sem lhe tocar. A assinatura tem de reagir a isso.
     */
    public function test_the_revision_changes_when_the_shared_bank_registry_moves(): void
    {
        $proposal = $this->makeProcess('Simulação banco');
        $revisionBefore = $this->stateRevision($proposal);

        \App\Models\BankContact::create([
            'bank_name'    => 'Banco BPI',
            'gestor_nome'  => 'Alguém',
            'email'        => 'bpi@example.test',
        ]);

        $this->assertNotSame(
            $revisionBefore,
            $this->stateRevision($proposal),
            'Uma mexida no cadastro partilhado tem de ser vista pela sentinela.'
        );
    }

    /**
     * LF-100449: o contacto de um banco corrigido NESTE processo noutra sessão
     * (matriz do Mapa) tem de mexer a assinatura e de vir num partial reload na
     * prop `bankContacts` — a que o cartão dos bancos e o modal de envio leem.
     * Se faltar uma das metades, a outra sessão envia para o email antigo e
     * reescreve o override.
     */
    public function test_a_process_bank_contact_edit_moves_the_revision_and_reaches_the_bank_card_on_a_partial_reload(): void
    {
        $proposal = $this->makeProcess('Simulação banco');
        \App\Models\BankContact::updateOrCreate(['bank_name' => 'CGD'], ['email' => 'partilhado@cgd.pt']);
        $revisionBefore = $this->stateRevision($proposal);

        \App\Models\ProposalBankManager::create([
            'proposal_id' => $proposal->id,
            'bank_name'   => 'CGD',
            'email'       => 'corrigido@cgd.pt',
        ]);

        $this->assertNotSame($revisionBefore, $this->stateRevision($proposal));

        $response = $this->actingAs($this->creditManager)
            ->withHeaders([
                'X-Inertia'                   => 'true',
                'X-Inertia-Version'           => Inertia::getVersion(),
                'X-Inertia-Partial-Component' => 'ProcessManagement/Detail',
                'X-Inertia-Partial-Data'      => 'bankContacts,stateRevision',
            ])
            ->get("/processos/detalhe/{$proposal->id}");

        $response->assertOk();
        $cgd = collect($response->json('props.bankContacts'))->firstWhere('bank_name', 'CGD');
        $this->assertSame('corrigido@cgd.pt', $cgd['email']);
    }
}

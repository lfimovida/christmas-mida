<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Models\User;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The documental flow as the L&F redefined it on 19-22/08 (Package B).
 *
 * Four rules are asserted here, each of which had a counter-example in
 * production:
 *
 *  - LF-100081: the docs window is 30 days and ends in an automatic
 *    cancellation, partial submissions included. The old rule let a client who
 *    had sent one file out of twelve sit for 90 days.
 *  - LF-100088: the client re-submitting after a devolution puts the process
 *    back in "Documentos em validação" by itself.
 *  - LF-352: rejecting the documents of ONE holder is enough to return the
 *    documentation and email the client the reasons.
 *  - LF-100077: a two-sided document names the side (frente/verso) in the
 *    reason the client reads.
 */
class DocsFlowPackageBTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    protected function setUp(): void
    {
        parent::setUp();

        // Relógio fixo para a classe inteira (LF-100337): os fixtures contam
        // dias com now()->subDays(), em instantes UTC, e o comando conta-os no
        // calendário de Lisboa. Perto da meia-noite de Lisboa — e no mês a seguir
        // à mudança para a hora de verão — as duas contas podem divergir num
        // dia. Meio-dia de Lisboa fica longe de qualquer fronteira; os testes
        // que exercitam a fronteira fixam o seu próprio instante.
        $this->freezeLisbon('2026-09-24 12:00');

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');
    }

    // ——— Fixtures ———

    private function makeProcess(
        string $stage = 'Documentos requisitados',
        int $day = 0,
        int $holders = 2,
        bool $submitted = false
    ): Proposal {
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
            'business_sector_id'   => 2,
            'proposal_status_id'   => $status->id,
            'creator_id'           => $this->creditManager->id,
            'stage'                => $stage,
            'priority'             => 'media',
            'docs_request_token'   => Str::random(64),
            'docs_request_sent_at' => now()->subDays($day),
            'docs_submitted_at'    => $submitted ? now()->subDays(max(0, $day - 1)) : null,
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        for ($i = 0; $i < $holders; $i++) {
            (new AccountHolder())->forceFill([
                'funding_proposal_id' => $details->id,
                'name'                => $i === 0 ? 'João Silva' : 'Maria Santos',
                'email'               => $i === 0 ? 'joao@teste.pt' : 'maria@teste.pt',
                'phone_number'        => '912345678',
                'first_holder'        => $i === 0,
            ])->save();
        }

        foreach ($details->accountHolders()->get() as $holder) {
            (new ProposalRgpdConsent())->forceFill([
                'proposal_id'  => $proposal->id,
                // Sem o titular, a linha não cobre ninguém: o portão conta
                // titulares, não linhas (LF-100147), e nenhuma via de criação
                // em produção escreve um account_holder_id nulo.
                'account_holder_id' => $holder->id,
                'client_email' => $holder->email,
                'client_name'  => $holder->name,
                'token'        => Str::random(48),
                'sent_at'      => now()->subDays($day + 1),
                'signed_at'    => now()->subDays($day + 1),
            ])->save();
        }

        return $proposal->fresh();
    }

    private function holders(Proposal $proposal)
    {
        $proposal->loadProposalDetails();

        return $proposal->proposalDetails->accountHolders()
            ->orderByDesc('first_holder')->orderBy('id')->get();
    }

    private function requirements()
    {
        return FundingRequiredDocument::where('financing_type', 'Crédito Pessoal')
            ->where('is_required', true)->orderBy('order')->get();
    }

    private function ccRequirement(): FundingRequiredDocument
    {
        return FundingRequiredDocument::forType('Crédito Pessoal')
            ->where('title', 'Cartão de Cidadão')->firstOrFail();
    }

    private function slotUpload(
        Proposal $proposal,
        FundingRequiredDocument $req,
        ?AccountHolder $holder,
        bool $submitted = true,
        ?string $side = null,
        ?int $createdBy = null
    ): Document {
        $doc = new Document();
        $doc->forceFill([
            'proposal_id'                  => $proposal->id,
            'account_holder_id'            => $holder?->id,
            'funding_required_document_id' => $req->id,
            'name'                         => $req->title . '.pdf',
            'path'                         => 'proposals/' . $proposal->id . '/req/' . uniqid() . '.pdf',
            'document_type'                => 'funding_required',
            'document_side'                => $side,
            'is_sensitive'                 => true,
            'encrypted'                    => true,
            'submitted_at'                 => $submitted ? now() : null,
            'created_by'                   => $createdBy,
        ])->save();

        return $doc->fresh();
    }

    /**
     * The Cartão de Cidadão the consultant collects when the process is created.
     * Without it the public page refuses every submission (ccRequirementMet), so
     * any test that drives the client's link needs it on file.
     */
    private function giveCcAtCreation(Proposal $proposal): void
    {
        foreach ($this->holders($proposal) as $holder) {
            foreach (['front', 'back'] as $side) {
                (new Document())->forceFill([
                    'proposal_id'            => $proposal->id,
                    'account_holder_id'      => $holder->id,
                    'name'                   => "cc-{$side}.pdf",
                    'path'                   => 'identity/' . uniqid() . '.pdf',
                    'document_type'          => 'cc',
                    'identity_document_type' => 'cc',
                    'document_side'          => $side,
                    'is_sensitive'           => true,
                    'encrypted'              => true,
                    'review_status'          => 'approved',
                    'reviewed_at'            => now(),
                ])->save();
            }
        }
    }

    /** Fill (and submit) every required slot, so the documentation is complete. */
    private function fillEverySlot(Proposal $proposal, ?int $createdBy = null): void
    {
        $holders = $this->holders($proposal);
        foreach ($this->requirements() as $req) {
            if ($req->title === 'Cartão de Cidadão' || $req->is_per_holder) {
                foreach ($holders as $holder) {
                    if ($req->title === 'Cartão de Cidadão') {
                        $this->slotUpload($proposal, $req, $holder, side: 'front', createdBy: $createdBy);
                        $this->slotUpload($proposal, $req, $holder, side: 'back', createdBy: $createdBy);
                        continue;
                    }
                    $this->slotUpload($proposal, $req, $holder, createdBy: $createdBy);
                }
                continue;
            }
            $this->slotUpload($proposal, $req, null, createdBy: $createdBy);
        }
    }

    private function runExpiry(Proposal $proposal): Proposal
    {
        Artisan::call('docs:check-expired', ['--proposal' => $proposal->id]);

        return $proposal->fresh();
    }

    // ——— LF-100081 · the 30-day window always ends in a cancellation ———

    public function test_a_silent_process_is_cancelled_once_the_window_closes(): void
    {
        $proposal = $this->makeProcess(day: 31);

        $this->assertSame('Cancelado', $this->runExpiry($proposal)->stage);
    }

    public function test_a_partial_submission_is_cancelled_too(): void
    {
        // The L&F overrode the built calendar (PDF #13): 30 days counted from
        // the document request, whatever the client managed to send.
        $proposal = $this->makeProcess(stage: 'Documentos em validação', day: 31, submitted: true);
        $this->slotUpload($proposal, $this->requirements()->first(), $this->holders($proposal)[0]);

        $this->assertSame('Cancelado', $this->runExpiry($proposal)->stage);
    }

    public function test_a_complete_submission_awaiting_validation_is_never_cancelled(): void
    {
        // The ball is on the credit team's side — the deadline is the client's.
        // Day 31 (not some day far past it) so the exemption is what spares the
        // process, and not the command's legacy guard.
        $proposal = $this->makeProcess(stage: 'Documentos em validação', day: 31, submitted: true);
        $this->fillEverySlot($proposal);

        $this->assertSame('Documentos em validação', $this->runExpiry($proposal)->stage);
    }

    public function test_the_window_does_not_close_before_thirty_days_have_passed(): void
    {
        foreach ([28, 29, 30] as $day) {
            $proposal = $this->makeProcess(day: $day);
            $this->assertSame(
                'Documentos requisitados',
                $this->runExpiry($proposal)->stage,
                "Dia {$day} não pode cancelar."
            );
        }
    }

    public function test_documentation_the_gc_completed_herself_stops_the_clock(): void
    {
        // Since the 19/08 decision the GC files what the client emails her. The
        // client's silence on the link must not then cancel a process whose
        // documentation is complete.
        $proposal = $this->makeProcess(day: 31);
        $this->fillEverySlot($proposal, createdBy: $this->creditManager->id);

        $this->assertSame('Documentos requisitados', $this->runExpiry($proposal)->stage);
    }

    public function test_a_returned_process_with_every_slot_full_still_expires(): void
    {
        // A rejected upload is still a file in its slot, so the set reads as
        // complete — but the client owes corrections, and the reminders have
        // spent the last five days telling him the process will be cancelled.
        $proposal = $this->makeProcess(day: 31);
        $this->fillEverySlot($proposal);
        $proposal->forceFill([
            'docs_submitted_at'        => null,
            'docs_last_rejection_at'   => now()->subDays(5),
            'docs_last_rejection_note' => '• João Silva — Recibos de vencimento: ilegível.',
        ])->save();

        $this->assertSame('Cancelado', $this->runExpiry($proposal->fresh())->stage);
    }

    public function test_a_process_past_the_documentation_stages_is_never_cancelled(): void
    {
        foreach (['Documentos Aprovados', 'Simulação banco', 'Escriturado'] as $stage) {
            $proposal = $this->makeProcess(stage: $stage, day: 60, submitted: true);
            $this->assertSame($stage, $this->runExpiry($proposal)->stage, "'{$stage}' não pode ser cancelado.");
        }
    }

    public function test_cancelling_keeps_every_file_and_writes_the_history(): void
    {
        $proposal = $this->makeProcess(stage: 'Documentos em validação', day: 31, submitted: true);
        $doc = $this->slotUpload($proposal, $this->requirements()->first(), $this->holders($proposal)[0]);

        $proposal = $this->runExpiry($proposal);

        $this->assertSame('Cancelado', $proposal->stage);
        $this->assertDatabaseHas('documents', ['id' => $doc->id, 'purged_at' => null]);
        $this->assertNotNull(
            ProposalStatusHistory::where('proposal_id', $proposal->id)
                ->where('description', 'like', '%cancelado automaticamente%')->first(),
            'O cancelamento tem de ficar registado no histórico.'
        );
    }

    // ——— O cancelamento nunca é surpresa: as duas travas de docs:check-expired ———

    public function test_a_process_long_past_its_deadline_is_held_not_cancelled(): void
    {
        // A escada de lembretes vai do dia 5 ao 30. Um processo no dia 47 —
        // legal com a regra antiga dos 90 dias — nunca recebeu aviso nenhum, por
        // isso cancelá-lo seria exatamente a surpresa que o email promete não
        // haver. Fica retido à espera de decisão humana.
        $proposal = $this->makeProcess(day: 47);

        $this->assertSame('Documentos requisitados', $this->runExpiry($proposal)->stage);
    }

    public function test_the_grace_window_still_cancels_after_a_short_cron_outage(): void
    {
        // A trava não pode isentar processos legítimos só porque o cron esteve
        // em baixo uns dias: o dia 30 desses caiu dentro da vigência e o aviso
        // do último dia chegou a sair.
        $proposal = $this->makeProcess(day: 36);

        $this->assertSame('Cancelado', $this->runExpiry($proposal)->stage);
    }

    /**
     * Instantes em que o corte «hoje» é posto à prova. O corte é uma data do
     * calendário de Lisboa (o comando lê-a em Europe/Lisbon). O ambiente de
     * testes corre em UTC (APP_TIMEZONE=UTC no .env, date.timezone=UTC no PHP
     * do host): entre as 00:00 e as 01:00 de Lisboa no horário de verão, a
     * data UTC ainda é a de ontem — e ontem é precisamente o dia 30 deste
     * processo. Foi nessa hora que o teste antigo, com o corte escrito com
     * now() no fuso da app, falhava (LF-100337).
     *
     * Em dev a app corre em Europe/Lisbon (medido a 24/09/2026 no contentor:
     * APP_TIMEZONE=Europe/Lisbon; o Dockerfile fixa date.timezone=Europe/Lisbon),
     * e aí now() já dá a data de Lisboa: este cenário é do ambiente de testes,
     * não de produção. O produto nunca deriva o corte de now() — vem sempre do
     * operador (--not-before ou DOCS_CANCEL_NOT_BEFORE). O teste fica como
     * guarda de que o corte é lido no calendário de Lisboa qualquer que seja o
     * fuso da app.
     */
    public static function cutoffInstants(): array
    {
        return [
            'verão, 00:30 Lisboa (UTC ainda é ontem)' => ['2026-09-24 00:30'],
            'verão, 00:59 Lisboa (último minuto da hora)' => ['2026-09-24 00:59'],
            'verão, 01:07 Lisboa (UTC já é hoje)'      => ['2026-09-24 01:07'],
            'verão, 23:30 Lisboa'                       => ['2026-09-24 23:30'],
            'inverno, 00:30 Lisboa (UTC = Lisboa)'      => ['2026-12-15 00:30'],
        ];
    }

    /**
     * Fixa o relógio num instante de Lisboa, expresso no fuso da app. Tem de ir
     * no fuso da app: com um instante em Europe/Lisbon, o
     * Carbon::createFromFormat dos casts herda esse fuso e as datas lidas da
     * base de dados mudam de dia.
     */
    private function freezeLisbon(string $lisbon): void
    {
        Carbon::setTestNow(
            Carbon::parse($lisbon, Proposal::DOCS_WINDOW_TIMEZONE)->setTimezone(config('app.timezone'))
        );
    }

    #[DataProvider('cutoffInstants')]
    public function test_not_before_holds_a_window_that_closed_before_the_cutoff(string $lisbonNow): void
    {
        $this->freezeLisbon($lisbonNow);
        $todayLisbon = Carbon::now(Proposal::DOCS_WINDOW_TIMEZONE);
        $proposal = $this->makeProcess(day: 31);

        // Âncora: o processo está mesmo no dia 31 e o dia 30 foi ontem, em Lisboa.
        $this->assertSame(31, $proposal->docsWindowDay());
        $this->assertSame(
            $todayLisbon->copy()->subDay()->format('Y-m-d'),
            $proposal->docsWindowDeadline()->format('Y-m-d')
        );

        // O dia 30 deste processo foi ontem; um corte de vigência marcado para
        // hoje (o hoje do cliente, em Lisboa) deixa-o de fora.
        Artisan::call('docs:check-expired', [
            '--proposal'   => $proposal->id,
            '--not-before' => $todayLisbon->format('Y-m-d'),
        ]);
        $this->assertSame('Documentos requisitados', $proposal->fresh()->stage);

        // Com o corte antes do prazo, o mesmo processo é cancelado.
        Artisan::call('docs:check-expired', [
            '--proposal'   => $proposal->id,
            '--not-before' => $todayLisbon->copy()->subDays(10)->format('Y-m-d'),
        ]);
        $this->assertSame('Cancelado', $proposal->fresh()->stage);
    }

    #[DataProvider('cutoffInstants')]
    public function test_a_cutoff_on_the_deadline_day_itself_still_cancels(string $lisbonNow): void
    {
        // «Só cancela janelas cujo dia 30 caia NESSE dia ou depois»: um corte
        // igual ao dia 30 não retém o processo. É a fronteira que o corte
        // escrito em UTC atravessava à meia-noite de Lisboa.
        $this->freezeLisbon($lisbonNow);
        $todayLisbon = Carbon::now(Proposal::DOCS_WINDOW_TIMEZONE);
        $proposal = $this->makeProcess(day: 31);

        // Âncora: dia 31, e o dia 30 (o corte) foi ontem no calendário de
        // Lisboa — calculado aqui à parte, não lido do próprio modelo.
        $cutoff = $todayLisbon->copy()->subDay()->format('Y-m-d');
        $this->assertSame(31, $proposal->docsWindowDay());
        $this->assertSame($cutoff, $proposal->docsWindowDeadline()->format('Y-m-d'));
        $this->assertSame('Documentos requisitados', $proposal->stage);

        Artisan::call('docs:check-expired', [
            '--proposal'   => $proposal->id,
            '--not-before' => $cutoff,
        ]);
        $this->assertSame('Cancelado', $proposal->fresh()->stage);
    }

    public function test_dry_run_changes_nothing_and_sends_nothing(): void
    {
        $proposal = $this->makeProcess(day: 31);
        $emailsBefore = ProposalEmailLog::count();

        Artisan::call('docs:check-expired', ['--proposal' => $proposal->id, '--dry-run' => true]);

        $this->assertStringContainsString('Cancelaria o processo', Artisan::output());
        $this->assertSame('Documentos requisitados', $proposal->fresh()->stage);
        $this->assertSame($emailsBefore, ProposalEmailLog::count(), 'O dry-run não pode enviar email nenhum.');
        $this->assertNull(
            ProposalStatusHistory::where('proposal_id', $proposal->id)
                ->where('description', 'like', '%cancelado automaticamente%')->first(),
            'O dry-run não pode escrever no histórico.'
        );
    }

    public function test_a_non_funding_proposal_is_never_touched(): void
    {
        // Defensivo: documentsSubmissionComplete() devolve false com zero slots,
        // por isso uma linha de outro setor que trouxesse estas colunas leria
        // como "documentação incompleta" e seria cancelada.
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'seguros']);
        $proposal = $this->makeProcess(day: 31);
        $proposal->forceFill(['business_sector_id' => 1])->save();

        $this->assertSame('Documentos requisitados', $this->runExpiry($proposal)->stage);
    }

    public function test_the_reminder_ladder_stops_at_the_thirty_day_window(): void
    {
        // The 90-day / 18-reminder tail for partial submissions is gone with the
        // exemption that justified it.
        foreach ([37, 44, 60, 90] as $day) {
            $proposal = $this->makeProcess(stage: 'Documentos em validação', day: $day, submitted: true);
            $this->slotUpload($proposal, $this->requirements()->first(), $this->holders($proposal)[0]);

            Artisan::call('reminders:credit-process', ['--proposal' => $proposal->id]);

            $this->assertSame(
                0,
                ProposalEmailLog::where('proposal_id', $proposal->id)
                    ->where('email_type_key', 'funding_documents_reminder')->count(),
                "Dia {$day} já não devia ter lembrete."
            );
        }
    }

    public function test_a_partial_submission_is_told_the_real_deadline(): void
    {
        $proposal = $this->makeProcess(stage: 'Documentos em validação', day: 25, submitted: true);
        $this->slotUpload($proposal, $this->requirements()->first(), $this->holders($proposal)[0]);
        $proposal = $proposal->fresh();
        $proposal->loadProposalDetails();

        $payload = \App\Console\Commands\SendCreditProcessReminders::documentsReminderPayload(
            $proposal,
            $this->holders($proposal)[0],
            $proposal->proposalDetails,
            25,
            true,
            $proposal->fundingMissingDocumentSlots(true)
        );

        $this->assertTrue($payload['can_expire'], 'Uma submissão parcial passou a expirar — o email tem de o dizer.');
        $this->assertSame(5, $payload['days_left']);
        $this->assertNotNull($payload['deadline_date']);
    }

    // ——— LF-100088 · re-submission reopens the validation ———

    public function test_resubmitting_after_a_devolution_returns_to_validation(): void
    {
        $proposal = $this->makeProcess(stage: 'Documentos em validação', submitted: true);
        $this->giveCcAtCreation($proposal);
        $holder = $this->holders($proposal)[0];
        $doc = $this->slotUpload($proposal, $this->requirements()->first(), $holder);
        $doc->forceFill(['review_status' => 'rejected', 'review_note' => 'Ilegível'])->save();

        \App\Services\FundingDocumentRequestService::reject($proposal, $this->creditManager, 'Ilegível');
        $this->assertSame('Documentos requisitados', $proposal->fresh()->stage);

        // The client replaces the file and submits again on the public link.
        $this->slotUpload($proposal->fresh(), $this->requirements()->first(), $holder, submitted: false);
        $this->post('/publico/docs/' . $proposal->docs_request_token . '/submit');

        $this->assertSame('Documentos em validação', $proposal->fresh()->stage);
    }

    public function test_resubmitting_the_same_files_after_a_devolution_returns_to_validation(): void
    {
        // A devolution the client answers by re-submitting what was already on
        // the link, without adding anything: the stage still has to follow, or
        // the process sits in "Documentos requisitados" forever.
        //
        // Nothing special carries this case. reject() nulls docs_submitted_at,
        // so the re-submission is not seen as one — it takes the ordinary first
        // submission path, which is exactly what has to keep being true, and is
        // why the history assertion belongs here and not only in the test below.
        $proposal = $this->makeProcess(stage: 'Documentos em validação', submitted: true);
        $this->giveCcAtCreation($proposal);
        $holder = $this->holders($proposal)[0];
        $doc = $this->slotUpload($proposal, $this->requirements()->first(), $holder);
        $doc->forceFill(['review_status' => 'rejected', 'review_note' => 'Ilegível'])->save();

        \App\Services\FundingDocumentRequestService::reject($proposal, $this->creditManager, 'Ilegível');
        $this->assertSame('Documentos requisitados', $proposal->fresh()->stage);

        $this->post('/publico/docs/' . $proposal->docs_request_token . '/submit')
            ->assertSessionHasNoErrors();

        $this->assertSame('Documentos em validação', $proposal->fresh()->stage);
        $this->assertNotNull(
            ProposalStatusHistory::where('proposal_id', $proposal->id)
                ->where('description', 'like', '%aguarda validação%')->first(),
            'A transição de volta a validação tem de ficar registada no histórico.'
        );
    }

    /**
     * The counterpart: a re-submission that really has nothing to publish — the
     * documentation is still on file with the team (docs_submitted_at set) and
     * no upload was added since. The controller refuses it before the service
     * is reached, so the stage stays where it is and nothing is emailed.
     */
    public function test_resubmitting_with_a_submission_already_on_file_is_refused(): void
    {
        $proposal = $this->makeProcess(stage: 'Documentos em validação', submitted: true);
        $this->giveCcAtCreation($proposal);
        $holder = $this->holders($proposal)[0];
        $this->slotUpload($proposal, $this->requirements()->first(), $holder);

        $this->post('/publico/docs/' . $proposal->docs_request_token . '/submit')
            ->assertSessionHasErrors('submit');

        $this->assertSame('Documentos em validação', $proposal->fresh()->stage);
    }

    public function test_the_return_to_validation_is_recorded_in_the_history(): void
    {
        $proposal = $this->makeProcess(stage: 'Documentos em validação', submitted: true);
        $this->giveCcAtCreation($proposal);
        $holder = $this->holders($proposal)[0];
        $doc = $this->slotUpload($proposal, $this->requirements()->first(), $holder);
        $doc->forceFill(['review_status' => 'rejected', 'review_note' => 'Ilegível'])->save();
        \App\Services\FundingDocumentRequestService::reject($proposal, $this->creditManager, 'Ilegível');

        $this->slotUpload($proposal->fresh(), $this->requirements()->first(), $holder, submitted: false);
        $this->post('/publico/docs/' . $proposal->docs_request_token . '/submit');

        $this->assertNotNull(
            ProposalStatusHistory::where('proposal_id', $proposal->id)
                ->where('description', 'like', '%aguarda validação%')->first()
        );
    }

    // ——— LF-352 · one holder's rejection returns the documentation ———

    private function seedTwoHolderSubmission(Proposal $proposal): array
    {
        [$first, $second] = $this->holders($proposal)->all();
        $req = $this->requirements()->firstWhere('is_per_holder', true)
            ?? $this->requirements()->first();

        return [
            $this->slotUpload($proposal, $req, $first),
            $this->slotUpload($proposal, $req, $second),
        ];
    }

    /** LF-100476: «Finalizar» que devolve o processo pára o envio agendado aos bancos; marcar rejeitado sozinho não devolve. */
    public function test_finalizing_a_return_cancels_the_pending_bank_send(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $proposal = $this->makeProcess(stage: 'Documentos em validação', submitted: true);
        [$firstDoc] = $this->seedTwoHolderSubmission($proposal);
        $send = \App\Models\ScheduledBankSend::create([
            'proposal_id' => $proposal->id, 'note' => 'Agendado', 'scheduled_at' => now()->subMinute(),
            'recipients' => [['bank_name' => 'BPI', 'email' => 'gestor@bpi-teste.pt']],
            'document_ids' => [], 'status' => 'pending', 'created_by' => $this->creditManager->id,
        ]);

        $this->actingAs($this->creditManager)
            ->post("/processos/{$proposal->id}/docs/reject-selected", [
                'document_ids' => [$firstDoc->id],
                'notes'        => [$firstDoc->id => 'O documento está ilegível.'],
            ])->assertRedirect();
        $this->assertSame('pending', $send->fresh()->status, 'marcar rejeitado não devolve o processo');

        $this->actingAs($this->creditManager)->post("/processos/{$proposal->id}/docs/finalizar")->assertSessionHasNoErrors();

        $this->assertSame('failed', $send->fresh()->status);
        $this->assertTrue(ProposalStatusHistory::where('proposal_id', $proposal->id)
            ->where('description', 'like', '%Envio agendado cancelado por devolução%')->exists());
        $this->artisan('banks:send-scheduled')->assertSuccessful();
        \Illuminate\Support\Facades\Mail::assertNothingSent();
    }

    public function test_rejecting_only_one_holder_returns_the_documentation(): void
    {
        $proposal = $this->makeProcess(stage: 'Documentos em validação', submitted: true);
        [$firstDoc] = $this->seedTwoHolderSubmission($proposal);

        // Only the 1st holder's document is judged; the 2nd holder's is still
        // waiting for a verdict — exactly the case that swallowed the email.
        $this->actingAs($this->creditManager)
            ->post("/processos/{$proposal->id}/docs/reject-selected", [
                'document_ids' => [$firstDoc->id],
                'notes'        => [$firstDoc->id => 'O documento está ilegível.'],
            ])->assertRedirect();

        $this->actingAs($this->creditManager)
            ->post("/processos/{$proposal->id}/docs/finalizar")
            ->assertSessionHasNoErrors();

        $proposal = $proposal->fresh();
        $this->assertSame('Documentos requisitados', $proposal->stage);
        $this->assertNotNull($proposal->docs_last_rejection_at);
        $this->assertStringContainsString('ilegível', (string) $proposal->docs_last_rejection_note);

        $this->assertSame(
            1,
            ProposalEmailLog::where('proposal_id', $proposal->id)
                ->where('email_type_key', 'funding_documents_rejected')->count(),
            'O cliente tem de receber o email de devolução com os motivos.'
        );
    }

    public function test_the_returned_note_names_the_holder_of_each_document(): void
    {
        $proposal = $this->makeProcess(stage: 'Documentos em validação', submitted: true);
        [$firstDoc] = $this->seedTwoHolderSubmission($proposal);

        $this->actingAs($this->creditManager)
            ->post("/processos/{$proposal->id}/docs/reject-selected", [
                'document_ids' => [$firstDoc->id],
                'notes'        => [$firstDoc->id => 'Falta a última página.'],
            ]);
        $this->actingAs($this->creditManager)->post("/processos/{$proposal->id}/docs/finalizar");

        $this->assertStringContainsString('João Silva', (string) $proposal->fresh()->docs_last_rejection_note);
    }

    public function test_rejecting_both_holders_still_works(): void
    {
        $proposal = $this->makeProcess(stage: 'Documentos em validação', submitted: true);
        [$firstDoc, $secondDoc] = $this->seedTwoHolderSubmission($proposal);

        $this->actingAs($this->creditManager)
            ->post("/processos/{$proposal->id}/docs/reject-selected", [
                'document_ids' => [$firstDoc->id, $secondDoc->id],
                'notes'        => [
                    $firstDoc->id  => 'O documento está ilegível.',
                    $secondDoc->id => 'O documento está fora de prazo.',
                ],
            ]);

        $this->actingAs($this->creditManager)
            ->post("/processos/{$proposal->id}/docs/finalizar")
            ->assertSessionHasNoErrors();

        $this->assertSame('Documentos requisitados', $proposal->fresh()->stage);
    }

    public function test_approval_still_needs_every_document_judged(): void
    {
        // The relaxation is for rejections only: approving with a document still
        // unjudged would close the cycle on documentation nobody looked at.
        $proposal = $this->makeProcess(stage: 'Documentos em validação', submitted: true);
        $this->fillEverySlot($proposal);
        $doc = Document::where('proposal_id', $proposal->id)->first();
        $doc->forceFill(['review_status' => 'approved', 'reviewed_at' => now()])->save();

        $this->actingAs($this->creditManager)
            ->post("/processos/{$proposal->id}/docs/finalizar")
            ->assertSessionHasErrors('docs_validate');

        $this->assertSame('Documentos em validação', $proposal->fresh()->stage);
    }

    // ——— LF-100077 · frente / verso in the reason ———

    public function test_a_rejected_side_is_named_in_the_note(): void
    {
        $proposal = $this->makeProcess(stage: 'Documentos em validação', submitted: true);
        $holder = $this->holders($proposal)[0];
        $cc = $this->ccRequirement();
        $front = $this->slotUpload($proposal, $cc, $holder, side: 'front');
        $this->slotUpload($proposal, $cc, $holder, side: 'back');

        $this->actingAs($this->creditManager)
            ->post("/processos/{$proposal->id}/docs/reject-selected", [
                'document_ids' => [$front->id],
                'notes'        => [$front->id => 'A imagem está desfocada.'],
            ]);
        $this->actingAs($this->creditManager)->post("/processos/{$proposal->id}/docs/finalizar");

        $note = (string) $proposal->fresh()->docs_last_rejection_note;
        $this->assertStringContainsString('frente', $note, 'O motivo tem de dizer qual a face rejeitada.');
        $this->assertStringNotContainsString('verso', $note, 'O verso não foi rejeitado.');
    }

    public function test_the_panel_labels_each_side_of_a_two_sided_document(): void
    {
        $proposal = $this->makeProcess(stage: 'Documentos em validação', submitted: true);
        $holder = $this->holders($proposal)[0];
        $cc = $this->ccRequirement();
        $front = $this->slotUpload($proposal, $cc, $holder, side: 'front');
        $back = $this->slotUpload($proposal, $cc, $holder, side: 'back');

        $response = $this->actingAs($this->creditManager)->get("/processos/detalhe/{$proposal->id}");
        $response->assertOk();
        $props = $response->viewData('page')['props'];

        $row = collect($props['proposal']['fundingProposal']['accountHolders'])
            ->firstWhere('id', $holder->id)['required_documents'];
        $files = collect($row)->firstWhere('required_document_id', $cc->id)['files'];

        $this->assertSame('Cartão de Cidadão (frente)', collect($files)->firstWhere('id', $front->id)['label']);
        $this->assertSame('Cartão de Cidadão (verso)', collect($files)->firstWhere('id', $back->id)['label']);
    }

    // ——— Row 349 (LF-100086) gap-check ———

    /**
     * PDF #4: "a GC deve poder sempre submeter documentos dentro ou fora das
     * categorias". The category path is covered by OtherDocumentsAvailabilityTest;
     * this is the "fora das categorias" half, which had no test.
     */
    public function test_the_gc_can_file_a_document_with_no_category(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $proposal = $this->makeProcess();
        $holder = $this->holders($proposal)[0];

        $this->actingAs($this->creditManager)
            ->post("/processos/{$proposal->id}/documents", [
                'file'      => \Illuminate\Http\UploadedFile::fake()->create('extrato.pdf', 100, 'application/pdf'),
                'holder_id' => $holder->id,
            ])->assertOk();

        $doc = Document::where('proposal_id', $proposal->id)
            ->whereNull('funding_required_document_id')->first();
        $this->assertNotNull($doc, 'O upload sem categoria devia ter sido aceite.');
        $this->assertSame($this->creditManager->id, $doc->created_by);
    }

    /** PDF #4/#6: a file without a category never reaches the validation cycle. */
    public function test_a_category_less_gc_file_stays_out_of_the_validation_cycle(): void
    {
        $proposal = $this->makeProcess(stage: 'Documentos em validação', submitted: true);
        $holder = $this->holders($proposal)[0];
        (new Document())->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'name'              => 'extrato.pdf',
            'path'              => 'documents/' . uniqid() . '.pdf',
            'created_by'        => $this->creditManager->id,
            'document_type'     => 'other',
        ])->save();

        $proposal = $proposal->fresh();
        $proposal->loadProposalDetails();

        $this->assertSame(0, $proposal->fundingValidationSummary()['total']);
        $this->assertFalse(
            $this->get('/publico/docs/' . $proposal->docs_request_token)
                ->viewData('page')['props']['canSubmit'],
            'Um ficheiro da equipa não pode ativar o botão Submeter do cliente.'
        );
    }

    public function test_a_single_sided_document_keeps_its_plain_label(): void
    {
        $proposal = $this->makeProcess(stage: 'Documentos em validação', submitted: true);
        $holder = $this->holders($proposal)[0];
        $req = $this->requirements()->firstWhere('title', '!=', 'Cartão de Cidadão');
        $doc = $this->slotUpload($proposal, $req, $holder);

        $this->assertSame($req->title, $doc->fresh()->fieldLabel());
    }
}

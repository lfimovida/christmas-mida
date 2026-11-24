<?php

namespace Tests\Feature;

use App\Mail\ProcessDocumentsToBanksMail;
use App\Models\AccountHolder;
use App\Models\BankContact;
use App\Models\BankSendDraft;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\ScheduledBankSend;
use App\Models\User;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The "Comunicação com os Bancos" flow: sending the process documents (or a
 * reminder) to the banks, scheduling a send for later, the command that fires
 * due schedules, the per-process draft, and closing/reopening the channel with
 * "Todos os bancos responderam". None of this had automated coverage before.
 */
class BankCommunicationTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    protected function setUp(): void
    {
        parent::setUp();

        // The whole role list, not just the three this file acts as: rendering
        // the process detail page asks Spatie about roles it never assigns
        // (TeamDirector among them), and an unknown role name throws.
        $this->seed(\Database\Seeders\RolesSeeder::class);
        foreach (['CEO', 'CreditManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');
    }

    /** A single-holder funding process in "Documentos Aprovados". */
    private function makeProcess(): Proposal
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
            'stage'              => 'Documentos Aprovados',
            // Fixture anterior ao fluxo de consentimento: o que se testa aqui não é o RGPD
            // (esse portão tem o seu teste: OutgoingSendGuardsTest).
            'rgpd_consent_flow_exempt' => true,
            'priority'           => 'media',
            'number'             => 'TST-' . uniqid(),
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            // LF-1142: tipo sem banco exclusivo. O «Crédito Pessoal» passou a ser o
            // produto exclusivo do Novo Banco (App\Support\BankEligibility) e este
            // teste exercita envios/escolhas noutros bancos.
            'financing_type'    => 'Nova Aquisição',
            'requested_capital' => 100000,
        ]);

        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'João Silva',
            'email'               => 'joao@teste.pt',
            'phone_number'        => '912345678',
            'first_holder'        => true,
        ])->save();

        return $proposal->fresh();
    }

    /** A submitted slot document with a real file behind it. */
    private function makeDocument(Proposal $proposal): Document
    {
        $req = FundingRequiredDocument::where('financing_type', 'Nova Aquisição')
            ->where('title', 'Recibos de vencimento')->firstOrFail();

        $proposal->loadProposalDetails();
        $holder = $proposal->proposalDetails->accountHolders()->first();

        $path = 'proposals/' . $proposal->id . '/' . uniqid() . '.pdf';

        $document = Document::create([
            'proposal_id'                  => $proposal->id,
            'account_holder_id'            => $holder->id,
            'funding_required_document_id' => $req->id,
            'name'                         => 'ficheiro.pdf',
            'path'                         => $path,
            'submitted_at'                 => now(),
        ]);

        Storage::disk('private')->put($path, '%PDF-1.4 ' . $document->id);

        return $document->fresh();
    }

    private function recipients(): array
    {
        return [[
            'bank_name'       => 'BPI',
            'email'           => 'gestor@bpi-teste.pt',
            'gestor_nome'     => 'Gestor BPI',
            'gestor_contacto' => '210000000',
        ]];
    }

    // -- Sending now -------------------------------------------------------

    public function test_a_consultant_cannot_send_documents_to_banks(): void
    {
        $proposal = $this->makeProcess();
        $this->makeDocument($proposal);
        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');

        Mail::fake();

        $this->actingAs($consultant)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'       => 'Nota de teste',
                'recipients' => $this->recipients(),
            ])
            ->assertForbidden();

        Mail::assertNothingSent();
    }

    public function test_sending_emails_each_bank_and_logs_the_send(): void
    {
        $proposal = $this->makeProcess();
        $document = $this->makeDocument($proposal);

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Segue a documentação do processo.',
                'recipients'   => $this->recipients(),
                'document_ids' => [$document->id],
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        Mail::assertSent(ProcessDocumentsToBanksMail::class, function ($mail) {
            return $mail->hasTo('gestor@bpi-teste.pt');
        });

        $this->assertDatabaseHas('proposal_email_logs', [
            'proposal_id'     => $proposal->id,
            'email_type_key'  => 'documents_sent_to_bank',
            'recipient_email' => 'gestor@bpi-teste.pt',
        ]);
    }

    /**
     * LF-100449: o envio já não escreve no cadastro partilhado do banco (uma
     * correção numa gestora mudava o contacto de todas); guarda a diferença na
     * camada do processo. A cobertura completa está em BankContactsProcessScopeTest.
     */
    public function test_sending_keeps_the_contact_in_the_process_and_not_in_the_shared_bank_record(): void
    {
        $proposal = $this->makeProcess();
        $this->makeDocument($proposal);
        BankContact::updateOrCreate(['bank_name' => 'BPI'], ['email' => 'partilhado@bpi.pt']);

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'       => 'Nota',
                'recipients' => $this->recipients(),
            ]);

        $this->assertDatabaseHas('proposal_bank_managers', [
            'proposal_id' => $proposal->id,
            'bank_name'   => 'BPI',
            'email'       => 'gestor@bpi-teste.pt',
            'gestor_nome' => 'Gestor BPI',
        ]);
        $this->assertSame('partilhado@bpi.pt', BankContact::where('bank_name', 'BPI')->value('email'));
    }

    public function test_sending_with_no_retrievable_documents_fails_cleanly(): void
    {
        $proposal = $this->makeProcess(); // no documents at all

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Nota',
                'recipients'   => $this->recipients(),
                'document_ids' => [999999], // asked for a document that is not there
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('recipients');

        Mail::assertNothingSent();
    }

    /**
     * LF-356/LF-357: writing to a bank must never depend on having documents to
     * attach — that is the whole point of the custom email staying available at
     * any moment.
     */
    public function test_a_message_with_no_documents_is_a_valid_send(): void
    {
        $proposal = $this->makeProcess();

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Bom dia, alguma novidade sobre a simulação?',
                'recipients'   => $this->recipients(),
                'document_ids' => [],
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($mail) => $mail->zipPath === null);
    }

    // -- Scheduling --------------------------------------------------------

    public function test_scheduling_creates_a_pending_send_and_clears_the_draft(): void
    {
        $proposal = $this->makeProcess();

        BankSendDraft::create([
            'proposal_id' => $proposal->id,
            'note'        => 'rascunho',
            'recipients'  => $this->recipients(),
        ]);

        $this->actingAs($this->creditManager)
            ->post(route('process.schedule-bank-send', ['id' => $proposal->id]), [
                'note'         => 'Lembrete agendado',
                'recipients'   => $this->recipients(),
                'scheduled_at' => now()->addDay()->format('Y-m-d H:i:s'),
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseHas('scheduled_bank_sends', [
            'proposal_id' => $proposal->id,
            'status'      => 'pending',
        ]);
        $this->assertDatabaseMissing('bank_send_drafts', ['proposal_id' => $proposal->id]);
    }

    public function test_scheduling_in_the_past_is_refused(): void
    {
        $proposal = $this->makeProcess();

        $this->actingAs($this->creditManager)
            ->post(route('process.schedule-bank-send', ['id' => $proposal->id]), [
                'note'         => 'Lembrete',
                'recipients'   => $this->recipients(),
                'scheduled_at' => now()->subHour()->format('Y-m-d H:i:s'),
            ])
            ->assertSessionHasErrors('scheduled_at');

        $this->assertDatabaseCount('scheduled_bank_sends', 0);
    }

    public function test_the_command_fires_due_sends_and_leaves_future_ones_pending(): void
    {
        $proposal = $this->makeProcess();
        $this->makeDocument($proposal);

        $due = ScheduledBankSend::create([
            'proposal_id'  => $proposal->id,
            'note'         => 'Lembrete vencido',
            'recipients'   => $this->recipients(),
            'document_ids' => [],
            'scheduled_at' => now()->subMinute(),
            'status'       => 'pending',
            'created_by'   => $this->creditManager->id,
        ]);
        $future = ScheduledBankSend::create([
            'proposal_id'  => $proposal->id,
            'note'         => 'Ainda não',
            'recipients'   => $this->recipients(),
            'document_ids' => [],
            'scheduled_at' => now()->addDay(),
            'status'       => 'pending',
            'created_by'   => $this->creditManager->id,
        ]);

        Mail::fake();

        $this->artisan('banks:send-scheduled')->assertSuccessful();

        Mail::assertSent(ProcessDocumentsToBanksMail::class, 1);
        $this->assertSame('sent', $due->fresh()->status);
        $this->assertNotNull($due->fresh()->sent_at);
        $this->assertSame('pending', $future->fresh()->status);
    }

    public function test_the_command_marks_a_send_with_no_documents_as_failed(): void
    {
        $proposal = $this->makeProcess(); // nothing to zip

        $send = ScheduledBankSend::create([
            'proposal_id'  => $proposal->id,
            'note'         => 'Sem documentos',
            'recipients'   => $this->recipients(),
            'document_ids' => [999999],
            'scheduled_at' => now()->subMinute(),
            'status'       => 'pending',
            'created_by'   => $this->creditManager->id,
        ]);

        Mail::fake();

        $this->artisan('banks:send-scheduled')->assertSuccessful();

        Mail::assertNothingSent();
        $this->assertSame('failed', $send->fresh()->status);
    }

    // -- Draft -------------------------------------------------------------

    public function test_the_draft_is_one_per_process_and_overwritten(): void
    {
        $proposal = $this->makeProcess();

        foreach (['primeira nota', 'segunda nota'] as $note) {
            $this->actingAs($this->creditManager)
                ->post(route('process.bank-send-draft', ['id' => $proposal->id]), [
                    'note'       => $note,
                    'recipients' => $this->recipients(),
                ])
                ->assertRedirect();
        }

        $this->assertSame(1, BankSendDraft::where('proposal_id', $proposal->id)->count());
        $this->assertSame('segunda nota', BankSendDraft::where('proposal_id', $proposal->id)->value('note'));
    }

    // -- Closing / reopening the channel ------------------------------------

    public function test_marking_banks_responded_closes_the_channel_and_cancels_pending_sends(): void
    {
        $proposal = $this->makeProcess();

        $pending = ScheduledBankSend::create([
            'proposal_id'  => $proposal->id,
            'note'         => 'Lembrete',
            'recipients'   => $this->recipients(),
            'document_ids' => [],
            'scheduled_at' => now()->addDay(),
            'status'       => 'pending',
            'created_by'   => $this->creditManager->id,
        ]);

        $this->actingAs($this->creditManager)
            ->post(route('process.mark-banks-responded', ['id' => $proposal->id]), ['responded' => true])
            ->assertRedirect()
            ->assertSessionHas('success');

        $fresh = $proposal->fresh();
        $this->assertNotNull($fresh->banks_responded_at);
        $this->assertSame($this->creditManager->id, (int) $fresh->banks_responded_by);
        $this->assertSame('cancelled', $pending->fresh()->status);
    }

    public function test_reopening_the_channel_clears_the_responded_state(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill([
            'banks_responded_at' => now(),
            'banks_responded_by' => $this->creditManager->id,
        ])->save();

        $this->actingAs($this->creditManager)
            ->post(route('process.mark-banks-responded', ['id' => $proposal->id]), ['responded' => false])
            ->assertRedirect();

        $fresh = $proposal->fresh();
        $this->assertNull($fresh->banks_responded_at);
        $this->assertNull($fresh->banks_responded_by);
    }

    // -- Automatic stage advance --------------------------------------------

    public function test_sending_to_the_banks_moves_the_stage_to_simulacao_banco(): void
    {
        $proposal = $this->makeProcess();
        $this->makeDocument($proposal);

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'       => 'Documentação segue em anexo.',
                'recipients' => $this->recipients(),
            ]);

        $fresh = $proposal->fresh();
        $this->assertSame('Simulação banco', $fresh->stage);
        $this->assertSame('Banco', $fresh->pending_side);
        $this->assertDatabaseHas('proposal_status_histories', [
            'proposal_id' => $proposal->id,
            'description' => 'Documentos enviados aos bancos (1) — processo avançou para Simulação banco.',
        ]);
    }

    public function test_a_later_send_does_not_touch_a_stage_already_past(): void
    {
        $proposal = $this->makeProcess();
        $this->makeDocument($proposal);
        $proposal->forceFill(['stage' => 'Simulação de Bancos Enviada'])->save();

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'       => 'Reforço do pedido.',
                'recipients' => $this->recipients(),
            ]);

        $this->assertSame('Simulação de Bancos Enviada', $proposal->fresh()->stage);
    }

    public function test_a_draft_or_a_pending_schedule_do_not_move_the_stage(): void
    {
        $proposal = $this->makeProcess();

        $this->actingAs($this->creditManager)
            ->post(route('process.bank-send-draft', ['id' => $proposal->id]), [
                'note' => 'rascunho',
            ]);
        $this->actingAs($this->creditManager)
            ->post(route('process.schedule-bank-send', ['id' => $proposal->id]), [
                'note'         => 'Agendado',
                'recipients'   => $this->recipients(),
                'scheduled_at' => now()->addDay()->format('Y-m-d H:i:s'),
            ]);

        $this->assertSame('Documentos Aprovados', $proposal->fresh()->stage);
    }

    public function test_the_scheduled_command_moves_the_stage_when_it_fires(): void
    {
        $proposal = $this->makeProcess();
        $this->makeDocument($proposal);

        ScheduledBankSend::create([
            'proposal_id'  => $proposal->id,
            'note'         => 'Envio agendado',
            'recipients'   => $this->recipients(),
            'document_ids' => [],
            'scheduled_at' => now()->subMinute(),
            'status'       => 'pending',
            'created_by'   => $this->creditManager->id,
        ]);

        Mail::fake();

        $this->artisan('banks:send-scheduled')->assertSuccessful();

        $this->assertSame('Simulação banco', $proposal->fresh()->stage);
    }

    public function test_credito_aprovado_pending_side_is_the_gc(): void
    {
        $this->assertSame('GC', Proposal::pendingSideForStage('Crédito Aprovado'));
    }

    // -- Daily reminder + per-bank replies (LF-118) --------------------------

    /**
     * A process with the reminder cadence armed and the first send already a
     * few days old — the state every daily-reminder test needs before it can
     * expect a single email out of the command.
     */
    private function armedReminders(string $stage = 'Simulação banco'): array
    {
        return [
            'stage'                        => $stage,
            'banks_daily_reminder_time'    => '09:00',
            'banks_auto_reminders_enabled' => true,
            'banks_first_sent_at'          => \Illuminate\Support\Carbon::parse('next monday')->subDays(3),
        ];
    }

    /** Insert a documents_sent_to_bank log row — "this bank was contacted". */
    /**
     * `$sentAt` is not decoration: since the day-after rule became per-bank
     * (LF-1084), the cadence reads this column to know when THIS bank was first
     * contacted. A fixture that stamps the row with the real wall clock while
     * the scenario's clock sits months earlier describes a send that has not
     * happened yet, and the bank is — correctly — held back.
     */
    /**
     * M2 — a partial failure is not a total failure.
     *
     * When some banks get the email and one does not, the response used to say
     * only "falha no envio", so the GC pressed Enviar again and everyone who had
     * already received it got it twice. The response now names both halves and
     * flashes the list that succeeded, so the box can untick exactly those.
     */
    public function test_a_partial_send_names_who_got_it_and_who_did_not(): void
    {
        $proposal = $this->makeProcess();
        $document = $this->makeDocument($proposal);

        // One bank's transport refuses; the other goes through.
        \Illuminate\Support\Facades\Mail::shouldReceive('to')
            ->andReturnUsing(function ($email) {
                $pending = \Mockery::mock();
                if ($email === 'gestor@cgd-teste.pt') {
                    $pending->shouldReceive('send')->andThrow(new \RuntimeException('smtp recusou'));
                } else {
                    $pending->shouldReceive('send')->andReturnNull();
                }

                return $pending;
            });

        $response = $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Documentação em anexo.',
                'document_ids' => [$document->id],
                'recipients'   => [
                    ['bank_name' => 'BPI', 'email' => 'gestor@bpi-teste.pt', 'gestor_nome' => 'G', 'gestor_contacto' => '210000000'],
                    ['bank_name' => 'CGD', 'email' => 'gestor@cgd-teste.pt', 'gestor_nome' => 'G', 'gestor_contacto' => '210000001'],
                ],
            ]);

        $response->assertSessionHas('bankSendPartial', function ($partial) {
            return $partial['sent'] === ['BPI'] && $partial['failed'] === ['CGD'];
        });

        $errors = session('errors')->get('recipients');
        $this->assertStringContainsString('Enviado a BPI', $errors[0]);
        $this->assertStringContainsString('Falhou para: CGD', $errors[0]);

        // The bank that really received it is on the record, so the cadence and
        // the "already contacted" logic do not treat it as a first contact later.
        $this->assertSame(1, DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)
            ->where('recipient_name', 'BPI')
            ->count());
    }

    /**
     * M4 — the UNIQUE index turned a silent duplicate into a 500 on creation.
     *
     * generateNumber() reads the current maximum and the insert happens after,
     * so two processes created in the same instant can compute the same number.
     * The collision must cost a retry, not the process.
     */
    public function test_a_colliding_process_number_is_regenerated_instead_of_500(): void
    {
        $first = $this->makeProcess();
        $first->forceFill(['number' => '5001'])->save();

        // Force the next generated number to collide by pointing the sequence at
        // a number that already exists.
        $second = new Proposal();
        $second->forceFill([
            'business_sector_id' => 2,
            'proposal_status_id' => $first->proposal_status_id,
            'creator_id'         => $this->creditManager->id,
            'stage'              => 'Novo',
            'priority'           => 'media',
            'number'             => '5001',
        ]);

        $second->save();

        $this->assertNotSame('5001', $second->number, 'the collision must have been regenerated');
        $this->assertSame(
            1,
            Proposal::where('number', '5001')->count(),
            'only the original may keep the number'
        );
        $this->assertTrue($second->exists);
    }

    /**
     * M5 — a scheduled send that dies must take its parked files with it.
     *
     * The files live on the private disk for the lifetime of the send they
     * belong to. `dispatchBankDocuments` releases them on each of its own exits,
     * but a throw can land before any of them, and the generic catch marked the
     * row `failed` without releasing anything. Nothing points at the bytes
     * afterwards — not even the RGPD purge, which walks by proposal and would
     * only reach them if that client ever withdrew consent — so they were
     * unreachable client paperwork, kept indefinitely.
     *
     * (The sibling "processo não encontrado" branch is defensive only:
     * `scheduled_bank_sends.proposal_id` is ON DELETE CASCADE, so a deleted
     * process takes its schedules with it. It was given the same cleanup for
     * consistency, but it cannot be reached from a deleted proposal.)
     */
    public function test_a_scheduled_send_that_throws_releases_its_parked_files(): void
    {
        $proposal = $this->makeProcess();

        $path = 'bank-attachments/' . $proposal->id . '/orfao.pdf';
        Storage::disk('private')->put($path, '%PDF-1.4 orfao');

        $send = ScheduledBankSend::create([
            'proposal_id'  => $proposal->id,
            'note'         => 'Com anexo',
            'recipients'   => $this->recipients(),
            'document_ids' => [],
            'attachments'  => [['path' => $path, 'name' => 'orfao.pdf', 'mime' => 'application/pdf']],
            'scheduled_at' => now()->subMinute(),
            'status'       => 'pending',
            'created_by'   => $this->creditManager->id,
        ]);

        $controller = \Mockery::mock(\App\Http\Controllers\ProcessManagementController::class)->makePartial();
        $controller->shouldReceive('dispatchBankDocuments')
            ->andThrow(new \RuntimeException('falha a meio do envio'));
        $this->app->instance(\App\Http\Controllers\ProcessManagementController::class, $controller);

        Mail::fake();
        $this->artisan('banks:send-scheduled')->assertSuccessful();

        $send->refresh();
        $this->assertSame('failed', $send->status);
        $this->assertSame('falha a meio do envio', $send->error);
        $this->assertNull($send->attachments, 'the row must stop pointing at files it no longer owns');
        $this->assertFalse(
            Storage::disk('private')->exists($path),
            'the parked file must not outlive the send it belonged to'
        );
    }

    /**
     * The box announces a scheduled send, and it has to say which KIND.
     *
     * Two places schedule: the "Personalizar Email" tab (a free-text email) and
     * the documents modal's "Agendar Envio" ("Escreve aqui uma nota para o
     * banco", which carries the dossier). They post to the same endpoint, and
     * the box called both an "envio personalizado" — so a scheduled dossier was
     * described to the GC as the one thing it is not.
     */
    public function test_the_box_tells_a_scheduled_dossier_from_a_scheduled_custom_email(): void
    {
        $proposal = $this->makeProcess();
        $document = $this->makeDocument($proposal);

        // The assertions are about props, not about the page's assets — and the
        // built manifest is not in the repo (it is produced in the image).
        $this->withoutVite();

        // Scheduled from the documents modal: carries document ids.
        $this->actingAs($this->creditManager)
            ->post(route('process.schedule-bank-send', ['id' => $proposal->id]), [
                'note'         => 'Documentação em anexo.',
                'recipients'   => $this->recipients(),
                'document_ids' => [$document->id],
                'scheduled_at' => now()->addDay()->format('Y-m-d H:i:s'),
            ]);

        $page = $this->actingAs($this->creditManager)
            ->get(route('process.detail', ['processId' => $proposal->id]));
        $scheduled = $page->viewData('page')['props']['scheduledBankSends'];

        $this->assertCount(1, $scheduled);
        $this->assertTrue($scheduled[0]['has_documents'], 'a dossier must not be announced as a custom email');
        $this->assertSame(['BPI'], $scheduled[0]['bank_names']);

        // And the other scheduler: no documents at all.
        \App\Models\ScheduledBankSend::query()->delete();
        $this->actingAs($this->creditManager)
            ->post(route('process.schedule-bank-send', ['id' => $proposal->id]), [
                'note'         => 'Só um email.',
                'recipients'   => $this->recipients(),
                'document_ids' => [],
                'scheduled_at' => now()->addDay()->format('Y-m-d H:i:s'),
            ]);

        $page = $this->actingAs($this->creditManager)
            ->get(route('process.detail', ['processId' => $proposal->id]));
        $scheduled = $page->viewData('page')['props']['scheduledBankSends'];

        $this->assertCount(1, $scheduled);
        $this->assertFalse($scheduled[0]['has_documents']);
    }

    /**
     * A GC could create a scheduled send and had no way to undo it.
     *
     * The only thing that cancelled a pending schedule was "Todos os bancos
     * responderam" — which also disarms the cadence and closes the channel — so
     * stopping tomorrow's send meant declaring every bank answered.
     */
    public function test_a_pending_scheduled_send_can_be_cancelled(): void
    {
        $proposal = $this->makeProcess();

        $path = 'bank-attachments/' . $proposal->id . '/agendado.pdf';
        Storage::disk('private')->put($path, '%PDF-1.4 agendado');

        $send = ScheduledBankSend::create([
            'proposal_id'  => $proposal->id,
            'note'         => 'Para amanhã',
            'recipients'   => $this->recipients(),
            'document_ids' => [],
            'attachments'  => [['path' => $path, 'name' => 'agendado.pdf', 'mime' => 'application/pdf']],
            'scheduled_at' => now()->addDay(),
            'status'       => 'pending',
            'created_by'   => $this->creditManager->id,
        ]);

        $this->actingAs($this->creditManager)
            ->post(route('process.cancel-scheduled-bank-send', ['id' => $proposal->id]), [
                'scheduled_id' => $send->id,
            ])->assertSessionHas('success');

        $send->refresh();
        $this->assertSame('cancelled', $send->status);
        $this->assertNull($send->attachments);
        $this->assertFalse(
            Storage::disk('private')->exists($path),
            'cancelling must release the parked files, like every other terminal path'
        );

        // And nothing goes out when the hour arrives.
        \Illuminate\Support\Carbon::setTestNow(now()->addDays(2));
        Mail::fake();
        $this->artisan('banks:send-scheduled')->assertSuccessful();
        Mail::assertNothingSent();
        \Illuminate\Support\Carbon::setTestNow();
    }

    /** A schedule id from another process must not be cancellable through this one. */
    public function test_cancelling_is_scoped_to_the_process_in_the_url(): void
    {
        $mine    = $this->makeProcess();
        $theirs  = $this->makeProcess();

        $send = ScheduledBankSend::create([
            'proposal_id'  => $theirs->id,
            'note'         => 'Do outro processo',
            'recipients'   => $this->recipients(),
            'document_ids' => [],
            'scheduled_at' => now()->addDay(),
            'status'       => 'pending',
            'created_by'   => $this->creditManager->id,
        ]);

        $this->actingAs($this->creditManager)
            ->post(route('process.cancel-scheduled-bank-send', ['id' => $mine->id]), [
                'scheduled_id' => $send->id,
            ]);

        $this->assertSame('pending', $send->fresh()->status, 'another process\'s schedule must be untouched');
    }

    /** An already-sent schedule cannot be "cancelled" after the bank has it. */
    public function test_a_send_that_already_fired_cannot_be_cancelled(): void
    {
        $proposal = $this->makeProcess();

        $send = ScheduledBankSend::create([
            'proposal_id'  => $proposal->id,
            'note'         => 'Ja saiu',
            'recipients'   => $this->recipients(),
            'document_ids' => [],
            'scheduled_at' => now()->subHour(),
            'status'       => 'sent',
            'created_by'   => $this->creditManager->id,
        ]);

        $this->actingAs($this->creditManager)
            ->post(route('process.cancel-scheduled-bank-send', ['id' => $proposal->id]), [
                'scheduled_id' => $send->id,
            ])->assertSessionHasErrors('scheduled');

        $this->assertSame('sent', $send->fresh()->status);
    }

    private function logBankSend(
        Proposal $proposal,
        string $bank,
        string $email,
        $sentAt = null
    ): void {
        $sentAt = $sentAt ?: now();

        DB::table('proposal_email_logs')->insert([
            'proposal_id'     => $proposal->id,
            'email_type_key'  => 'documents_sent_to_bank',
            'recipient_email' => $email,
            'recipient_name'  => $bank,
            'subject'         => 'Processo de crédito — Documentação',
            'sent_at'         => $sentAt,
            'created_at'      => $sentAt,
            'updated_at'      => $sentAt,
        ]);
    }

    /**
     * LF-355 (André, 23/08): nothing automatic ever leaves for a bank off the
     * back of a send. The first send arms nothing — it only records WHEN it
     * happened, which is what the day-after cadence counts from.
     */
    public function test_the_first_send_does_not_switch_the_daily_reminder_on(): void
    {
        $proposal = $this->makeProcess();
        $document = $this->makeDocument($proposal);

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Documentação em anexo.',
                'recipients'   => $this->recipients(),
                'document_ids' => [$document->id],
            ]);

        $fresh = $proposal->fresh();
        $this->assertNull($fresh->banks_daily_reminder_time);
        $this->assertFalse((bool) $fresh->banks_auto_reminders_enabled);
        $this->assertNotNull($fresh->banks_first_sent_at);
    }

    /**
     * LF-1084: one scheduled email produced two rows in the history. The second
     * was not a duplicated log — it was a second EMAIL. The first send switched
     * the daily reminder on with a default hour and left
     * banks_daily_reminder_last_sent_on empty, so the every-minute command found
     * the process due and fired "reforçamos o pedido enviado anteriormente" at
     * the same bank about a minute after the documentation. The reminder now
     * waits for the day after the send, and for the GC to have asked for it.
     */
    public function test_a_send_does_not_produce_a_second_email_the_same_day(): void
    {
        $proposal = $this->makeProcess();
        $document = $this->makeDocument($proposal);

        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('next monday')->setTime(14, 0));
        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Documentação em anexo.',
                'recipients'   => $this->recipients(),
                'document_ids' => [$document->id],
            ]);

        // Even with the cadence armed by hand right after the send, the same
        // day stays quiet.
        $this->actingAs($this->creditManager)
            ->post(route('process.banks-daily-reminder', ['id' => $proposal->id]), ['time' => '09:00']);

        $this->artisan('banks:send-daily-reminders')->assertSuccessful();

        Mail::assertSent(ProcessDocumentsToBanksMail::class, 1);
        $this->assertSame(1, DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)
            ->where('email_type_key', 'documents_sent_to_bank')
            ->count());

        \Illuminate\Support\Carbon::setTestNow();
    }

    /**
     * LF-1084, the half that survived the first fix.
     *
     * `banks_first_sent_at` anchors the cadence to the first send on the
     * PROCESS and is stamped once. But partial sends are the normal way to work
     * (LF-353), so the second, third and fourth bank each get their first
     * contact days later — and each was being chased the same morning with
     * "reforçamos o pedido enviado anteriormente", for a request it had had for
     * forty minutes. The day-after rule has to hold per bank.
     */
    public function test_a_bank_first_contacted_today_is_not_reminded_today(): void
    {
        // A Tuesday, so "today" and "yesterday" are both business days.
        $tuesday = \Illuminate\Support\Carbon::parse('next tuesday');

        $proposal = $this->makeProcess();
        $document = $this->makeDocument($proposal);

        // The process has been running for days: BPI was contacted last week,
        // the GC armed the 09:00 cadence, and it last ran yesterday.
        $proposal->forceFill([
            'stage'                             => 'Simulação banco',
            'banks_daily_reminder_time'         => '09:00',
            'banks_auto_reminders_enabled'      => true,
            'banks_first_sent_at'               => $tuesday->copy()->subDays(4)->setTime(10, 0),
            'banks_daily_reminder_last_sent_on' => $tuesday->copy()->subDay()->toDateString(),
        ])->save();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt');

        // 08:20, before the reminder hour: the dossier goes to the CGD for the
        // first time.
        \Illuminate\Support\Carbon::setTestNow($tuesday->copy()->setTime(8, 20));
        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Documentação em anexo.',
                'recipients'   => [[
                    'bank_name'       => 'CGD',
                    'email'           => 'gestor@cgd-teste.pt',
                    'gestor_nome'     => 'Gestor CGD',
                    'gestor_contacto' => '210000001',
                ]],
                'document_ids' => [$document->id],
            ]);

        // 09:30 the same morning: the cadence runs.
        \Illuminate\Support\Carbon::setTestNow($tuesday->copy()->setTime(9, 30));
        Mail::fake();
        $this->artisan('banks:send-daily-reminders')->assertSuccessful();

        $sent = Mail::sent(ProcessDocumentsToBanksMail::class);

        // The CGD had its documents seventy minutes ago — it is not chased.
        $this->assertSame(0, $sent->filter(fn ($m) => $m->hasTo('gestor@cgd-teste.pt'))->count());
        // The BPI, contacted last week, still is — this must not silence the
        // whole process, only the bank that has not had its day yet.
        $this->assertSame(1, $sent->filter(fn ($m) => $m->hasTo('gestor@bpi-teste.pt'))->count());

        // One GC action, one line in the CGD's history.
        $this->assertSame(1, DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)
            ->where('recipient_email', 'gestor@cgd-teste.pt')
            ->count());

        \Illuminate\Support\Carbon::setTestNow();
    }

    /** The day after, the bank that was quiet yesterday joins the cadence. */
    public function test_a_bank_first_contacted_yesterday_is_reminded_today(): void
    {
        $tuesday = \Illuminate\Support\Carbon::parse('next tuesday');

        $proposal = $this->makeProcess();
        $proposal->forceFill([
            'stage'                             => 'Simulação banco',
            'banks_daily_reminder_time'         => '09:00',
            'banks_auto_reminders_enabled'      => true,
            'banks_first_sent_at'               => $tuesday->copy()->subDays(4)->setTime(10, 0),
            'banks_daily_reminder_last_sent_on' => $tuesday->copy()->subDay()->toDateString(),
        ])->save();

        \Illuminate\Support\Carbon::setTestNow($tuesday->copy()->subDay()->setTime(16, 0));
        $this->logBankSend($proposal, 'CGD', 'gestor@cgd-teste.pt');

        \Illuminate\Support\Carbon::setTestNow($tuesday->copy()->setTime(9, 30));
        Mail::fake();
        $this->artisan('banks:send-daily-reminders')->assertSuccessful();

        $this->assertSame(1, Mail::sent(ProcessDocumentsToBanksMail::class)
            ->filter(fn ($m) => $m->hasTo('gestor@cgd-teste.pt'))->count());

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_the_first_reminder_only_goes_out_the_day_after_the_send(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill([
            'stage'                        => 'Simulação banco',
            'banks_daily_reminder_time'    => '09:00',
            'banks_auto_reminders_enabled' => true,
            'banks_first_sent_at'          => \Illuminate\Support\Carbon::parse('next monday')->setTime(14, 0),
        ])->save();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt');

        // Same day, past the reminder hour: still nothing.
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('next monday')->setTime(15, 0));
        Mail::fake();
        $this->artisan('banks:send-daily-reminders')->assertSuccessful();
        Mail::assertNothingSent();

        // Next morning: the cadence starts.
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('next monday')->addDay()->setTime(9, 30));
        Mail::fake();
        $this->artisan('banks:send-daily-reminders')->assertSuccessful();
        Mail::assertSent(ProcessDocumentsToBanksMail::class, 1);

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_the_daily_reminder_stays_silent_until_the_gc_switches_it_on(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill([
            'stage'                        => 'Simulação banco',
            'banks_daily_reminder_time'    => '09:00',
            'banks_auto_reminders_enabled' => false,
            'banks_first_sent_at'          => \Illuminate\Support\Carbon::parse('next monday')->subDays(3),
        ])->save();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt');

        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('next monday')->setTime(9, 30));
        Mail::fake();

        $this->artisan('banks:send-daily-reminders')->assertSuccessful();

        Mail::assertNothingSent();

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_the_daily_reminder_goes_only_to_banks_without_a_reply_and_has_no_attachment(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill($this->armedReminders())->save();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt');
        $this->logBankSend($proposal, 'CGD', 'gestor@cgd-teste.pt');
        \App\Models\ProposalBankResponse::create([
            'proposal_id'  => $proposal->id,
            'bank_name'    => 'CGD',
            'responded_at' => now(),
        ]);

        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('next monday')->setTime(9, 30));
        Mail::fake();

        $this->artisan('banks:send-daily-reminders')->assertSuccessful();

        Mail::assertSent(ProcessDocumentsToBanksMail::class, 1);
        Mail::assertSent(ProcessDocumentsToBanksMail::class, function ($mail) {
            return $mail->hasTo('gestor@bpi-teste.pt')
                && $mail->isReminder
                && $mail->zipPath === null;
        });
        $this->assertSame(now()->toDateString(), $proposal->fresh()->banks_daily_reminder_last_sent_on->toDateString());

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_the_daily_reminder_sends_at_most_once_per_day(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill($this->armedReminders())->save();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt');

        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('next monday')->setTime(9, 30));
        Mail::fake();

        $this->artisan('banks:send-daily-reminders')->assertSuccessful();
        $this->artisan('banks:send-daily-reminders')->assertSuccessful();

        Mail::assertSent(ProcessDocumentsToBanksMail::class, 1);

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_the_daily_reminder_waits_for_the_chosen_hour(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill($this->armedReminders())->save();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt');

        // 08:00 as the office reads the clock. Written in the app's own (UTC)
        // timezone this said 09:00 in Lisbon and the cadence was right to fire —
        // the hour the GC types means Lisbon, so the test has to say Lisbon too.
        \Illuminate\Support\Carbon::setTestNow(
            \Illuminate\Support\Carbon::parse('next monday', 'Europe/Lisbon')->setTime(8, 0)
        );
        Mail::fake();

        $this->artisan('banks:send-daily-reminders')->assertSuccessful();

        Mail::assertNothingSent();
        $this->assertNull($proposal->fresh()->banks_daily_reminder_last_sent_on);

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_the_daily_reminder_stops_when_the_channel_is_closed(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill($this->armedReminders() + [
            'banks_responded_at' => now(),
            'banks_responded_by' => $this->creditManager->id,
        ])->save();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt');

        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('next monday')->setTime(9, 30));
        Mail::fake();

        $this->artisan('banks:send-daily-reminders')->assertSuccessful();

        Mail::assertNothingSent();

        \Illuminate\Support\Carbon::setTestNow();
    }

    /**
     * LF-358 — the bug the Margarida hit. She ticked Bankinter and CGD, the
     * only two banks this process had ever emailed, and the page came back
     * saying every bank had responded: marking the last CONTACTED bank silently
     * closed the whole channel, while the grid in front of her listed six.
     * Marking a bank now marks that bank and nothing else.
     */
    public function test_marking_some_banks_as_responded_never_marks_the_others(): void
    {
        $proposal = $this->makeProcess();
        foreach (['BPI', 'CGD', 'Bankinter'] as $bank) {
            $this->logBankSend($proposal, $bank, 'gestor@' . strtolower($bank) . '-teste.pt');
        }

        $pending = ScheduledBankSend::create([
            'proposal_id'  => $proposal->id,
            'note'         => 'Lembrete',
            'recipients'   => $this->recipients(),
            'document_ids' => [],
            'scheduled_at' => now()->addDay(),
            'status'       => 'pending',
            'created_by'   => $this->creditManager->id,
        ]);

        foreach (['Bankinter', 'CGD'] as $bank) {
            $this->actingAs($this->creditManager)
                ->post(route('process.bank-responded', ['id' => $proposal->id]), [
                    'bank_name' => $bank,
                    'responded' => true,
                ])
                ->assertRedirect();
        }

        // Exactly the two she ticked, and nothing else moved.
        $this->assertSame(
            ['Bankinter', 'CGD'],
            \App\Models\ProposalBankResponse::where('proposal_id', $proposal->id)
                ->orderBy('bank_name')->pluck('bank_name')->all()
        );
        $this->assertNull($proposal->fresh()->banks_responded_at);
        $this->assertSame('pending', $pending->fresh()->status);
    }

    /**
     * Even when the banks marked happen to be every bank the process contacted,
     * the state is not flipped behind the GC's back — closing is her button.
     */
    public function test_marking_every_contacted_bank_still_does_not_close_the_channel(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill($this->armedReminders())->save();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt');
        $this->logBankSend($proposal, 'CGD', 'gestor@cgd-teste.pt');

        foreach (['BPI', 'CGD'] as $bank) {
            $this->actingAs($this->creditManager)
                ->post(route('process.bank-responded', ['id' => $proposal->id]), [
                    'bank_name' => $bank,
                    'responded' => true,
                ])
                ->assertSessionHas('success');
        }

        // The cadence stays armed — the GC never asked for it to stop — but it
        // has nobody left to chase.
        $fresh = $proposal->fresh();
        $this->assertNull($fresh->banks_responded_at);
        $this->assertTrue((bool) $fresh->banks_auto_reminders_enabled);

        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('next monday')->setTime(9, 30));
        Mail::fake();
        $this->artisan('banks:send-daily-reminders')->assertSuccessful();
        Mail::assertNothingSent();
        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_a_bank_reply_can_be_unmarked(): void
    {
        $proposal = $this->makeProcess();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt');
        \App\Models\ProposalBankResponse::create([
            'proposal_id'  => $proposal->id,
            'bank_name'    => 'BPI',
            'responded_at' => now(),
        ]);

        $this->actingAs($this->creditManager)
            ->post(route('process.bank-responded', ['id' => $proposal->id]), [
                'bank_name' => 'BPI',
                'responded' => false,
            ]);

        $this->assertDatabaseMissing('proposal_bank_responses', [
            'proposal_id' => $proposal->id,
            'bank_name'   => 'BPI',
        ]);
    }

    /**
     * LF-101139 — marking a bank as «respondeu» before any bank was emailed (the
     * usual case early in a process) answered 500 AFTER saving: map() over an
     * EMPTY Eloquent collection stays an Eloquent collection, and diff() then
     * called getKey() on the bank-name strings.
     */
    public function test_marking_a_reply_before_any_bank_was_emailed_does_not_fail(): void
    {
        $proposal = $this->makeProcess();

        $this->actingAs($this->creditManager)
            ->post(route('process.bank-responded', ['id' => $proposal->id]), [
                'bank_name' => 'CGD',
                'responded' => true,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertNotNull(\App\Models\ProposalBankResponse::where('proposal_id', $proposal->id)
            ->where('bank_name', 'CGD')->value('responded_at'));
    }

    public function test_the_daily_reminder_hour_can_be_changed_and_switched_off(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill(['banks_daily_reminder_time' => '09:00'])->save();

        $this->actingAs($this->creditManager)
            ->post(route('process.banks-daily-reminder', ['id' => $proposal->id]), ['time' => '14:30'])
            ->assertRedirect();
        $this->assertSame('14:30', $proposal->fresh()->banks_daily_reminder_time);

        $this->actingAs($this->creditManager)
            ->post(route('process.banks-daily-reminder', ['id' => $proposal->id]), ['time' => null])
            ->assertRedirect();
        $this->assertNull($proposal->fresh()->banks_daily_reminder_time);

        $this->actingAs($this->creditManager)
            ->post(route('process.banks-daily-reminder', ['id' => $proposal->id]), ['time' => '25:99'])
            ->assertSessionHasErrors('time');
    }

    // -- Sender, weekdays, stage gate and escalation (user decisions 18/08) --

    /** Seed a daily-reminder log row on a given day. */
    private function logDailyReminder(Proposal $proposal, string $bank, \Illuminate\Support\Carbon $when): void
    {
        DB::table('proposal_email_logs')->insert([
            'proposal_id'     => $proposal->id,
            'email_type_key'  => 'documents_sent_to_bank',
            'recipient_email' => 'gestor@banco-teste.pt',
            'recipient_name'  => $bank,
            'subject'         => 'Lembrete: pedido de simulação',
            'context'         => json_encode(['bank_name' => $bank, 'daily_reminder' => true]),
            'sent_at'         => $when,
            'created_at'      => $when,
            'updated_at'      => $when,
        ]);
    }

    public function test_emails_to_the_banks_are_sent_as_the_processs_credit_manager(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill(['credit_manager_id' => $this->creditManager->id])->save();
        $this->makeDocument($proposal);

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'       => 'Documentação em anexo.',
                'recipients' => $this->recipients(),
            ]);

        Mail::assertSent(ProcessDocumentsToBanksMail::class, function ($mail) {
            // from()/replyTo() set the Mailable's own address arrays (the
            // Envelope stays null on faked mail), so inspect those directly.
            $from = collect($mail->from)->pluck('address');
            $replyTo = collect($mail->replyTo)->pluck('address');

            return $from->contains($this->creditManager->email)
                && $replyTo->contains($this->creditManager->email);
        });
    }

    /**
     * Mesma resolução dos emails de cliente (Proposal::creditManagerSender):
     * uma GC que perdeu o papel (desativada → Inactive) deixa de assinar os
     * emails aos bancos, que saem do remetente default da app.
     */
    public function test_a_credit_manager_who_lost_the_role_no_longer_signs_bank_emails(): void
    {
        Role::findOrCreate('Inactive', 'web');
        $former = User::factory()->create(['email' => 'ex.gestora@lfimovida.example']);
        $former->assignRole('Inactive');

        $proposal = $this->makeProcess();
        $proposal->forceFill(['credit_manager_id' => $former->id])->save();
        $this->makeDocument($proposal);

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'       => 'Documentação em anexo.',
                'recipients' => $this->recipients(),
            ]);

        // Âncora positiva: o email aos bancos SAIU; só o remetente mudou.
        Mail::assertSent(ProcessDocumentsToBanksMail::class, function ($mail) use ($former) {
            $addresses = collect($mail->from)->pluck('address')
                ->merge(collect($mail->replyTo)->pluck('address'));

            return !$addresses->contains($former->email);
        });
        Mail::assertNotSent(ProcessDocumentsToBanksMail::class, function ($mail) use ($former) {
            return collect($mail->from)->pluck('address')->contains($former->email);
        });
    }

    // -- LF-1098: frequency in working days --------------------------------

    /** An armed process whose documents went out the week before 09/11/2026. */
    private function armedWithInterval(int $interval, string $lastEvaluated = '2026-11-09'): Proposal
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill([
            'stage'                                 => 'Simulação banco',
            'banks_daily_reminder_time'             => '09:00',
            'banks_auto_reminders_enabled'          => true,
            'banks_first_sent_at'                   => \Illuminate\Support\Carbon::parse('2026-11-02 10:00'),
            'banks_daily_reminder_last_sent_on'     => $lastEvaluated,
            'banks_reminder_interval_business_days' => $interval,
        ])->save();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt', \Illuminate\Support\Carbon::parse('2026-11-02 10:00'));

        return $proposal->fresh();
    }

    public function test_a_new_process_reminds_every_working_day_by_default(): void
    {
        $proposal = $this->makeProcess();

        $this->assertSame(1, \App\Console\Commands\SendDailyBankReminders::intervalFor($proposal));
        $this->assertSame(1, (int) DB::table('proposals')->where('id', $proposal->id)->value('banks_reminder_interval_business_days'));
    }

    /**
     * The card's core criterion: the preview and the command use the same
     * reckoning. Walk four weeks, day by day: what the box announces at 08:00
     * is exactly the day the command sends at 09:30, for every frequency, and
     * consecutive sends are N working days apart, weekends never used.
     */
    public function test_the_preview_and_the_command_agree_for_every_frequency(): void
    {
        foreach ([1 => 14, 2 => 7, 3 => 4, 5 => 2] as $interval => $expectedSends) {
            $proposal = $this->armedWithInterval($interval);
            $sentOn = [];
            $day = \Illuminate\Support\Carbon::parse('2026-11-10');

            for ($i = 0; $i < 19; $i++, $day->addDay()) {
                \Illuminate\Support\Carbon::setTestNow($day->copy()->setTime(8, 0));
                $announced = \App\Console\Commands\SendDailyBankReminders::nextReminderDateFor($proposal->fresh())?->toDateString();

                \Illuminate\Support\Carbon::setTestNow($day->copy()->setTime(9, 30));
                Mail::fake();
                $this->artisan('banks:send-daily-reminders')->assertSuccessful();
                $sent = count(Mail::sent(ProcessDocumentsToBanksMail::class)) > 0;

                $this->assertSame(
                    $announced === $day->toDateString(),
                    $sent,
                    "interval {$interval}, {$day->toDateString()}: announced {$announced}"
                );
                if ($sent) {
                    $this->assertFalse($day->isWeekend());
                    $sentOn[] = $day->toDateString();
                }
            }

            $this->assertCount($expectedSends, $sentOn, "interval {$interval}: " . implode(', ', $sentOn));
            $previous = '2026-11-09';
            foreach ($sentOn as $date) {
                $this->assertSame(
                    $interval,
                    (int) \Illuminate\Support\Carbon::parse($previous)->diffInWeekdays(\Illuminate\Support\Carbon::parse($date)),
                    "interval {$interval}: {$previous} → {$date}"
                );
                $previous = $date;
            }
            $proposal->delete();
        }

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_a_weekly_reminder_holds_back_the_days_in_between(): void
    {
        // Evaluated on Monday 09/11: the next one is Monday 16/11, not before.
        $proposal = $this->armedWithInterval(5);

        foreach (['2026-11-10', '2026-11-13'] as $quietDay) {
            \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse($quietDay)->setTime(9, 30));
            Mail::fake();
            $this->artisan('banks:send-daily-reminders')->assertSuccessful();
            Mail::assertNothingSent();
            $this->assertSame('2026-11-09', $proposal->fresh()->banks_daily_reminder_last_sent_on->toDateString(), "{$quietDay} must not consume the cadence");
        }

        $this->assertSame('16-11-2026', \App\Console\Commands\SendDailyBankReminders::nextReminderDateFor($proposal->fresh())->format('d-m-Y'));

        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-11-16')->setTime(9, 30));
        Mail::fake();
        $this->artisan('banks:send-daily-reminders')->assertSuccessful();
        Mail::assertSent(ProcessDocumentsToBanksMail::class, 1);

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_the_per_bank_mute_still_silences_a_less_frequent_cadence(): void
    {
        $proposal = $this->armedWithInterval(2);
        \App\Models\ProposalBankResponse::create([
            'proposal_id'        => $proposal->id,
            'bank_name'          => 'BPI',
            'reminders_muted_at' => now(),
        ]);

        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-11-11')->setTime(9, 30));
        Mail::fake();
        $this->artisan('banks:send-daily-reminders')->assertSuccessful();
        Mail::assertNothingSent();

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_the_global_switch_still_silences_a_less_frequent_cadence(): void
    {
        $proposal = $this->armedWithInterval(2);
        \App\Models\EmailNotificationType::where('key', 'bank_daily_reminder')->firstOrFail()
            ->setting->update(['is_enabled' => false]);

        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-11-11')->setTime(9, 30));
        Mail::fake();
        $this->artisan('banks:send-daily-reminders')->assertSuccessful();
        Mail::assertNothingSent();
        $this->assertSame('2026-11-09', $proposal->fresh()->banks_daily_reminder_last_sent_on->toDateString());

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_the_frequency_is_saved_with_the_hour_and_validated(): void
    {
        $proposal = $this->makeProcess();

        $this->actingAs($this->creditManager)
            ->post(route('process.banks-daily-reminder', ['id' => $proposal->id]), ['time' => '09:00', 'interval' => 3])
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->assertSame(3, $proposal->fresh()->banks_reminder_interval_business_days);
        $this->assertStringContainsString('2× por semana', session('success'));

        // Changing only the hour keeps the frequency.
        $this->actingAs($this->creditManager)
            ->post(route('process.banks-daily-reminder', ['id' => $proposal->id]), ['time' => '10:00'])
            ->assertRedirect();
        $this->assertSame(3, $proposal->fresh()->banks_reminder_interval_business_days);

        foreach ([4, 0, 'semanal'] as $bad) {
            $this->actingAs($this->creditManager)
                ->post(route('process.banks-daily-reminder', ['id' => $proposal->id]), ['time' => '09:00', 'interval' => $bad])
                ->assertSessionHasErrors('interval');
        }
        $this->assertSame(3, $proposal->fresh()->banks_reminder_interval_business_days);
    }

    public function test_the_daily_reminder_skips_weekends(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill($this->armedReminders())->save();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt');

        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('next saturday')->setTime(9, 30));
        Mail::fake();

        $this->artisan('banks:send-daily-reminders')->assertSuccessful();

        Mail::assertNothingSent();
        $this->assertNull($proposal->fresh()->banks_daily_reminder_last_sent_on);

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_the_daily_reminder_only_runs_in_the_bank_stages(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill($this->armedReminders('Banco Selecionado'))->save();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt');

        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('next monday')->setTime(9, 30));
        Mail::fake();

        $this->artisan('banks:send-daily-reminders')->assertSuccessful();

        Mail::assertNothingSent();

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_on_the_fifth_day_without_replies_the_gc_gets_a_check_alert(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill($this->armedReminders() + [
            'credit_manager_id' => $this->creditManager->id,
        ])->save();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt');
        foreach (range(1, 4) as $daysAgo) {
            $this->logDailyReminder($proposal, 'BPI', \Illuminate\Support\Carbon::parse('next monday')->subDays($daysAgo)->setTime(9, 0));
        }

        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('next monday')->setTime(9, 30));
        Mail::fake();

        $this->artisan('banks:send-daily-reminders')->assertSuccessful();

        Mail::assertSent(\App\Mail\BankRemindersEscalationMail::class, function ($mail) {
            return $mail->mode === 'check' && $mail->hasTo($this->creditManager->email);
        });
        $this->assertNotNull($proposal->fresh()->banks_daily_reminder_time);

        \Illuminate\Support\Carbon::setTestNow();
    }

    /**
     * LF-355: "todos os dias até que ela retire da seleção". The cadence used
     * to switch itself off on the 10th silent day; it now keeps going and only
     * nudges the GC again.
     */
    public function test_the_daily_reminder_no_longer_switches_itself_off(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill($this->armedReminders() + [
            'credit_manager_id' => $this->creditManager->id,
        ])->save();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt');
        foreach (range(1, 9) as $daysAgo) {
            $this->logDailyReminder($proposal, 'BPI', \Illuminate\Support\Carbon::parse('next monday')->subDays($daysAgo)->setTime(9, 0));
        }

        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('next monday')->setTime(9, 30));
        Mail::fake();

        $this->artisan('banks:send-daily-reminders')->assertSuccessful();

        Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($mail) => $mail->isReminder);
        Mail::assertNotSent(
            \App\Mail\BankRemindersEscalationMail::class,
            fn ($mail) => $mail->mode === 'stopped'
        );

        $fresh = $proposal->fresh();
        $this->assertSame('09:00', $fresh->banks_daily_reminder_time);
        $this->assertTrue((bool) $fresh->banks_auto_reminders_enabled);

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_a_consultant_cannot_close_the_channel(): void
    {
        $proposal = $this->makeProcess();
        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');

        $this->actingAs($consultant)
            ->post(route('process.mark-banks-responded', ['id' => $proposal->id]), ['responded' => true])
            ->assertForbidden();
    }

    // -- Repeated partial sends (LF-353) -------------------------------------

    /**
     * Whether the process detail page offers the "Enviar para os bancos" button
     * with the process parked in $stage.
     */
    private function sendButtonOfferedAt(Proposal $proposal, string $stage): bool
    {
        // The assertion is about a prop, not about the page's assets — and the
        // built manifest is not in the repo (it is produced in the image).
        $this->withoutVite();

        $proposal->forceFill(['stage' => $stage])->save();

        $response = $this->actingAs($this->creditManager)
            ->get("/processos/detalhe/{$proposal->fresh()->id}");
        $response->assertOk();

        return (bool) $response->viewData('page')['props']['canSendDocumentsToBanks'];
    }

    /**
     * The button in the documents panel used to disappear the moment the
     * communication box appeared, which turned "Enviar para os bancos" into a
     * one-shot. Documentation reaches the GC piecemeal — four papers to the BPI
     * today, two to the CGD tomorrow — so it has to survive the first send.
     */
    public function test_the_send_button_survives_the_first_send(): void
    {
        $proposal = $this->makeProcess();

        $this->assertTrue($this->sendButtonOfferedAt($proposal, 'Documentos Aprovados'), 'Documentos Aprovados');
        $this->assertTrue($this->sendButtonOfferedAt($proposal, 'Simulação banco'), 'Simulação banco — envios parciais seguintes');
    }

    /**
     * LF-1151 (processo 5009): the window used to end at "Simulação banco",
     * which is one stage short of the normal flow — saveClientReport() moves the
     * process to "Simulação de Bancos Enviada", so sending the report to the
     * client took the button away by itself and documents that arrived
     * afterwards (by WhatsApp, in the reported case) had no way out. The chosen
     * bank keeps asking for papers up to the deed, so the button now lives for
     * as long as the simulation map does: approved and still open.
     */
    public function test_the_send_button_stays_through_the_whole_bank_negotiation(): void
    {
        $proposal = $this->makeProcess();

        foreach ([
            'Simulação de Bancos Enviada', // a etapa do 5009
            'Banco Selecionado',
            'Crédito Aprovado',
            'Escrituras Agendada',
        ] as $stage) {
            $this->assertTrue($this->sendButtonOfferedAt($proposal, $stage), $stage);
        }
    }

    public function test_the_send_button_is_absent_before_the_documents_are_approved(): void
    {
        $proposal = $this->makeProcess();

        foreach ([
            'Novo',
            'RGPD enviado',
            'RGPD Submetido',
            'Documentos requisitados',
            'Documentos em validação',
        ] as $stage) {
            $this->assertFalse($this->sendButtonOfferedAt($proposal, $stage), $stage);
        }
    }

    public function test_the_send_button_is_absent_on_a_closed_process(): void
    {
        $proposal = $this->makeProcess();

        foreach (['Escriturado', 'Cancelado', 'Descontinuado', 'Recusado RGPD'] as $stage) {
            $this->assertFalse($this->sendButtonOfferedAt($proposal, $stage), $stage);
        }
    }

    /**
     * Widening the window must not turn a late re-send into a stage change: the
     * process moves to "Simulação banco" only on the first send out of
     * "Documentos Aprovados". A process already at "Banco Selecionado" is being
     * fed extra papers, not restarted.
     */
    public function test_a_late_re_send_does_not_move_the_stage_back(): void
    {
        $proposal = $this->makeProcess();
        $document = $this->makeDocument($proposal);
        $proposal->forceFill(['stage' => 'Banco Selecionado'])->save();

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Documentos que chegaram por WhatsApp.',
                'recipients'   => $this->recipients(),
                'document_ids' => [$document->id],
            ])->assertSessionHas('success');

        Mail::assertSent(ProcessDocumentsToBanksMail::class, 1);
        $this->assertSame('Banco Selecionado', $proposal->fresh()->stage);
    }

    public function test_a_second_partial_send_reaches_only_the_bank_chosen_this_time(): void
    {
        $proposal = $this->makeProcess();
        $first = $this->makeDocument($proposal);

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Primeira leva de documentos.',
                'recipients'   => $this->recipients(), // BPI
                'document_ids' => [$first->id],
            ])->assertSessionHas('success');

        $second = $this->makeDocument($proposal);

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Chegou mais documentação.',
                'recipients'   => [[
                    'bank_name' => 'CGD',
                    'email'     => 'gestor@cgd-teste.pt',
                ]],
                'document_ids' => [$second->id],
            ])->assertSessionHas('success');

        Mail::assertSent(ProcessDocumentsToBanksMail::class, 2);
        $this->assertSame(
            ['BPI', 'CGD'],
            DB::table('proposal_email_logs')->where('proposal_id', $proposal->id)
                ->orderBy('recipient_name')->pluck('recipient_name')->all()
        );
    }

    // -- The first email asks for the simulations (LF-354) --------------------

    public function test_the_first_documents_email_asks_the_bank_for_the_simulations(): void
    {
        $proposal = $this->makeProcess();
        $document = $this->makeDocument($proposal);

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Segue a documentação.',
                'recipients'   => $this->recipients(),
                'document_ids' => [$document->id],
            ]);

        Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($mail) => $mail->asksForSimulations);

        // A later top-up send to the SAME bank does not repeat the request.
        $another = $this->makeDocument($proposal);
        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Mais um documento.',
                'recipients'   => $this->recipients(),
                'document_ids' => [$another->id],
            ]);

        Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($mail) => !$mail->asksForSimulations);
    }

    /**
     * The request is per BANK, not per process. LF-353 makes partial sends the
     * normal way of working, so a bank first contacted on the third send would
     * otherwise receive documentation with nothing asked of it.
     */
    public function test_a_bank_contacted_for_the_first_time_on_a_later_send_still_gets_the_request(): void
    {
        $proposal = $this->makeProcess();
        $first = $this->makeDocument($proposal);

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Primeira leva, só para o BPI.',
                'recipients'   => $this->recipients(), // BPI
                'document_ids' => [$first->id],
            ]);

        $second = $this->makeDocument($proposal);
        Mail::fake();

        // Same send, two banks: the BPI has heard from us, the CGD has not.
        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Chegou mais documentação.',
                'recipients'   => [
                    ['bank_name' => 'BPI', 'email' => 'gestor@bpi-teste.pt'],
                    ['bank_name' => 'CGD', 'email' => 'gestor@cgd-teste.pt'],
                ],
                'document_ids' => [$second->id],
            ]);

        Mail::assertSent(
            ProcessDocumentsToBanksMail::class,
            fn ($mail) => $mail->hasTo('gestor@cgd-teste.pt') && $mail->asksForSimulations
        );
        Mail::assertSent(
            ProcessDocumentsToBanksMail::class,
            fn ($mail) => $mail->hasTo('gestor@bpi-teste.pt') && !$mail->asksForSimulations
        );
    }

    /**
     * A note-only email must not spend the process's "first send" — otherwise
     * firing the reminder tab once meant the real documentation email that
     * followed went out without asking for anything.
     */
    public function test_a_message_with_no_documents_does_not_consume_the_first_send(): void
    {
        $proposal = $this->makeProcess();

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Bom dia, vamos enviar a documentação ainda hoje.',
                'recipients'   => $this->recipients(),
                'document_ids' => [],
            ]);

        $this->assertNull($proposal->fresh()->banks_first_sent_at);

        $document = $this->makeDocument($proposal);
        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Segue a documentação.',
                'recipients'   => $this->recipients(),
                'document_ids' => [$document->id],
            ]);

        Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($mail) => $mail->asksForSimulations);
        $this->assertNotNull($proposal->fresh()->banks_first_sent_at);
    }

    public function test_the_simulations_request_is_rendered_in_the_first_email(): void
    {
        $html = (new ProcessDocumentsToBanksMail(
            bankName: 'BPI',
            noteText: 'Segue a documentação.',
            processNumber: 'LFS.01.001',
            zipPath: null,
            asksForSimulations: true,
        ))->render();

        $this->assertStringContainsString('enviar-nos a vossa simulação de financiamento', $html);
    }

    // -- Attachments on the custom email (LF-356) ----------------------------

    public function test_the_gc_can_attach_an_ad_hoc_file_to_a_bank_email(): void
    {
        $proposal = $this->makeProcess();

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Segue o comprovativo que o banco pediu.',
                'recipients'   => $this->recipients(),
                'document_ids' => [],
                'attachments'  => [
                    \Illuminate\Http\UploadedFile::fake()->create('comprovativo.pdf', 20, 'application/pdf'),
                ],
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        Mail::assertSent(ProcessDocumentsToBanksMail::class, function ($mail) {
            return count($mail->extraAttachments) === 1
                && $mail->extraAttachments[0]['name'] === 'comprovativo.pdf';
        });

        $log = DB::table('proposal_email_logs')->where('proposal_id', $proposal->id)->first();
        $this->assertStringContainsString('comprovativo.pdf', (string) $log->context);
    }

    public function test_a_scheduled_email_keeps_its_attachments_until_it_fires(): void
    {
        $proposal = $this->makeProcess();

        $this->actingAs($this->creditManager)
            ->post(route('process.schedule-bank-send', ['id' => $proposal->id]), [
                'note'         => 'Envio agendado com anexo.',
                'recipients'   => $this->recipients(),
                'document_ids' => [],
                'attachments'  => [
                    \Illuminate\Http\UploadedFile::fake()->create('minuta.pdf', 10, 'application/pdf'),
                ],
                'scheduled_at' => now()->addDay()->format('Y-m-d H:i:s'),
            ])->assertSessionHas('success');

        $send = ScheduledBankSend::where('proposal_id', $proposal->id)->firstOrFail();
        $this->assertCount(1, $send->attachments);
        $this->assertTrue(Storage::disk('private')->exists($send->attachments[0]['path']));

        $send->forceFill(['scheduled_at' => now()->subMinute()])->save();
        Mail::fake();

        $this->artisan('banks:send-scheduled')->assertSuccessful();

        Mail::assertSent(ProcessDocumentsToBanksMail::class, function ($mail) {
            return count($mail->extraAttachments) === 1
                && $mail->extraAttachments[0]['name'] === 'minuta.pdf';
        });
    }

    // -- Closing the channel only stops the automation (LF-357) --------------

    public function test_a_custom_email_still_goes_out_with_the_channel_closed(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill($this->armedReminders() + [
            'banks_responded_at' => now(),
            'banks_responded_by' => $this->creditManager->id,
        ])->save();

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Uma última questão sobre a proposta.',
                'recipients'   => $this->recipients(),
                'document_ids' => [],
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        Mail::assertSent(ProcessDocumentsToBanksMail::class, 1);
    }

    public function test_closing_the_channel_disarms_the_automatic_reminders(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill($this->armedReminders())->save();

        $this->actingAs($this->creditManager)
            ->post(route('process.mark-banks-responded', ['id' => $proposal->id]), ['responded' => true]);

        $this->assertFalse((bool) $proposal->fresh()->banks_auto_reminders_enabled);
    }

    // -- The history says WHICH email went out (LF-1085) ---------------------

    public function test_the_history_records_the_subject_and_the_start_of_the_body(): void
    {
        $proposal = $this->makeProcess();

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => "Bom dia,\n\nfaltam-nos as condições de spread para fecharmos a comparação.",
                'subject'      => 'Spread — processo LFS teste',
                'recipients'   => $this->recipients(),
                'document_ids' => [],
            ]);

        $log = DB::table('proposal_email_logs')->where('proposal_id', $proposal->id)->firstOrFail();

        // Her wording survives; the correlation head is put in front of it
        // (Package L) rather than replacing it.
        $this->assertStringContainsString('Spread — processo LFS teste', $log->subject);
        $this->assertStringContainsString('[LF-' . $proposal->number . ']', $log->subject);
        $this->assertStringContainsString(
            'faltam-nos as condições de spread',
            json_decode((string) $log->context, true)['body_preview'] ?? ''
        );
    }

    public function test_the_body_preview_is_collapsed_and_truncated(): void
    {
        $preview = \App\Http\Controllers\ProcessManagementController::emailBodyPreview(
            "Linha um\r\n\r\n\r\n   Linha    dois \n  Linha três " . str_repeat('x', 1200)
        );

        // LF-100174: os parágrafos sobrevivem (um máximo de uma linha em
        // branco), o espaço horizontal continua a colapsar, e o limite passou
        // de 160 para 1000 — é o que se lê no histórico.
        $this->assertStringStartsWith("Linha um\n\nLinha dois\nLinha três", $preview);
        // Exatamente 1000 + o "..." (caracteres, não bytes: "três"). Um
        // `<=` deixava o limite voltar a 160 sem nenhum teste dar por isso.
        $this->assertSame(1003, mb_strlen($preview));
        $this->assertStringEndsWith('...', $preview);
    }

    public function test_the_body_preview_keeps_an_angle_bracket_from_a_plain_text_note(): void
    {
        // A nota é texto simples e segue escapada para o banco; "<" é
        // vocabulário normal numa nota financeira. strip_tags() lia-o como
        // uma tag por fechar e deitava fora tudo o que vinha a seguir —
        // «Spread » era o que ficava no histórico.
        $preview = \App\Http\Controllers\ProcessManagementController::emailBodyPreview(
            "Spread <1,2% e TAN < 3%.\n\nContacto: <joao@banco.pt>"
        );

        $this->assertSame("Spread <1,2% e TAN < 3%.\n\nContacto: <joao@banco.pt>", $preview);
    }

    public function test_the_body_preview_keeps_a_short_email_whole(): void
    {
        $preview = \App\Http\Controllers\ProcessManagementController::emailBodyPreview(
            "Boa tarde,\n\nJunto envio a documentação.\n\nCumprimentos"
        );

        $this->assertSame("Boa tarde,\n\nJunto envio a documentação.\n\nCumprimentos", $preview);
    }

    // -- Admin → Definições de Email gates the bank mail ---------------------

    // -- "Retirar da seleção" (LF-355) ---------------------------------------

    /**
     * The cadence had no way to drop a single bank other than "Marcar resposta",
     * which writes a reply that never happened into the ledger the Mida reads
     * back. Taking a bank out of the reminders is now its own decision.
     */
    public function test_a_bank_taken_out_of_the_selection_stops_being_reminded(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill($this->armedReminders())->save();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt');
        $this->logBankSend($proposal, 'CGD', 'gestor@cgd-teste.pt');

        $this->actingAs($this->creditManager)
            ->post(route('process.bank-reminders-mute', ['id' => $proposal->id]), [
                'bank_name' => 'CGD',
                'muted'     => true,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        // Muting is not a reply: the row records the exclusion and nothing else.
        $row = \App\Models\ProposalBankResponse::where('proposal_id', $proposal->id)
            ->where('bank_name', 'CGD')->firstOrFail();
        $this->assertNull($row->responded_at);
        $this->assertNotNull($row->reminders_muted_at);

        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('next monday')->setTime(9, 30));
        Mail::fake();

        $this->artisan('banks:send-daily-reminders')->assertSuccessful();

        Mail::assertSent(ProcessDocumentsToBanksMail::class, 1);
        Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($mail) => $mail->hasTo('gestor@bpi-teste.pt'));

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_a_bank_can_be_put_back_into_the_selection(): void
    {
        $proposal = $this->makeProcess();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt');

        foreach ([true, false] as $muted) {
            $this->actingAs($this->creditManager)
                ->post(route('process.bank-reminders-mute', ['id' => $proposal->id]), [
                    'bank_name' => 'BPI',
                    'muted'     => $muted,
                ])->assertRedirect();
        }

        $this->assertDatabaseMissing('proposal_bank_responses', [
            'proposal_id' => $proposal->id,
            'bank_name'   => 'BPI',
        ]);
    }

    public function test_unmarking_a_reply_keeps_the_bank_out_of_the_reminders(): void
    {
        $proposal = $this->makeProcess();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt');

        $this->actingAs($this->creditManager)
            ->post(route('process.bank-reminders-mute', ['id' => $proposal->id]), ['bank_name' => 'BPI', 'muted' => true]);
        $this->actingAs($this->creditManager)
            ->post(route('process.bank-responded', ['id' => $proposal->id]), ['bank_name' => 'BPI', 'responded' => true]);
        $this->actingAs($this->creditManager)
            ->post(route('process.bank-responded', ['id' => $proposal->id]), ['bank_name' => 'BPI', 'responded' => false]);

        $row = \App\Models\ProposalBankResponse::where('proposal_id', $proposal->id)
            ->where('bank_name', 'BPI')->firstOrFail();
        $this->assertNull($row->responded_at);
        $this->assertNotNull($row->reminders_muted_at);
    }

    public function test_a_consultant_cannot_take_a_bank_out_of_the_reminders(): void
    {
        $proposal = $this->makeProcess();
        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');

        $this->actingAs($consultant)
            ->post(route('process.bank-reminders-mute', ['id' => $proposal->id]), ['bank_name' => 'BPI'])
            ->assertForbidden();
    }

    // -- Attachment safety and lifecycle (LF-356) ----------------------------

    public function test_an_executable_attachment_is_refused(): void
    {
        $proposal = $this->makeProcess();

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Segue em anexo.',
                'recipients'   => $this->recipients(),
                'document_ids' => [],
                'attachments'  => [
                    \Illuminate\Http\UploadedFile::fake()->create('payload.exe', 8, 'application/x-msdownload'),
                ],
            ])
            ->assertSessionHasErrors('attachments.0');

        Mail::assertNothingSent();
    }

    public function test_the_outgoing_mime_is_derived_from_the_file_not_the_request(): void
    {
        $proposal = $this->makeProcess();

        // A real PNG on disk that announces itself to the server as a PDF —
        // the fake uploader cannot express this, because it reports back
        // whatever mime it was handed.
        $path = tempnam(sys_get_temp_dir(), 'lfpng') . '.png';
        file_put_contents($path, base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
        ));
        $lying = new \Illuminate\Http\UploadedFile($path, 'grafico.png', 'application/pdf', null, true);

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Segue em anexo.',
                'recipients'   => $this->recipients(),
                'document_ids' => [],
                'attachments'  => [$lying],
            ])
            ->assertSessionHas('success');

        Mail::assertSent(ProcessDocumentsToBanksMail::class, function ($mail) {
            return $mail->extraAttachments[0]['mime'] === 'image/png';
        });

        @unlink($path);
    }

    public function test_an_attachment_filename_cannot_smuggle_a_path(): void
    {
        $proposal = $this->makeProcess();

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Segue em anexo.',
                'recipients'   => $this->recipients(),
                'document_ids' => [],
                'attachments'  => [
                    \Illuminate\Http\UploadedFile::fake()->create('../../etc/passwd.pdf', 4, 'application/pdf'),
                ],
            ])
            ->assertSessionHas('success');

        Mail::assertSent(ProcessDocumentsToBanksMail::class, function ($mail) {
            return $mail->extraAttachments[0]['name'] === 'passwd.pdf';
        });
    }

    public function test_attachments_do_not_survive_the_send_they_belong_to(): void
    {
        $proposal = $this->makeProcess();

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Segue o comprovativo.',
                'recipients'   => $this->recipients(),
                'document_ids' => [],
                'attachments'  => [
                    \Illuminate\Http\UploadedFile::fake()->create('comprovativo.pdf', 20, 'application/pdf'),
                ],
            ])->assertSessionHas('success');

        // The history keeps the name; the bytes are gone.
        $log = DB::table('proposal_email_logs')->where('proposal_id', $proposal->id)->firstOrFail();
        $this->assertStringContainsString('comprovativo.pdf', (string) $log->context);
        $this->assertEmpty(Storage::disk('private')->files('bank-attachments/' . $proposal->id));
    }

    public function test_cancelling_the_channel_drops_the_files_a_schedule_was_holding(): void
    {
        $proposal = $this->makeProcess();

        $this->actingAs($this->creditManager)
            ->post(route('process.schedule-bank-send', ['id' => $proposal->id]), [
                'note'         => 'Agendado com anexo.',
                'recipients'   => $this->recipients(),
                'document_ids' => [],
                'attachments'  => [
                    \Illuminate\Http\UploadedFile::fake()->create('minuta.pdf', 10, 'application/pdf'),
                ],
                'scheduled_at' => now()->addDay()->format('Y-m-d H:i:s'),
            ])->assertSessionHas('success');

        $this->assertNotEmpty(Storage::disk('private')->files('bank-attachments/' . $proposal->id));

        $this->actingAs($this->creditManager)
            ->post(route('process.mark-banks-responded', ['id' => $proposal->id]), ['responded' => true]);

        $this->assertEmpty(Storage::disk('private')->files('bank-attachments/' . $proposal->id));
    }

    public function test_a_blocked_send_leaves_no_files_behind(): void
    {
        $proposal = $this->makeProcess();
        $this->disableBankEmails();

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Nota',
                'recipients'   => $this->recipients(),
                'document_ids' => [],
                'attachments'  => [
                    \Illuminate\Http\UploadedFile::fake()->create('nota.pdf', 5, 'application/pdf'),
                ],
            ])->assertSessionHasErrors('recipients');

        Mail::assertNothingSent();
        $this->assertEmpty(Storage::disk('private')->files('bank-attachments/' . $proposal->id));
    }

    // -- Office clock (Europe/Lisbon) ----------------------------------------

    /**
     * APP_TIMEZONE is UTC but "às 09:00" means 09:00 in Lisbon. In summer the
     * two are an hour apart, so a cadence set for 09:00 used to go out at 10:00
     * Lisbon — and a send late on a Lisbon evening could be "reminded" before
     * the office had turned the page.
     */
    public function test_the_reminder_hour_and_the_day_boundary_follow_lisbon(): void
    {
        $proposal = $this->makeProcess();
        // 23:30 in Lisbon on a summer Monday is still 22:30 UTC the same day.
        $lisbonSendMoment = \Illuminate\Support\Carbon::parse('2026-07-06 23:30', 'Europe/Lisbon');
        $proposal->forceFill([
            'stage'                        => 'Simulação banco',
            'banks_daily_reminder_time'    => '09:00',
            'banks_auto_reminders_enabled' => true,
            'banks_first_sent_at'          => $lisbonSendMoment->copy()->utc(),
        ])->save();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt', $lisbonSendMoment->copy()->utc());

        // 08:30 Lisbon the next morning = 07:30 UTC. The hour has not arrived
        // in Lisbon, even though the UTC clock already reads past 09:00 the
        // previous evening.
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-07-07 08:30', 'Europe/Lisbon'));
        Mail::fake();
        $this->artisan('banks:send-daily-reminders')->assertSuccessful();
        Mail::assertNothingSent();

        // 09:30 Lisbon: due.
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-07-07 09:30', 'Europe/Lisbon'));
        Mail::fake();
        $this->artisan('banks:send-daily-reminders')->assertSuccessful();
        Mail::assertSent(ProcessDocumentsToBanksMail::class, 1);

        \Illuminate\Support\Carbon::setTestNow();
    }

    /**
     * The other half of the same clock bug, and the one the day-after rule
     * hangs on: a send just after midnight in Lisbon is still the previous
     * calendar day in UTC, so comparing dates in UTC let the cadence fire on
     * the very day the documents went out.
     */
    public function test_a_send_just_after_lisbon_midnight_is_not_reminded_that_same_day(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill([
            'stage'                        => 'Simulação banco',
            'banks_daily_reminder_time'    => '09:00',
            'banks_auto_reminders_enabled' => true,
            // 00:30 Tuesday in Lisbon = 23:30 Monday in UTC.
            'banks_first_sent_at'          => \Illuminate\Support\Carbon::parse('2026-07-07 00:30', 'Europe/Lisbon')->utc(),
        ])->save();
        $this->logBankSend(
            $proposal,
            'BPI',
            'gestor@bpi-teste.pt',
            \Illuminate\Support\Carbon::parse('2026-07-07 00:30', 'Europe/Lisbon')->utc()
        );

        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-07-07 09:30', 'Europe/Lisbon'));
        Mail::fake();
        $this->artisan('banks:send-daily-reminders')->assertSuccessful();
        Mail::assertNothingSent();

        // The morning after, it starts.
        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2026-07-08 09:30', 'Europe/Lisbon'));
        Mail::fake();
        $this->artisan('banks:send-daily-reminders')->assertSuccessful();
        Mail::assertSent(ProcessDocumentsToBanksMail::class, 1);

        \Illuminate\Support\Carbon::setTestNow();
    }

    // -- Misc hardening -------------------------------------------------------

    public function test_the_body_preview_survives_malformed_utf8(): void
    {
        $preview = \App\Http\Controllers\ProcessManagementController::emailBodyPreview(
            "Olá \xB0 mundo   partido"
        );

        $this->assertNotNull($preview);
        $this->assertStringContainsString('mundo', $preview);
    }

    public function test_arming_the_cadence_never_lets_it_fire_the_same_day(): void
    {
        $proposal = $this->makeProcess();
        // A process muted long ago carries a stale date the command reads as
        // "due today" the moment the cadence comes back on.
        $proposal->forceFill([
            'stage'                             => 'Simulação banco',
            'banks_first_sent_at'               => \Illuminate\Support\Carbon::parse('next monday')->subDays(20),
            'banks_daily_reminder_last_sent_on' => \Illuminate\Support\Carbon::parse('next monday')->subDays(15)->toDateString(),
        ])->save();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt');

        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('next monday')->setTime(10, 0));

        $this->actingAs($this->creditManager)
            ->post(route('process.banks-daily-reminder', ['id' => $proposal->id]), ['time' => '09:00'])
            ->assertRedirect();

        Mail::fake();
        $this->artisan('banks:send-daily-reminders')->assertSuccessful();
        Mail::assertNothingSent();

        \Illuminate\Support\Carbon::setTestNow();
    }

    // -- Correlação do assunto e Message-ID (Package L) ----------------------

    /** Give the process's first holder a NIF, so the subject can carry one. */
    private function withNif(Proposal $proposal, string $nif = '123456789'): Proposal
    {
        $proposal->loadProposalDetails();
        $proposal->proposalDetails->accountHolders()->first()->forceFill(['nif' => $nif])->save();

        return $proposal->fresh();
    }

    public function test_the_subject_carries_a_delimited_token_plus_name_and_nif(): void
    {
        $proposal = $this->makeProcess();
        $this->withNif($proposal);
        $document = $this->makeDocument($proposal);

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Segue a documentação.',
                'recipients'   => $this->recipients(),
                'document_ids' => [$document->id],
            ]);

        $subject = (string) DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)->value('subject');

        $this->assertStringContainsString('[LF-' . $proposal->number . ']', $subject);
        $this->assertStringContainsString('João Silva', $subject);
        $this->assertStringContainsString('NIF 123456789', $subject);

        // And the parser half of the contract reads it back.
        $this->assertSame(
            $proposal->number,
            \App\Services\BankEmailCorrelation::processReferenceFromSubject($subject)
        );
    }

    public function test_the_daily_reminder_subject_carries_the_same_token(): void
    {
        $proposal = $this->makeProcess();
        $this->withNif($proposal);
        $proposal->forceFill($this->armedReminders())->save();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt');

        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('next monday')->setTime(9, 30));
        Mail::fake();

        $this->artisan('banks:send-daily-reminders')->assertSuccessful();

        $subject = (string) DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)
            ->where('context', 'like', '%daily_reminder%')
            ->value('subject');

        $this->assertStringContainsString('[LF-' . $proposal->number . ']', $subject);
        $this->assertStringContainsString('NIF 123456789', $subject);

        \Illuminate\Support\Carbon::setTestNow();
    }

    /**
     * The GC may write her own subject; she may not cost the process its way
     * home. A subject that kept the token is hers untouched, one that lost it
     * gets the structured head put back in front.
     */
    public function test_a_custom_subject_keeps_or_regains_the_token(): void
    {
        $proposal = $this->makeProcess();
        $this->withNif($proposal);

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Uma questão rápida.',
                'subject'      => 'Dúvida sobre o spread',
                'recipients'   => $this->recipients(),
                'document_ids' => [],
            ]);

        $subject = (string) DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)->value('subject');

        $this->assertStringContainsString('[LF-' . $proposal->number . ']', $subject);
        $this->assertStringContainsString('Dúvida sobre o spread', $subject);

        // A subject she wrote that already carries the right token keeps her
        // words and is not given a second one.
        $hers = '[LF-' . $proposal->number . '] Reenvio da documentação';
        $rebuilt = \App\Services\BankEmailCorrelation::subject($proposal->fresh(), 'ignorado', $hers);

        $this->assertStringContainsString('Reenvio da documentação', $rebuilt);
        $this->assertSame(1, substr_count($rebuilt, '[LF-'));
        $this->assertStringContainsString('NIF 123456789', $rebuilt);
    }

    /**
     * The bug this guards against is the quiet one. The old check asked "does
     * this subject have a token?" instead of "does it have MINE?", so a subject
     * pasted from the previous email — which is exactly how a GC writes the
     * next one — carried another process's token through untouched, and the
     * bank's reply would have correlated confidently to the wrong file.
     */
    public function test_a_subject_carrying_another_processs_token_is_corrected(): void
    {
        $mine = $this->makeProcess();
        $this->withNif($mine);
        $other = $this->makeProcess();

        $pasted = '[LF-' . $other->number . '] Reenvio da documentação';
        $subject = \App\Services\BankEmailCorrelation::subject($mine->fresh(), 'Documentação', $pasted);

        $this->assertStringContainsString('[LF-' . $mine->number . ']', $subject);
        $this->assertStringNotContainsString($other->number, $subject);
        $this->assertSame(
            $mine->number,
            \App\Services\BankEmailCorrelation::processReferenceFromSubject($subject)
        );
        // Her words are still there — only the correlation head was corrected.
        $this->assertStringContainsString('Reenvio da documentação', $subject);
    }

    public function test_a_custom_subject_still_carries_the_holders(): void
    {
        $proposal = $this->makeProcess();
        $this->withNif($proposal);

        $subject = \App\Services\BankEmailCorrelation::subject(
            $proposal->fresh(),
            'Documentação',
            'Falta o comprovativo de morada'
        );

        $this->assertStringContainsString('João Silva (NIF 123456789)', $subject);
        $this->assertStringContainsString('Falta o comprovativo de morada', $subject);
    }

    public function test_a_process_without_a_number_gets_a_distinguishable_token(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill(['number' => null])->saveQuietly();

        $reference = \App\Services\BankEmailCorrelation::processReference($proposal->fresh());

        // "[LF-8]" would be ambiguous with the process NUMBERED 8; "[LF-P8]"
        // says which of the two it means.
        $this->assertSame('P' . $proposal->id, $reference);
        $this->assertSame(
            $reference,
            \App\Services\BankEmailCorrelation::processReferenceFromSubject("Re: [LF-{$reference}] assunto")
        );
    }

    public function test_the_token_survives_reply_and_forward_prefixes(): void
    {
        $proposal = $this->makeProcess();
        $reference = \App\Services\BankEmailCorrelation::processReference($proposal);

        foreach ([
            "Re: [LF-{$reference}] João Silva (NIF 123456789) — Documentação do processo",
            "RE: FW: [EXTERNAL] [LF-{$reference}] Documentação",
            "Fwd: Re: [ LF-{$reference} ] resposta do banco",
        ] as $subject) {
            $this->assertSame(
                $reference,
                \App\Services\BankEmailCorrelation::processReferenceFromSubject($subject),
                "Não reconheceu o token em: {$subject}"
            );
        }

        // A bare number is exactly what the delimiters exist to rule out.
        $this->assertNull(
            \App\Services\BankEmailCorrelation::processReferenceFromSubject("Proposta {$reference} de 5001 euros")
        );
    }

    public function test_both_holders_reach_the_subject(): void
    {
        $proposal = $this->makeProcess();
        $this->withNif($proposal);
        $proposal->loadProposalDetails();
        (new \App\Models\AccountHolder())->forceFill([
            'funding_proposal_id' => $proposal->proposalDetails->id,
            'name'                => 'Maria Santos',
            'email'               => 'maria@teste.pt',
            'phone_number'        => '912345679',
            'nif'                 => '987654321',
            'first_holder'        => false,
        ])->save();

        $subject = \App\Services\BankEmailCorrelation::subject($proposal->fresh(), 'Documentação do processo');

        $this->assertStringContainsString('João Silva (NIF 123456789)', $subject);
        $this->assertStringContainsString('Maria Santos (NIF 987654321)', $subject);
    }

    /**
     * The un-backfillable half of Package L: a Message-ID only exists at the
     * moment of sending, so every send from now on has to record one or that
     * conversation can never be matched to its replies.
     */
    /**
     * LF-100448, found on dev: the Message-ID write moved every bank send an
     * hour back in summer (sent_at with ON UPDATE CURRENT_TIMESTAMP, database
     * clock in UTC). The write has to carry sent_at itself.
     */
    public function test_storing_a_bank_message_id_keeps_the_summer_send_time(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-07-15 17:37:00', 'Europe/Lisbon'));
        $proposal = $this->makeProcess();
        $document = $this->makeDocument($proposal);

        Mail::fake();

        $updates = [];
        DB::listen(function ($query) use (&$updates) {
            if (str_starts_with(strtolower($query->sql), 'update') && str_contains($query->sql, 'message_id')) {
                $updates[] = $query->sql;
            }
        });

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Segue a documentação.',
                'recipients'   => $this->recipients(),
                'document_ids' => [$document->id],
            ]);

        $this->assertNotEmpty($updates);
        foreach ($updates as $sql) {
            $this->assertStringContainsString('sent_at', $sql);
        }
        $this->assertSame(
            '2026-07-15 17:37',
            substr((string) DB::table('proposal_email_logs')->where('proposal_id', $proposal->id)->value('sent_at'), 0, 16)
        );
    }

    public function test_every_bank_send_records_its_outgoing_message_id(): void
    {
        $proposal = $this->makeProcess();
        $document = $this->makeDocument($proposal);

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Segue a documentação.',
                'recipients'   => $this->recipients(),
                'document_ids' => [$document->id],
            ]);

        $messageId = DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)->value('message_id');

        $this->assertNotNull($messageId);
        // It travels on the message too, not just in our own column.
        Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($mail) => $mail->outgoingMessageId === $messageId);
        // And it says which process it belongs to, in case the row is ever lost.
        $this->assertSame(
            $proposal->id,
            \App\Services\BankEmailCorrelation::proposalIdFromMessageId($messageId)
        );
    }

    public function test_a_daily_reminder_records_its_own_message_id(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill($this->armedReminders())->save();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt');

        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('next monday')->setTime(9, 30));
        Mail::fake();

        $this->artisan('banks:send-daily-reminders')->assertSuccessful();

        $messageId = DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)
            ->where('context', 'like', '%daily_reminder%')
            ->value('message_id');

        $this->assertNotNull($messageId);

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_two_sends_never_share_a_message_id(): void
    {
        $proposal = $this->makeProcess();
        $document = $this->makeDocument($proposal);

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Segue a documentação.',
                'recipients'   => [
                    ['bank_name' => 'BPI', 'email' => 'gestor@bpi-teste.pt'],
                    ['bank_name' => 'CGD', 'email' => 'gestor@cgd-teste.pt'],
                ],
                'document_ids' => [$document->id],
            ]);

        $ids = DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)->pluck('message_id')->all();

        $this->assertCount(2, $ids);
        $this->assertCount(2, array_unique($ids));
    }

    /**
     * LF-1095's notice, in the L&F's own words. The sentence promising an
     * automatic bounce is held back until the auto-reply it describes exists —
     * telling a bank manager their email will be returned when nothing returns
     * it is worse than saying nothing.
     */
    public function test_the_keep_the_subject_notice_travels_with_the_email(): void
    {
        config(['services.bank_email.auto_reply_enabled' => false]);

        $html = (new ProcessDocumentsToBanksMail(
            bankName: 'BPI',
            noteText: 'Segue a documentação.',
            processNumber: '5001',
            keepSubjectNotice: true,
        ))->render();

        $this->assertStringContainsString('responda diretamente a este email', $html);
        $this->assertStringContainsString('sem alterar o assunto', $html);
        $this->assertStringNotContainsString('devolvidos automaticamente', $html);

        config(['services.bank_email.auto_reply_enabled' => true]);

        $withReject = (new ProcessDocumentsToBanksMail(
            bankName: 'BPI',
            noteText: 'Segue a documentação.',
            processNumber: '5001',
            keepSubjectNotice: true,
        ))->render();

        $this->assertStringContainsString('devolvidos automaticamente', $withReject);
    }

    /**
     * A forged In-Reply-To must not resolve. The helper is for logs, not for
     * authentication — the poller matches the indexed column — but a helper
     * whose docblock says "if it is one of ours" has to mean it.
     */
    public function test_a_message_id_from_another_domain_is_not_ours(): void
    {
        $proposal = $this->makeProcess();
        $ours = \App\Services\BankEmailCorrelation::messageId($proposal);

        $this->assertSame($proposal->id, \App\Services\BankEmailCorrelation::proposalIdFromMessageId($ours));
        $this->assertSame($proposal->id, \App\Services\BankEmailCorrelation::proposalIdFromMessageId("<{$ours}>"));

        foreach ([
            '<lf.999.abcdef@evil.com>',
            'lf.999.abcdef@lfimovida.pt.evil.com',
            '<lf.999.abcdef@>',
            'nao-e-nosso@example.org',
        ] as $forged) {
            $this->assertNull(
                \App\Services\BankEmailCorrelation::proposalIdFromMessageId($forged),
                "Aceitou um Message-ID que não é nosso: {$forged}"
            );
        }
    }

    /**
     * The history row is what the cadence reads to know who was contacted and
     * what the GC sees. Losing it must never be silent — LF production applies
     * migrations by hand, after the code is already live, so "the table does
     * not match the code yet" is a real state.
     */
    public function test_a_failed_history_write_is_reported_not_swallowed(): void
    {
        $proposal = $this->makeProcess();

        Log::shouldReceive('warning')
            ->atLeast()->once()
            ->withArgs(fn ($message) => str_contains((string) $message, 'NÃO registado no histórico'));
        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('debug')->zeroOrMoreTimes();
        Log::shouldReceive('error')->zeroOrMoreTimes();

        // A recipient_email longer than the column can hold: the send is fine,
        // the row is not.
        \App\Http\Controllers\ProcessManagementController::logBankEmail($proposal, [
            'recipient_email' => str_repeat('a', 300) . '@teste.pt',
            'recipient_name'  => 'BPI',
            'subject'         => 'Assunto',
            'context'         => [],
        ], 'lf.1.abc@teste.pt');

        $this->assertDatabaseCount('proposal_email_logs', 0);
    }

    /**
     * A scheduled custom email used to lose the GC's subject twice over: the
     * validator stripped it and the table had nowhere to keep it, so the email
     * left hours later under the generic one.
     */
    public function test_a_scheduled_custom_email_keeps_the_subject_the_gc_typed(): void
    {
        $proposal = $this->makeProcess();
        $this->withNif($proposal);

        $this->actingAs($this->creditManager)
            ->post(route('process.schedule-bank-send', ['id' => $proposal->id]), [
                'note'         => 'Segue conforme combinado.',
                'subject'      => 'Condições revistas',
                'recipients'   => $this->recipients(),
                'document_ids' => [],
                'scheduled_at' => now()->addDay()->format('Y-m-d H:i:s'),
            ])->assertSessionHas('success');

        $send = ScheduledBankSend::where('proposal_id', $proposal->id)->firstOrFail();
        $this->assertSame('Condições revistas', $send->subject);

        $send->forceFill(['scheduled_at' => now()->subMinute()])->save();
        Mail::fake();

        $this->artisan('banks:send-scheduled')->assertSuccessful();

        $logged = (string) DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)->value('subject');

        $this->assertStringContainsString('Condições revistas', $logged);
        $this->assertStringContainsString('[LF-' . $proposal->number . ']', $logged);
    }

    public function test_process_numbers_are_unique(): void
    {
        $first = $this->makeProcess();

        // The token resolves to exactly one process, so the database has to
        // guarantee that and not merely hope for it.
        $this->expectException(\Illuminate\Database\QueryException::class);

        $second = $this->makeProcess();
        $second->forceFill(['number' => $first->number])->saveQuietly();
    }

    // -- What the deploy migration does to live data -------------------------

    /** Re-run the opt-in/attachments migration against the current rows. */
    private function runBankCommsMigration(): void
    {
        $migration = require database_path('migrations/2026_08_23_120000_add_bank_comms_optin_and_attachments.php');
        $migration->up();
    }

    /**
     * The dangerous version of this migration read banks_daily_reminder_time as
     * "a GC asked for reminders here" and switched the automation on wherever it
     * was set. That column was stamped '09:00' by the OLD code at the first send
     * to the banks, with nobody choosing anything — so the backfill would have
     * armed daily mail towards the banks on every process that ever sent
     * documentation, which is exactly the automation the Liliana rejected.
     */
    public function test_the_deploy_never_arms_reminders_on_an_existing_process(): void
    {
        $proposal = $this->makeProcess();
        // Exactly the shape the old code left behind: an hour nobody chose.
        $proposal->forceFill([
            'stage'                        => 'Simulação banco',
            'banks_daily_reminder_time'    => '09:00',
            'banks_auto_reminders_enabled' => false,
        ])->save();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt');

        $this->runBankCommsMigration();

        $fresh = $proposal->fresh();
        $this->assertFalse((bool) $fresh->banks_auto_reminders_enabled, 'A migração não pode ligar a automação a ninguém.');
        // The anchor IS backfilled — it can only bound a cadence, never start one.
        $this->assertNotNull($fresh->banks_first_sent_at);

        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('next monday')->setTime(9, 30));
        Mail::fake();
        $this->artisan('banks:send-daily-reminders')->assertSuccessful();
        Mail::assertNothingSent();
        \Illuminate\Support\Carbon::setTestNow();
    }

    /**
     * document_ids changed meaning under this branch. A schedule persisted
     * before the deploy carried an empty list meaning "attach everything"; left
     * alone it would fire with no attachment at all and still be marked as sent.
     */
    public function test_the_deploy_rewrites_pending_schedules_to_name_their_documents(): void
    {
        $proposal = $this->makeProcess();
        $document = $this->makeDocument($proposal);

        $send = ScheduledBankSend::create([
            'proposal_id'  => $proposal->id,
            'note'         => 'Agendado antes do deploy.',
            'recipients'   => $this->recipients(),
            'document_ids' => [],
            'scheduled_at' => now()->addDay(),
            'status'       => 'pending',
            'created_by'   => $this->creditManager->id,
        ]);

        $this->runBankCommsMigration();

        $this->assertSame([$document->id], $send->fresh()->document_ids);

        // And it now fires carrying the dossier, as its author intended.
        $send->fresh()->forceFill(['scheduled_at' => now()->subMinute()])->save();
        Mail::fake();
        $this->artisan('banks:send-scheduled')->assertSuccessful();
        Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($mail) => $mail->zipPath !== null);
    }

    public function test_the_deploy_cancels_a_pending_schedule_with_nothing_to_attach(): void
    {
        $proposal = $this->makeProcess(); // no documents at all

        $send = ScheduledBankSend::create([
            'proposal_id'  => $proposal->id,
            'note'         => 'Agendado sem nada para anexar.',
            'recipients'   => $this->recipients(),
            'document_ids' => [],
            'scheduled_at' => now()->addDay(),
            'status'       => 'pending',
            'created_by'   => $this->creditManager->id,
        ]);

        $this->runBankCommsMigration();

        $this->assertSame('cancelled', $send->fresh()->status);
        $this->assertStringContainsString('migração', (string) $send->fresh()->error);
    }

    public function test_the_deploy_leaves_an_explicit_document_selection_alone(): void
    {
        $proposal = $this->makeProcess();
        $document = $this->makeDocument($proposal);
        $other = $this->makeDocument($proposal);

        $send = ScheduledBankSend::create([
            'proposal_id'  => $proposal->id,
            'note'         => 'Só um documento, de propósito.',
            'recipients'   => $this->recipients(),
            'document_ids' => [$document->id],
            'scheduled_at' => now()->addDay(),
            'status'       => 'pending',
            'created_by'   => $this->creditManager->id,
        ]);

        $this->runBankCommsMigration();

        $this->assertSame([$document->id], $send->fresh()->document_ids);
        $this->assertNotContains($other->id, $send->fresh()->document_ids);
    }

    /** Flip the Admin → Definições de Email switch for the bank documents email. */
    private function disableBankEmails(): void
    {
        $type = \App\Models\EmailNotificationType::firstOrCreate(
            ['key' => 'documents_sent_to_bank'],
            ['name' => 'Documentação enviada ao Banco', 'category' => 'financing', 'is_active' => true]
        );
        \App\Models\EmailNotificationSetting::updateOrCreate(
            ['email_notification_type_id' => $type->id],
            ['is_enabled' => false, 'recipient_type' => 'user_related']
        );
    }

    public function test_bank_emails_respect_the_admin_email_switch(): void
    {
        $proposal = $this->makeProcess();
        $this->disableBankEmails();

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Nota',
                'recipients'   => $this->recipients(),
                'document_ids' => [],
            ])
            ->assertSessionHasErrors('recipients');

        Mail::assertNothingSent();
    }

    // -- LF-1119: the bank must never receive a silently incomplete dossier --

    public function test_a_missing_file_blocks_the_send_and_names_it(): void
    {
        $proposal = $this->makeProcess();
        $ok = $this->makeDocument($proposal);
        $gone = $this->makeDocument($proposal);
        Storage::disk('private')->delete($gone->path);

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Documentação em anexo.',
                'recipients'   => $this->recipients(),
                'document_ids' => [$ok->id, $gone->id],
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('recipients');

        $error = session('errors')->get('recipients')[0];
        $this->assertStringContainsString('Envio bloqueado', $error);
        $this->assertStringContainsString('Recibos de vencimento', $error, 'the unavailable file must be NAMED to the GC');

        // Blocked means blocked: nothing left, for ANY bank, and no history row
        // claims otherwise.
        Mail::assertNothingSent();
        $this->assertSame(0, DB::table('proposal_email_logs')->where('proposal_id', $proposal->id)->count());
    }

    public function test_all_files_missing_blocks_with_the_named_list_not_the_old_lie(): void
    {
        $proposal = $this->makeProcess();
        $gone1 = $this->makeDocument($proposal);
        $gone2 = $this->makeDocument($proposal);
        Storage::disk('private')->delete($gone1->path);
        Storage::disk('private')->delete($gone2->path);

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Documentação em anexo.',
                'recipients'   => $this->recipients(),
                'document_ids' => [$gone1->id, $gone2->id],
            ])
            ->assertSessionHasErrors('recipients');

        $error = session('errors')->get('recipients')[0];
        // The old message claimed she had selected nothing — she had; the
        // server lost the files.
        $this->assertStringNotContainsString('Não há documentos selecionados', $error);
        $this->assertStringContainsString('Envio bloqueado: 2', $error);
        $this->assertStringContainsString('Recibos de vencimento', $error);

        Mail::assertNothingSent();
    }

    public function test_ids_matching_no_documents_get_a_truthful_message(): void
    {
        $proposal = $this->makeProcess();

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Documentação em anexo.',
                'recipients'   => $this->recipients(),
                'document_ids' => [999999],
            ])
            ->assertSessionHasErrors('recipients');

        $error = session('errors')->get('recipients')[0];
        $this->assertStringNotContainsString('Não há documentos selecionados', $error);
        $this->assertStringContainsString('já não existem no processo', $error);

        Mail::assertNothingSent();
    }

    public function test_an_all_present_selection_still_sends_normally(): void
    {
        $proposal = $this->makeProcess();
        $document = $this->makeDocument($proposal);

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Documentação em anexo.',
                'recipients'   => $this->recipients(),
                'document_ids' => [$document->id],
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        Mail::assertSent(ProcessDocumentsToBanksMail::class, 1);
    }

    public function test_a_scheduled_send_with_missing_files_is_blocked_and_records_them(): void
    {
        $proposal = $this->makeProcess();
        $ok = $this->makeDocument($proposal);
        $gone = $this->makeDocument($proposal);
        Storage::disk('private')->delete($gone->path);

        $send = ScheduledBankSend::create([
            'proposal_id'  => $proposal->id,
            'note'         => 'Documentação em anexo.',
            'recipients'   => $this->recipients(),
            'document_ids' => [$ok->id, $gone->id],
            'scheduled_at' => now()->subMinute(),
            'status'       => 'pending',
            'created_by'   => $this->creditManager->id,
        ]);

        Mail::fake();

        $this->artisan('banks:send-scheduled')->assertSuccessful();

        $fresh = $send->fresh();
        $this->assertSame('failed', $fresh->status);
        $this->assertStringContainsString('Envio bloqueado', $fresh->error);
        $this->assertStringContainsString('Recibos de vencimento', $fresh->error);

        Mail::assertNothingSent();
    }

    public function test_a_failed_scheduled_send_reaches_the_page_with_its_error(): void
    {
        $proposal = $this->makeProcess();

        // A blocked schedule (dossier incompleto) that already fired, and a
        // pending one: the page must show BOTH — before, the failed row was
        // filtered out and the block vanished without a trace.
        $failed = ScheduledBankSend::create([
            'proposal_id'  => $proposal->id,
            'note'         => 'Documentação em anexo.',
            'recipients'   => $this->recipients(),
            'document_ids' => [1],
            'scheduled_at' => now()->subHour(),
            'status'       => 'failed',
            'error'        => \App\Exceptions\BankDossierIncompleteException::messageFor(['Recibos de vencimento.pdf']),
            'created_by'   => $this->creditManager->id,
        ]);
        $pending = ScheduledBankSend::create([
            'proposal_id'  => $proposal->id,
            'note'         => 'Lembrete',
            'recipients'   => $this->recipients(),
            'document_ids' => [],
            'scheduled_at' => now()->addDay(),
            'status'       => 'pending',
            'created_by'   => $this->creditManager->id,
        ]);

        // The version is asked of the middleware directly: Inertia::getVersion()
        // only knows it after a first request has run the middleware, and this
        // test makes no other request before this one. Without a built manifest
        // the version is null — sent as a null header it beats the middleware's
        // '' default (the key exists) and null !== '' forces a spurious 409, so
        // coalesce to the same '' the middleware would assume for a missing header.
        $version = (new \App\Http\Middleware\HandleInertiaRequests())
            ->version(\Illuminate\Http\Request::create('/')) ?? '';

        $response = $this->actingAs($this->creditManager)
            ->withHeaders([
                'X-Inertia'                   => 'true',
                'X-Inertia-Version'           => $version,
                'X-Inertia-Partial-Component' => 'ProcessManagement/Detail',
                'X-Inertia-Partial-Data'      => 'scheduledBankSends',
            ])
            ->get("/processos/detalhe/{$proposal->id}");
        $response->assertOk();

        $rows = collect($response->json('props.scheduledBankSends'));
        $this->assertCount(2, $rows);

        $failedRow = $rows->firstWhere('id', $failed->id);
        $this->assertSame('failed', $failedRow['status']);
        $this->assertStringContainsString('Envio bloqueado', $failedRow['error']);
        $this->assertStringContainsString('Recibos de vencimento.pdf', $failedRow['error']);
        $this->assertNotNull($failedRow['created_at']);

        // The pending row keeps its shape (and no error leaks onto it).
        $pendingRow = $rows->firstWhere('id', $pending->id);
        $this->assertSame('pending', $pendingRow['status']);
        $this->assertNull($pendingRow['error']);
    }

    // -- LF-1118: a sender rejected by the relay must be named to the GC ----

    /** Every bank email goes out From: this GC (decision 18/08, kept 28/08). */
    private function assignGc(Proposal $proposal, string $email = 'gc2@lfimovida.pt'): User
    {
        $gc = User::factory()->create(['email' => $email]);
        $gc->assignRole('CreditManager');
        $proposal->forceFill(['credit_manager_id' => $gc->id])->save();

        return $gc;
    }

    /** Make every Mail::to(...)->send(...) throw the given transport error. */
    private function failEverySendWith(\Throwable $e): void
    {
        Mail::shouldReceive('to')->andReturnUsing(function () use ($e) {
            $pending = \Mockery::mock();
            $pending->shouldReceive('send')->andThrow($e);

            return $pending;
        });
    }

    public function test_a_sender_rejection_names_the_gc_address_in_the_error(): void
    {
        $proposal = $this->makeProcess();
        $document = $this->makeDocument($proposal);
        $this->assignGc($proposal, 'gc2@lfimovida.pt');

        // What the Exim relay actually said on process 240.
        $this->failEverySendWith(new \RuntimeException(
            'Expected response code "250" but got code "550", with message '
            . '"550-Verification failed for <gc2@lfimovida.pt> 550 Sender verify failed".'
        ));

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->fresh()->id]), [
                'note'         => 'Documentação em anexo.',
                'recipients'   => $this->recipients(),
                'document_ids' => [$document->id],
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('recipients');

        $error = session('errors')->get('recipients')[0];
        $this->assertStringContainsString('rejeitou o remetente gc2@lfimovida.pt', $error);
        $this->assertStringContainsString('mailbox da Gestora não existe ou está inválida', $error);
    }

    public function test_a_generic_transport_failure_keeps_the_generic_message(): void
    {
        $proposal = $this->makeProcess();
        $document = $this->makeDocument($proposal);
        $this->assignGc($proposal);

        $this->failEverySendWith(new \RuntimeException('Connection could not be established'));

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->fresh()->id]), [
                'note'         => 'Documentação em anexo.',
                'recipients'   => $this->recipients(),
                'document_ids' => [$document->id],
            ])
            ->assertSessionHasErrors('recipients');

        $error = session('errors')->get('recipients')[0];
        $this->assertStringContainsString('Falha no envio para: BPI', $error);
        $this->assertStringNotContainsString('rejeitou o remetente', $error);
    }

    public function test_a_rejection_naming_the_recipient_is_not_blamed_on_the_gc(): void
    {
        $proposal = $this->makeProcess();
        $document = $this->makeDocument($proposal);
        $this->assignGc($proposal, 'gc2@lfimovida.pt');

        // Same relay wording, but about the RECIPIENT's mailbox — the GC's
        // address is fine and must not be blamed.
        $this->failEverySendWith(new \RuntimeException(
            'Expected response code "250" but got code "550", with message '
            . '"550-Verification failed for <gestor@bpi.pt> 550 Sender verify failed".'
        ));

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->fresh()->id]), [
                'note'         => 'Documentação em anexo.',
                'recipients'   => $this->recipients(),
                'document_ids' => [$document->id],
            ])
            ->assertSessionHasErrors('recipients');

        $error = session('errors')->get('recipients')[0];
        $this->assertStringContainsString('Falha no envio para: BPI', $error);
        $this->assertStringNotContainsString('rejeitou o remetente', $error);
    }

    public function test_a_failed_send_writes_a_visible_failure_row_not_a_contact(): void
    {
        $proposal = $this->makeProcess();
        $document = $this->makeDocument($proposal);
        $this->assignGc($proposal, 'gc2@lfimovida.pt');

        $this->failEverySendWith(new \RuntimeException(
            '550-Verification failed for <gc2@lfimovida.pt> 550 Sender verify failed'
        ));

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->fresh()->id]), [
                'note'         => 'Documentação em anexo.',
                'recipients'   => $this->recipients(),
                'document_ids' => [$document->id],
            ]);

        // The failure is a history row the GC sees…
        $row = DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)
            ->where('email_type_key', 'bank_email_failed')
            ->first();
        $this->assertNotNull($row, 'the failed attempt must be on the process email history');
        $this->assertSame('BPI', $row->recipient_name);
        $context = json_decode((string) $row->context, true);
        $this->assertTrue($context['failed']);
        $this->assertStringContainsString('gc2@lfimovida.pt', $context['failure_reason']);

        // …but never a "contacted bank": the cadence and the first-contact
        // greeting read this key, and nothing left the building.
        $this->assertSame(0, DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)
            ->where('email_type_key', 'documents_sent_to_bank')
            ->count());
    }

    public function test_a_failed_daily_reminder_writes_a_visible_failure_row(): void
    {
        $tuesday = \Illuminate\Support\Carbon::parse('next tuesday');

        $proposal = $this->makeProcess();
        $proposal->forceFill([
            'stage'                             => 'Simulação banco',
            'banks_daily_reminder_time'         => '09:00',
            'banks_auto_reminders_enabled'      => true,
            'banks_first_sent_at'               => $tuesday->copy()->subDays(4)->setTime(10, 0),
            'banks_daily_reminder_last_sent_on' => $tuesday->copy()->subDay()->toDateString(),
        ])->save();
        $this->assignGc($proposal, 'gc2@lfimovida.pt');
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt', $tuesday->copy()->subDays(4)->setTime(10, 0));

        \Illuminate\Support\Carbon::setTestNow($tuesday->copy()->setTime(9, 30));
        $this->failEverySendWith(new \RuntimeException(
            '550-Verification failed for <gc2@lfimovida.pt> 550 Sender verify failed'
        ));

        $this->artisan('banks:send-daily-reminders')->assertSuccessful();

        $row = DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)
            ->where('email_type_key', 'bank_email_failed')
            ->first();
        $this->assertNotNull($row, 'a reminder that dies must leave a row the GC can see, not only a log line');
        $context = json_decode((string) $row->context, true);
        $this->assertTrue($context['failed']);
        $this->assertTrue($context['daily_reminder']);
        $this->assertStringContainsString('rejeitou o remetente gc2@lfimovida.pt', $context['failure_reason']);

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_a_failed_scheduled_send_records_the_actionable_reason(): void
    {
        $proposal = $this->makeProcess();
        $document = $this->makeDocument($proposal);
        $this->assignGc($proposal, 'gc2@lfimovida.pt');

        $send = ScheduledBankSend::create([
            'proposal_id'  => $proposal->id,
            'note'         => 'Documentação em anexo.',
            'recipients'   => $this->recipients(),
            'document_ids' => [$document->id],
            'scheduled_at' => now()->subMinute(),
            'status'       => 'pending',
            'created_by'   => $this->creditManager->id,
        ]);

        $this->failEverySendWith(new \RuntimeException(
            '550-Verification failed for <gc2@lfimovida.pt> 550 Sender verify failed'
        ));

        $this->artisan('banks:send-scheduled')->assertSuccessful();

        $fresh = $send->fresh();
        $this->assertSame('failed', $fresh->status);
        $this->assertStringContainsString('BPI', $fresh->error);
        $this->assertStringContainsString('rejeitou o remetente gc2@lfimovida.pt', $fresh->error);

        // And the history row the GC actually looks at exists too.
        $this->assertSame(1, DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)
            ->where('email_type_key', 'bank_email_failed')
            ->count());
    }

    // -- Sender rejected: one retry from the financing mailbox -------------

    /**
     * The relay refuses the GC's own address as sender (LF-1118) but accepts
     * the financing mailbox: the email is not lost any more — it goes out once
     * from financiamento@, counts as a contact, and a WARNING names the GC
     * whose mailbox needs fixing. A REAL transport here, not a Mockery double:
     * the second attempt must actually be accepted.
     */
    public function test_a_rejected_gc_sender_is_retried_once_from_the_financing_mailbox(): void
    {
        config(['mail.credit_from' => ['address' => 'financiamento@lfimovida.pt', 'name' => 'L&F Financiamentos']]);
        $proposal = $this->makeProcess();
        $document = $this->makeDocument($proposal);
        $this->assignGc($proposal, 'gc2@lfimovida.pt');

        Log::spy();
        $transport = \Tests\Concerns\SenderRejectingTransport::install(['gc2@lfimovida.pt']);

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->fresh()->id]), [
                'note'         => 'Documentação em anexo.',
                'recipients'   => $this->recipients(),
                'document_ids' => [$document->id],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(['gc2@lfimovida.pt'], $transport->rejected);
        $delivered = $transport->deliveredTo('gestor@bpi-teste.pt');
        $this->assertCount(1, $delivered, 'the bank gets the email exactly once');
        $this->assertSame('financiamento@lfimovida.pt', $delivered[0]->getFrom()[0]->getAddress());
        $this->assertSame(['financiamento@lfimovida.pt'], array_map(fn ($a) => $a->getAddress(), $delivered[0]->getReplyTo()));

        $this->assertSame(1, DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)->where('email_type_key', 'documents_sent_to_bank')->count());
        $this->assertSame(0, DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)->where('email_type_key', 'bank_email_failed')->count());

        Log::shouldHaveReceived('error')
            ->withArgs(fn ($message, $context = []) => ($context['gc_email'] ?? null) === 'gc2@lfimovida.pt'
                && ($context['bank'] ?? null) === 'BPI')
            ->once();
    }

    public function test_a_rejected_gc_sender_on_a_daily_reminder_is_retried_from_the_financing_mailbox(): void
    {
        config(['mail.credit_from' => ['address' => 'financiamento@lfimovida.pt', 'name' => 'L&F Financiamentos']]);
        $tuesday = \Illuminate\Support\Carbon::parse('next tuesday');

        $proposal = $this->makeProcess();
        $proposal->forceFill([
            'stage'                             => 'Simulação banco',
            'banks_daily_reminder_time'         => '09:00',
            'banks_auto_reminders_enabled'      => true,
            'banks_first_sent_at'               => $tuesday->copy()->subDays(4)->setTime(10, 0),
            'banks_daily_reminder_last_sent_on' => $tuesday->copy()->subDay()->toDateString(),
        ])->save();
        $this->assignGc($proposal, 'gc2@lfimovida.pt');
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt', $tuesday->copy()->subDays(4)->setTime(10, 0));

        \Illuminate\Support\Carbon::setTestNow($tuesday->copy()->setTime(9, 30));
        Log::spy();
        $transport = \Tests\Concerns\SenderRejectingTransport::install(['gc2@lfimovida.pt']);

        $this->artisan('banks:send-daily-reminders')->assertSuccessful();

        $this->assertSame(['gc2@lfimovida.pt'], $transport->rejected);
        $delivered = $transport->deliveredTo('gestor@bpi-teste.pt');
        $this->assertCount(1, $delivered);
        $this->assertSame('financiamento@lfimovida.pt', $delivered[0]->getFrom()[0]->getAddress());
        $this->assertSame(0, DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)->where('email_type_key', 'bank_email_failed')->count());
        Log::shouldHaveReceived('error')
            ->withArgs(fn ($message, $context = []) => ($context['gc_email'] ?? null) === 'gc2@lfimovida.pt')
            ->once();

        \Illuminate\Support\Carbon::setTestNow();
    }

    /** LF-100506 — servidor de email em baixo: o lembrete diário fica para a corrida seguinte. */
    public function test_mail_down_postpones_the_daily_bank_reminder_without_stamping_the_day(): void
    {
        $tuesday = \Illuminate\Support\Carbon::parse('next tuesday');
        $proposal = $this->makeProcess();
        $proposal->forceFill([
            'stage'                             => 'Simulação banco',
            'banks_daily_reminder_time'         => '09:00',
            'banks_auto_reminders_enabled'      => true,
            'banks_first_sent_at'               => $tuesday->copy()->subDays(4)->setTime(10, 0),
            'banks_daily_reminder_last_sent_on' => $tuesday->copy()->subDay()->toDateString(),
        ])->save();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt', $tuesday->copy()->subDays(4)->setTime(10, 0));

        \Illuminate\Support\Carbon::setTestNow($tuesday->copy()->setTime(9, 30));
        Mail::fake();
        \App\Support\MailCircuitBreaker::trip(new \Symfony\Component\Mailer\Exception\TransportException('Connection to "x" timed out.'));

        $this->artisan('banks:send-daily-reminders')->assertSuccessful();

        Mail::assertNothingOutgoing();
        $this->assertSame($tuesday->copy()->subDay()->toDateString(), $proposal->fresh()->banks_daily_reminder_last_sent_on->toDateString(), 'o dia não pode ser carimbado sem envio');
        $this->assertSame(0, DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)->where('email_type_key', 'bank_email_failed')->count());

        \Illuminate\Support\Carbon::setTestNow();
    }

    /** LF-100506 — servidor de email em baixo: o envio agendado fica pending, não failed. */
    public function test_mail_down_keeps_a_due_scheduled_send_pending(): void
    {
        $proposal = $this->makeProcess();
        $this->makeDocument($proposal);
        $due = ScheduledBankSend::create([
            'proposal_id'  => $proposal->id,
            'note'         => 'Vencido',
            'recipients'   => $this->recipients(),
            'document_ids' => [],
            'scheduled_at' => now()->subMinute(),
            'status'       => 'pending',
            'created_by'   => $this->creditManager->id,
        ]);

        Mail::fake();
        \App\Support\MailCircuitBreaker::trip(new \Symfony\Component\Mailer\Exception\TransportException('Connection to "x" timed out.'));

        $this->artisan('banks:send-scheduled')->assertSuccessful();

        Mail::assertNothingOutgoing();
        $this->assertSame('pending', $due->fresh()->status);
        $this->assertNull($due->fresh()->sent_at);
        $this->assertNull($due->fresh()->error);
    }

    /** Prova em curso noutro processo (meio-aberto, mail:probing presa). */
    private function holdMailProbeElsewhere(): void
    {
        \App\Support\MailGuardStore::cache()->put(\App\Support\MailCircuitBreaker::RECOVERING_KEY, true, now()->addDay());
        \App\Support\MailGuardStore::cache()->put(\App\Support\MailCircuitBreaker::PROBE_KEY, true, 60);
    }

    public function test_probe_held_elsewhere_postpones_the_daily_bank_reminder(): void
    {
        $tuesday = \Illuminate\Support\Carbon::parse('next tuesday');
        $proposal = $this->makeProcess();
        $proposal->forceFill([
            'stage'                             => 'Simulação banco',
            'banks_daily_reminder_time'         => '09:00',
            'banks_auto_reminders_enabled'      => true,
            'banks_first_sent_at'               => $tuesday->copy()->subDays(4)->setTime(10, 0),
            'banks_daily_reminder_last_sent_on' => $tuesday->copy()->subDay()->toDateString(),
        ])->save();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt', $tuesday->copy()->subDays(4)->setTime(10, 0));

        \Illuminate\Support\Carbon::setTestNow($tuesday->copy()->setTime(9, 30));
        Mail::fake();
        $this->holdMailProbeElsewhere();

        $this->artisan('banks:send-daily-reminders')->assertSuccessful();

        Mail::assertNothingOutgoing();
        $this->assertSame($tuesday->copy()->subDay()->toDateString(), $proposal->fresh()->banks_daily_reminder_last_sent_on->toDateString());
        $this->assertSame(0, DB::table('proposal_email_logs')
            ->where('proposal_id', $proposal->id)->where('email_type_key', 'bank_email_failed')->count());

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_probe_held_elsewhere_keeps_a_due_scheduled_send_pending(): void
    {
        $proposal = $this->makeProcess();
        $this->makeDocument($proposal);
        $due = ScheduledBankSend::create([
            'proposal_id'  => $proposal->id,
            'note'         => 'Vencido',
            'recipients'   => $this->recipients(),
            'document_ids' => [],
            'scheduled_at' => now()->subMinute(),
            'status'       => 'pending',
            'created_by'   => $this->creditManager->id,
        ]);

        Mail::fake();
        $this->holdMailProbeElsewhere();

        $this->artisan('banks:send-scheduled')->assertSuccessful();

        Mail::assertNothingOutgoing();
        $this->assertSame('pending', $due->fresh()->status);
        $this->assertNull($due->fresh()->error);
    }

    /** Meio-aberto SEM prova em curso: o comando segue (passa a ser a prova). */
    public function test_recovering_without_a_probe_lets_the_scheduled_send_go(): void
    {
        $proposal = $this->makeProcess();
        $this->makeDocument($proposal);
        $due = ScheduledBankSend::create([
            'proposal_id'  => $proposal->id,
            'note'         => 'Vencido',
            'recipients'   => $this->recipients(),
            'document_ids' => [],
            'scheduled_at' => now()->subMinute(),
            'status'       => 'pending',
            'created_by'   => $this->creditManager->id,
        ]);

        Mail::fake();
        \App\Support\MailGuardStore::cache()->put(\App\Support\MailCircuitBreaker::RECOVERING_KEY, true, now()->addDay());

        $this->artisan('banks:send-scheduled')->assertSuccessful();

        Mail::assertSent(ProcessDocumentsToBanksMail::class, 1);
        $this->assertSame('sent', $due->fresh()->status);
    }
}

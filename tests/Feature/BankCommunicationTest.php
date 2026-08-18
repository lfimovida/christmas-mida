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
            'priority'           => 'media',
            'number'             => 'TST-' . uniqid(),
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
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
        $req = FundingRequiredDocument::where('financing_type', 'Crédito Pessoal')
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
        $this->makeDocument($proposal);

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'       => 'Segue a documentação do processo.',
                'recipients' => $this->recipients(),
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

    public function test_sending_persists_the_bank_contact_for_reuse(): void
    {
        $proposal = $this->makeProcess();
        $this->makeDocument($proposal);

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'       => 'Nota',
                'recipients' => $this->recipients(),
            ]);

        $this->assertDatabaseHas('bank_contacts', [
            'bank_name'   => 'BPI',
            'email'       => 'gestor@bpi-teste.pt',
            'gestor_nome' => 'Gestor BPI',
        ]);
    }

    public function test_sending_with_no_retrievable_documents_fails_cleanly(): void
    {
        $proposal = $this->makeProcess(); // no documents at all

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'       => 'Nota',
                'recipients' => $this->recipients(),
            ])
            ->assertRedirect()
            ->assertSessionHasErrors('recipients');

        Mail::assertNothingSent();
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
            'document_ids' => [],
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

    /** Insert a documents_sent_to_bank log row — "this bank was contacted". */
    private function logBankSend(Proposal $proposal, string $bank, string $email): void
    {
        DB::table('proposal_email_logs')->insert([
            'proposal_id'     => $proposal->id,
            'email_type_key'  => 'documents_sent_to_bank',
            'recipient_email' => $email,
            'recipient_name'  => $bank,
            'subject'         => 'Processo de crédito — Documentação',
            'sent_at'         => now(),
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);
    }

    public function test_the_first_send_switches_on_the_daily_reminder(): void
    {
        $proposal = $this->makeProcess();
        $this->makeDocument($proposal);

        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'       => 'Documentação em anexo.',
                'recipients' => $this->recipients(),
            ]);

        $this->assertSame('09:00', $proposal->fresh()->banks_daily_reminder_time);
    }

    public function test_the_daily_reminder_goes_only_to_banks_without_a_reply_and_has_no_attachment(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill(['stage' => 'Simulação banco', 'banks_daily_reminder_time' => '09:00'])->save();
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
        $proposal->forceFill(['stage' => 'Simulação banco', 'banks_daily_reminder_time' => '09:00'])->save();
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
        $proposal->forceFill(['stage' => 'Simulação banco', 'banks_daily_reminder_time' => '09:00'])->save();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt');

        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('next monday')->setTime(8, 0));
        Mail::fake();

        $this->artisan('banks:send-daily-reminders')->assertSuccessful();

        Mail::assertNothingSent();
        $this->assertNull($proposal->fresh()->banks_daily_reminder_last_sent_on);

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_the_daily_reminder_stops_when_the_channel_is_closed(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill([
            'stage'                      => 'Simulação banco',
            'banks_daily_reminder_time'  => '09:00',
            'banks_responded_at'         => now(),
            'banks_responded_by'         => $this->creditManager->id,
        ])->save();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt');

        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('next monday')->setTime(9, 30));
        Mail::fake();

        $this->artisan('banks:send-daily-reminders')->assertSuccessful();

        Mail::assertNothingSent();

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_marking_the_last_contacted_bank_as_responded_closes_the_channel(): void
    {
        $proposal = $this->makeProcess();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt');
        $this->logBankSend($proposal, 'CGD', 'gestor@cgd-teste.pt');

        $pending = ScheduledBankSend::create([
            'proposal_id'  => $proposal->id,
            'note'         => 'Lembrete',
            'recipients'   => $this->recipients(),
            'document_ids' => [],
            'scheduled_at' => now()->addDay(),
            'status'       => 'pending',
            'created_by'   => $this->creditManager->id,
        ]);

        // First bank: channel stays open.
        $this->actingAs($this->creditManager)
            ->post(route('process.bank-responded', ['id' => $proposal->id]), [
                'bank_name' => 'BPI',
                'responded' => true,
            ]);
        $this->assertNull($proposal->fresh()->banks_responded_at);

        // Last bank: channel closes and pending schedules are cancelled.
        $this->actingAs($this->creditManager)
            ->post(route('process.bank-responded', ['id' => $proposal->id]), [
                'bank_name' => 'CGD',
                'responded' => true,
            ]);

        $this->assertNotNull($proposal->fresh()->banks_responded_at);
        $this->assertSame('cancelled', $pending->fresh()->status);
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

    public function test_the_daily_reminder_skips_weekends(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill(['stage' => 'Simulação banco', 'banks_daily_reminder_time' => '09:00'])->save();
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
        $proposal->forceFill(['stage' => 'Banco Selecionado', 'banks_daily_reminder_time' => '09:00'])->save();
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
        $proposal->forceFill([
            'stage'                     => 'Simulação banco',
            'banks_daily_reminder_time' => '09:00',
            'credit_manager_id'         => $this->creditManager->id,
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

    public function test_on_the_tenth_day_the_daily_reminder_switches_itself_off(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill([
            'stage'                     => 'Simulação banco',
            'banks_daily_reminder_time' => '09:00',
            'credit_manager_id'         => $this->creditManager->id,
        ])->save();
        $this->logBankSend($proposal, 'BPI', 'gestor@bpi-teste.pt');
        foreach (range(1, 9) as $daysAgo) {
            $this->logDailyReminder($proposal, 'BPI', \Illuminate\Support\Carbon::parse('next monday')->subDays($daysAgo)->setTime(9, 0));
        }

        \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('next monday')->setTime(9, 30));
        Mail::fake();

        $this->artisan('banks:send-daily-reminders')->assertSuccessful();

        Mail::assertSent(\App\Mail\BankRemindersEscalationMail::class, function ($mail) {
            return $mail->mode === 'stopped' && $mail->hasTo($this->creditManager->email);
        });
        $this->assertNull($proposal->fresh()->banks_daily_reminder_time);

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
}

<?php

namespace Tests\Feature;

use App\Mail\ProcessDocumentsToBanksMail;
use App\Models\AccountHolder;
use App\Models\BankContact;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalBankManager;
use App\Models\ProposalEmailLog;
use App\Models\ProposalStatus;
use App\Models\ScheduledBankSend;
use App\Models\User;
use App\Support\BankProcessCc;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1100 (Francisco, 28/08): um ou mais emails em CC por banco, POR PROCESSO.
 * O cadastro do banco mantém um email; o CC vive em
 * proposal_bank_managers.cc_emails e segue em todos os envios desse processo
 * para esse banco — documentos, envios agendados e lembretes automáticos — e
 * fica no histórico. Sem CC, só TO, como antes.
 */
class BankProcessCcTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\RolesSeeder::class);
        foreach (['CEO', 'CreditManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);

        $this->creditManager = User::factory()->create();
        $this->creditManager->assignRole('CreditManager');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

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
            'business_sector_id'       => 2,
            'proposal_status_id'       => $status->id,
            'creator_id'               => $this->creditManager->id,
            'stage'                    => 'Documentos Aprovados',
            'rgpd_consent_flow_exempt' => true,
            'priority'                 => 'media',
            'number'                   => 'TST-' . uniqid(),
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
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

    private function recipients(): array
    {
        return [[
            'bank_name'       => 'BPI',
            'email'           => 'gestor@bpi-teste.pt',
            'gestor_nome'     => 'Gestor BPI',
            'gestor_contacto' => '210000000',
        ]];
    }

    private function setCc(Proposal $proposal, string $bank, ?string $cc)
    {
        return $this->actingAs($this->creditManager)
            ->patch(route('process.update-bank-manager-cc', ['id' => $proposal->id]), ['bank_name' => $bank, 'cc' => $cc]);
    }

    private function lastBankLogContext(Proposal $proposal): array
    {
        $log = ProposalEmailLog::where('proposal_id', $proposal->id)->orderByDesc('id')->firstOrFail();

        return is_array($log->context) ? $log->context : (json_decode((string) $log->context, true) ?: []);
    }

    // -- The field ---------------------------------------------------------

    public function test_the_cc_is_saved_per_process_and_bank_split_and_deduplicated(): void
    {
        $proposal = $this->makeProcess();
        $other = $this->makeProcess();

        $this->setCc($proposal, 'BPI', "colega@bpi-teste.pt; agencia@bpi-teste.pt,\nColega@bpi-teste.pt")
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(
            ['colega@bpi-teste.pt', 'agencia@bpi-teste.pt'],
            ProposalBankManager::where('proposal_id', $proposal->id)->where('bank_name', 'BPI')->value('cc_emails')
        );
        $this->assertSame([], BankProcessCc::for($other->id, ['BPI']), 'outro processo não herda o CC');
        $this->assertSame([], BankProcessCc::for($proposal->id, ['CGD']), 'outro banco não herda o CC');
    }

    public function test_an_invalid_address_refuses_the_whole_cc_and_names_it(): void
    {
        $proposal = $this->makeProcess();
        $this->setCc($proposal, 'BPI', 'colega@bpi-teste.pt');

        $this->setCc($proposal, 'BPI', 'novo@bpi-teste.pt, isto-nao-e-email')
            ->assertSessionHasErrors(['cc' => 'Email inválido em CC: isto-nao-e-email.']);

        $this->assertSame(['colega@bpi-teste.pt'], BankProcessCc::for($proposal->id, ['BPI']));
    }

    public function test_clearing_the_cc_goes_back_to_to_only(): void
    {
        $proposal = $this->makeProcess();
        $this->setCc($proposal, 'BPI', 'colega@bpi-teste.pt');
        $this->setCc($proposal, 'BPI', '')->assertSessionHasNoErrors();

        $this->assertNull(ProposalBankManager::where('proposal_id', $proposal->id)->where('bank_name', 'BPI')->value('cc_emails'));
    }

    public function test_a_consultant_cannot_set_the_cc(): void
    {
        $proposal = $this->makeProcess();
        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');

        $this->actingAs($consultant)
            ->patch(route('process.update-bank-manager-cc', ['id' => $proposal->id]), ['bank_name' => 'BPI', 'cc' => 'x@bpi-teste.pt'])
            ->assertForbidden();
        $this->assertSame([], BankProcessCc::for($proposal->id, ['BPI']));
    }

    public function test_editing_or_clearing_the_manager_contact_keeps_the_cc(): void
    {
        $proposal = $this->makeProcess();
        $this->setCc($proposal, 'BPI', 'colega@bpi-teste.pt');

        $this->actingAs($this->creditManager)
            ->patch(route('process.update-bank-manager', ['id' => $proposal->id]), ['bank_name' => 'BPI', 'email' => 'outro@bpi-teste.pt']);
        $this->actingAs($this->creditManager)
            ->patch(route('process.update-bank-manager', ['id' => $proposal->id]), ['bank_name' => 'BPI', 'email' => null]);

        $this->assertSame(['colega@bpi-teste.pt'], BankProcessCc::for($proposal->id, ['BPI']));
    }

    // -- Every send to that bank ------------------------------------------

    public function test_sending_now_copies_the_cc_and_logs_it(): void
    {
        $proposal = $this->makeProcess();
        $this->setCc($proposal, 'BPI', 'colega@bpi-teste.pt, agencia@bpi-teste.pt');
        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Alguma novidade?',
                'recipients'   => $this->recipients(),
                'document_ids' => [],
            ])->assertSessionHas('success');

        Mail::assertSent(ProcessDocumentsToBanksMail::class, 1);
        Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($mail) => $mail->hasTo('gestor@bpi-teste.pt')
            && $mail->hasCc('colega@bpi-teste.pt')
            && $mail->hasCc('agencia@bpi-teste.pt'));
        $this->assertSame(['colega@bpi-teste.pt', 'agencia@bpi-teste.pt'], $this->lastBankLogContext($proposal)['cc']);
    }

    public function test_without_a_cc_the_send_is_to_only(): void
    {
        $proposal = $this->makeProcess();
        // Another bank's CC on the same process must not leak into this one.
        $this->setCc($proposal, 'CGD', 'colega@cgd-teste.pt');
        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Alguma novidade?',
                'recipients'   => $this->recipients(),
                'document_ids' => [],
            ])->assertSessionHas('success');

        Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($mail) => $mail->hasTo('gestor@bpi-teste.pt') && $mail->cc === []);
        $this->assertSame([], $this->lastBankLogContext($proposal)['cc']);
    }

    public function test_the_main_address_is_never_repeated_in_cc(): void
    {
        $proposal = $this->makeProcess();
        $this->setCc($proposal, 'BPI', 'GESTOR@bpi-teste.pt, colega@bpi-teste.pt');
        Mail::fake();

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note'         => 'Alguma novidade?',
                'recipients'   => $this->recipients(),
                'document_ids' => [],
            ]);

        Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($mail) => $mail->hasCc('colega@bpi-teste.pt')
            && count($mail->cc) === 1);
    }

    public function test_a_scheduled_send_copies_the_cc_set_when_it_fires(): void
    {
        $proposal = $this->makeProcess();
        ScheduledBankSend::create([
            'proposal_id'  => $proposal->id,
            'note'         => 'Lembrete vencido',
            'recipients'   => $this->recipients(),
            'document_ids' => [],
            'scheduled_at' => now()->subMinute(),
            'status'       => 'pending',
            'created_by'   => $this->creditManager->id,
        ]);
        // Added after scheduling: resolved at send time.
        $this->setCc($proposal, 'BPI', 'colega@bpi-teste.pt');
        Mail::fake();

        $this->artisan('banks:send-scheduled')->assertSuccessful();

        Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($mail) => $mail->hasTo('gestor@bpi-teste.pt')
            && $mail->hasCc('colega@bpi-teste.pt'));
        $this->assertSame(['colega@bpi-teste.pt'], $this->lastBankLogContext($proposal)['cc']);
    }

    public function test_the_daily_reminder_copies_the_cc_and_logs_it(): void
    {
        $proposal = $this->makeProcess();
        $proposal->forceFill([
            'stage'                        => 'Simulação banco',
            'banks_daily_reminder_time'    => '09:00',
            'banks_auto_reminders_enabled' => true,
            'banks_first_sent_at'          => Carbon::parse('2026-11-06 10:00'),
        ])->save();
        DB::table('proposal_email_logs')->insert([
            'proposal_id'     => $proposal->id,
            'email_type_key'  => 'documents_sent_to_bank',
            'recipient_email' => 'gestor@bpi-teste.pt',
            'recipient_name'  => 'BPI',
            'subject'         => 'Processo de crédito — Documentação',
            'sent_at'         => Carbon::parse('2026-11-06 10:00'),
            'created_at'      => Carbon::parse('2026-11-06 10:00'),
            'updated_at'      => Carbon::parse('2026-11-06 10:00'),
        ]);
        $this->setCc($proposal, 'BPI', 'colega@bpi-teste.pt');

        Carbon::setTestNow(Carbon::parse('2026-11-09 09:30'));
        Mail::fake();
        $this->artisan('banks:send-daily-reminders')->assertSuccessful();

        Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($mail) => $mail->isReminder
            && $mail->hasTo('gestor@bpi-teste.pt')
            && $mail->hasCc('colega@bpi-teste.pt'));
        $context = $this->lastBankLogContext($proposal);
        $this->assertTrue($context['daily_reminder']);
        $this->assertSame(['colega@bpi-teste.pt'], $context['cc']);
    }

    public function test_an_internal_copy_is_not_sent_again_to_an_address_already_in_cc(): void
    {
        // Admin → Definições de Email: copy the process's GC on bank emails.
        \App\Models\EmailNotificationType::where('key', 'documents_sent_to_bank')->firstOrFail()
            ->setting->update(['include_credit_manager' => true]);
        $this->creditManager->forceFill(['email' => 'gc@lf-teste.pt'])->save();
        $send = function (Proposal $proposal) {
            $proposal->forceFill(['credit_manager_id' => $this->creditManager->id])->save();
            Mail::fake();
            $this->actingAs($this->creditManager)
                ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                    'note'         => 'Alguma novidade?',
                    'recipients'   => $this->recipients(),
                    'document_ids' => [],
                ])->assertSessionHas('success');
        };

        // Control: without CC, the bank email plus the internal copy.
        $send($this->makeProcess());
        Mail::assertSent(ProcessDocumentsToBanksMail::class, 2);

        // With the GC already in the bank email's CC, no second copy.
        $proposal = $this->makeProcess();
        $this->setCc($proposal, 'BPI', 'GC@lf-teste.pt');
        $send($proposal);
        Mail::assertSent(ProcessDocumentsToBanksMail::class, 1);
        Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($mail) => $mail->hasTo('gestor@bpi-teste.pt')
            && $mail->hasCc('GC@lf-teste.pt'));
    }

    // -- A bank renamed between scheduling and sending (LF-1100) ------------

    private function renameInRegistry(BankContact $bank, string $newName): void
    {
        $this->actingAs($this->creditManager)
            ->patch(route('bancos-mutuantes.update', $bank), ['bank_name' => $newName, 'email' => $bank->email])
            ->assertRedirect(route('bancos-mutuantes.index'));
    }

    public function test_a_scheduled_send_keeps_the_cc_when_the_bank_is_renamed_before_it_fires(): void
    {
        $proposal = $this->makeProcess();
        $bank = BankContact::updateOrCreate(['bank_name' => 'BPI'], ['email' => 'gestor@bpi-teste.pt']);
        $this->setCc($proposal, 'BPI', 'colega@bpi-teste.pt');

        // Scheduled through the real route, as the GC does.
        $this->actingAs($this->creditManager)
            ->post(route('process.schedule-bank-send', ['id' => $proposal->id]), [
                'note'         => 'Documentos',
                'recipients'   => $this->recipients(),
                'scheduled_at' => now()->addHour()->toDateTimeString(),
            ])->assertSessionHasNoErrors();

        $this->renameInRegistry($bank, 'Banco BPI');

        Carbon::setTestNow(now()->addHours(2));
        Mail::fake();
        $this->artisan('banks:send-scheduled')->assertSuccessful();

        Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($mail) => $mail->hasTo('gestor@bpi-teste.pt')
            && $mail->hasCc('colega@bpi-teste.pt'));
        $this->assertSame(['colega@bpi-teste.pt'], $this->lastBankLogContext($proposal)['cc']);

        // O histórico tem de guardar a identificação fixa do banco.
        $log = ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', 'documents_sent_to_bank')
            ->latest('id')
            ->firstOrFail();

        $this->assertNotNull($log->bank_contact_id);
        $this->assertSame((int) $bank->id, (int) $log->bank_contact_id);

        // Preparar o processo para receber um lembrete no próximo dia útil.
        $proposal->forceFill([
            'stage' => 'Simulação banco',
            'banks_auto_reminders_enabled' => true,
            'banks_daily_reminder_time' => '09:00',
            'banks_first_sent_at' => $log->sent_at,
            'banks_daily_reminder_last_sent_on' => null,
            'banks_reminder_interval_business_days' => 1,
        ])->save();

        Carbon::setTestNow(now()->addWeekday()->setTime(10, 0));

        // Limpar os emails simulados para verificar apenas o lembrete.
        Mail::fake();
        $this->artisan('banks:send-daily-reminders')->assertSuccessful();

        Mail::assertSent(
            ProcessDocumentsToBanksMail::class,
            fn ($mail) => $mail->isReminder
                && $mail->hasTo('gestor@bpi-teste.pt')
                && $mail->hasCc('colega@bpi-teste.pt')
        );

        $this->assertSame(
            ['colega@bpi-teste.pt'],
            $this->lastBankLogContext($proposal)['cc']
        );
    }

    public function test_a_send_scheduled_before_this_fix_is_backfilled_with_the_bank_id(): void
    {
        $proposal = $this->makeProcess();
        $bank = BankContact::updateOrCreate(['bank_name' => 'BPI'], ['email' => 'gestor@bpi-teste.pt']);
        $send = ScheduledBankSend::create([
            'proposal_id'  => $proposal->id,
            'note'         => 'Antigo',
            'recipients'   => $this->recipients(),
            'document_ids' => [],
            'scheduled_at' => now()->addHour(),
            'status'       => 'pending',
            'created_by'   => $this->creditManager->id,
        ]);
        $this->assertArrayNotHasKey('bank_contact_id', $send->fresh()->recipients[0]);

        (require base_path('database/migrations/2026_11_02_100000_backfill_bank_contact_id_in_pending_scheduled_bank_sends.php'))->up();

        $this->assertSame($bank->id, $send->fresh()->recipients[0]['bank_contact_id']);
    }

    public function test_the_cc_lookup_by_bank_id_survives_a_rename_the_reminder_path(): void
    {
        $proposal = $this->makeProcess();
        $bank = BankContact::updateOrCreate(['bank_name' => 'BPI'], ['email' => 'gestor@bpi-teste.pt']);
        $this->setCc($proposal, 'BPI', 'colega@bpi-teste.pt');
        $this->renameInRegistry($bank, 'Banco BPI');

        $this->assertSame(
            ['colega@bpi-teste.pt'],
            BankProcessCc::for($proposal->id, ['BPI'], 'gestor@bpi-teste.pt', $bank->id)
        );
        // Without the id the old name finds nothing: this is what the id fixes.
        $this->assertSame([], BankProcessCc::for($proposal->id, ['BPI'], 'gestor@bpi-teste.pt'));
    }

    public function test_a_known_bank_id_does_not_copy_another_bank_reusing_its_old_name(): void
    {
        $proposal = $this->makeProcess();
        $bank = BankContact::updateOrCreate(['bank_name' => 'BPI'], ['email' => 'gestor@bpi-teste.pt']);
        $this->setCc($proposal, 'BPI', 'colega@bpi-teste.pt');
        $this->renameInRegistry($bank, 'Banco BPI');
        $this->setCc($proposal, 'Banco BPI', '')->assertSessionHasNoErrors();

        BankContact::create(['bank_name' => 'BPI', 'email' => 'outro@banco-teste.pt']);
        $this->setCc($proposal, 'BPI', 'colega@outro-banco-teste.pt')->assertSessionHasNoErrors();

        $this->assertSame(
            [],
            BankProcessCc::for($proposal->id, ['BPI'], 'gestor@bpi-teste.pt', $bank->id)
        );
    }

}

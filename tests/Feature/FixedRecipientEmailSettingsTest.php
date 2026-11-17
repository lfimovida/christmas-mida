<?php

namespace Tests\Feature;

use App\Mail\ClientReportMail;
use App\Mail\ProcessDocumentsToBanksMail;
use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Notifications\SetPasswordNotification;
use App\Services\UserPasswordService;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100188 — cinco tipos de email mostravam, em Administração → Definições de
 * Email, destinatários que o envio nunca lia (verificava só o interruptor e
 * fazia Mail::send directo).
 *
 * Contrato fixado aqui:
 *  - o destinatário principal destes tipos é fixo e escolhido pelo envio (o
 *    banco, o cliente, o próprio utilizador) e a página di-lo;
 *  - nos tipos que admitem cópias, quem a página configura recebe cópia — e
 *    só quem ela configura (por omissão, ninguém nos emails aos bancos);
 *  - o email de definir password nunca tem cópias (link pessoal): a página
 *    não as oferece e as rotas não as gravam;
 *  - o seeder não semeia recipient_type que o serviço não lê, e a migração
 *    deixa cada linha existente com o que o envio já fazia.
 */
class FixedRecipientEmailSettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $creditManager;

    private User $ceo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        foreach (['CEO', 'CreditManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(EmailNotificationTypesSeeder::class);

        $this->creditManager = User::factory()->create(['email' => 'gc@lf-teste.pt']);
        $this->creditManager->assignRole('CreditManager');
        $this->ceo = User::factory()->create(['email' => 'ceo@lf-teste.pt']);
        $this->ceo->assignRole('CEO');
    }

    private function setting(string $key): EmailNotificationSetting
    {
        return EmailNotificationType::where('key', $key)->firstOrFail()->setting;
    }

    private function makeProcess(): Proposal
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

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id' => $this->creditManager->id,
            'stage' => 'Documentos Aprovados',
            'rgpd_consent_flow_exempt' => true,
            'priority' => 'media',
            'number' => 'TST-' . uniqid(),
        ]);

        $details = FundingProposal::create([
            'proposal_id' => $proposal->id,
            'financing_type' => 'Nova Aquisição',
            'requested_capital' => 100000,
        ]);

        \App\Models\FundingSimulationMap::create([
            'proposal_id' => $proposal->id, 'scenario_index' => 0, 'scenario_name' => 'Cenário 1',
            'bank_name' => 'CGD', 'prestacao' => '750,00€', 'duracao' => '30',
            'seguro_vida' => '40,00€', 'multirriscos' => '20,00€',
        ]);

        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name' => 'João Silva',
            'email' => 'joao@teste.pt',
            'phone_number' => '912345678',
            'first_holder' => true,
        ])->save();

        return $proposal->fresh();
    }

    private function makeDocument(Proposal $proposal): Document
    {
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $req = FundingRequiredDocument::where('financing_type', 'Nova Aquisição')
            ->where('title', 'Recibos de vencimento')->firstOrFail();

        $proposal->loadProposalDetails();
        $holder = $proposal->proposalDetails->accountHolders()->first();
        $path = 'proposals/' . $proposal->id . '/' . uniqid() . '.pdf';

        $document = Document::create([
            'proposal_id' => $proposal->id,
            'account_holder_id' => $holder->id,
            'funding_required_document_id' => $req->id,
            'name' => 'ficheiro.pdf',
            'path' => $path,
            'submitted_at' => now(),
        ]);
        Storage::disk('private')->put($path, '%PDF-1.4 ' . $document->id);

        return $document;
    }

    private function sendToBpi(Proposal $proposal): void
    {
        $document = $this->makeDocument($proposal);

        $this->actingAs($this->creditManager)
            ->post(route('process.send-documents-to-banks', ['id' => $proposal->id]), [
                'note' => 'Segue a documentação do processo.',
                'recipients' => [[
                    'bank_name' => 'BPI',
                    'email' => 'gestor@bpi-teste.pt',
                    'gestor_nome' => 'Gestor BPI',
                    'gestor_contacto' => '210000000',
                ]],
                'document_ids' => [$document->id],
            ])
            ->assertRedirect()
            ->assertSessionHas('success');
    }

    /** @return array<string, array<string, mixed>> the page's row per type key */
    private function pageTypes(): array
    {
        $props = $this->actingAs($this->ceo)
            ->get(route('admin.email-settings.index'))
            ->assertOk()
            ->viewData('page')['props'];

        return collect($props['notificationTypes'])->keyBy('key')->all();
    }

    // -- Seeder ---------------------------------------------------------------

    public function test_the_seeder_writes_no_recipient_type_the_service_does_not_read(): void
    {
        $types = EmailNotificationSetting::pluck('recipient_type')->unique()->values()->all();

        $this->assertSame([], array_values(array_diff($types, ['roles', 'emails', 'user_related', 'mixed'])));
        foreach (['user_set_password', 'trainee_set_password', 'quiz_available', 'trainee_registered', 'schedule_created'] as $key) {
            $setting = $this->setting($key);
            $this->assertSame(['user_related', 'form_email'], [$setting->recipient_type, $setting->user_related_field], $key);
        }
    }

    // -- user_set_password / trainee_set_password ----------------------------

    public static function passwordTypes(): array
    {
        return [
            'user_set_password' => ['user_set_password', false],
            'trainee_set_password' => ['trainee_set_password', true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('passwordTypes')]
    public function test_the_set_password_email_goes_only_to_the_user_whatever_the_row_says(string $key, bool $academy): void
    {
        // Uma linha escrita por fora da página, com cópias: nunca são lidas.
        DB::table('email_notification_settings')->where('id', $this->setting($key)->id)->update([
            'recipient_type' => 'mixed',
            'recipient_roles' => json_encode(['CEO']),
            'recipient_emails' => json_encode(['copia@lf-teste.pt']),
        ]);
        $user = User::factory()->create(['email' => 'novo@lf-teste.pt']);

        Notification::fake();
        $this->assertTrue(UserPasswordService::sendSetPasswordEmail($user, $academy));

        Notification::assertSentTo($user, SetPasswordNotification::class);
        Notification::assertCount(1);

        $row = $this->pageTypes()[$key];
        $this->assertNotEmpty($row['fixed_primary_recipient']);
        $this->assertFalse($row['allows_copies']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('passwordTypes')]
    public function test_the_routes_never_store_copies_on_a_set_password_type(string $key, bool $academy): void
    {
        $type = EmailNotificationType::where('key', $key)->firstOrFail();

        $this->actingAs($this->ceo)->put(route('admin.email-settings.update', $type->id), [
            'is_enabled' => true,
            'recipient_type' => 'roles',
            'recipient_roles' => ['CEO'],
            'recipient_emails' => ['copia@lf-teste.pt'],
        ])->assertSessionHasNoErrors();

        $setting = $this->setting($key);
        $this->assertSame('user_related', $setting->recipient_type);
        $this->assertSame('form_email', $setting->user_related_field);
        $this->assertEmpty($setting->recipient_roles);
        $this->assertEmpty($setting->recipient_emails);

        $this->actingAs($this->ceo)->post(route('admin.email-settings.bulk-update'), [
            'settings' => [[
                'id' => $type->id,
                'is_enabled' => true,
                'recipient_type' => 'emails',
                'recipient_emails' => ['copia@lf-teste.pt'],
            ]],
        ])->assertSessionHasNoErrors();

        $this->assertSame('user_related', $this->setting($key)->recipient_type);
        $this->assertEmpty($this->setting($key)->recipient_emails);
    }

    public function test_the_routes_never_store_a_push_switch_on_a_fixed_recipient_type(): void
    {
        // The direct sends never go through BaseNotification, so a push
        // switch on these types would be saved and never fire.
        foreach (array_keys(EmailNotificationType::FIXED_PRIMARY_RECIPIENT_KEYS) as $key) {
            $type = EmailNotificationType::where('key', $key)->firstOrFail();

            $this->actingAs($this->ceo)->put(route('admin.email-settings.update', $type->id), [
                'is_enabled' => true,
                'recipient_type' => 'emails',
                'recipient_emails' => [],
                'push_enabled' => true,
            ])->assertSessionHasNoErrors();
            $this->assertFalse((bool) $this->setting($key)->push_enabled, "update: {$key}");

            $this->actingAs($this->ceo)->post(route('admin.email-settings.bulk-update'), [
                'settings' => [[
                    'id' => $type->id,
                    'is_enabled' => true,
                    'recipient_type' => 'emails',
                    'recipient_emails' => [],
                    'push_enabled' => true,
                ]],
            ])->assertSessionHasNoErrors();
            $this->assertFalse((bool) $this->setting($key)->push_enabled, "bulk-update: {$key}");
        }

        // A type with a configurable recipient still keeps its push switch.
        $other = EmailNotificationType::where('key', 'process_note_added')->firstOrFail();
        $this->actingAs($this->ceo)->put(route('admin.email-settings.update', $other->id), [
            'is_enabled' => true,
            'recipient_type' => 'roles',
            'recipient_roles' => ['CEO'],
            'push_enabled' => true,
        ])->assertSessionHasNoErrors();
        $this->assertTrue((bool) $this->setting('process_note_added')->push_enabled);
    }

    // -- documents_sent_to_bank ----------------------------------------------

    public function test_by_default_the_bank_documents_email_goes_only_to_the_bank(): void
    {
        $proposal = $this->makeProcess();
        Mail::fake();

        $this->sendToBpi($proposal);

        Mail::assertSent(ProcessDocumentsToBanksMail::class, 1);
        Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($mail) => $mail->hasTo('gestor@bpi-teste.pt'));

        $row = $this->pageTypes()['documents_sent_to_bank'];
        $this->assertNotEmpty($row['fixed_primary_recipient']);
        $this->assertTrue($row['allows_copies']);
        $this->assertSame('emails', $row['setting']['recipient_type']);
        $this->assertSame([], $row['setting']['recipient_emails']);
    }

    public function test_the_copies_configured_for_the_bank_documents_email_are_sent(): void
    {
        $this->setting('documents_sent_to_bank')->update([
            'recipient_type' => 'mixed',
            'recipient_roles' => ['CEO'],
            'recipient_emails' => ['copia@lf-teste.pt'],
            'user_related_field' => null,
        ]);
        $proposal = $this->makeProcess();
        Mail::fake();

        $this->sendToBpi($proposal);

        Mail::assertSent(ProcessDocumentsToBanksMail::class, 3);
        foreach (['ceo@lf-teste.pt', 'copia@lf-teste.pt'] as $copy) {
            Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($mail) => $mail->hasTo($copy)
                && ! $mail->hasTo('gestor@bpi-teste.pt')
                && $mail->outgoingMessageId === null
                && $mail->bankName === 'BPI');
        }
        Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($mail) => $mail->hasTo('gestor@bpi-teste.pt')
            && $mail->outgoingMessageId !== null);

        // O histórico do processo continua a dizer que só o banco foi contactado.
        $this->assertSame(1, DB::table('proposal_email_logs')->where('proposal_id', $proposal->id)
            ->where('email_type_key', 'documents_sent_to_bank')->count());
    }

    // -- bank_daily_reminder -------------------------------------------------

    private function armReminder(Proposal $proposal): void
    {
        $proposal->forceFill([
            'stage' => 'Simulação banco',
            'banks_daily_reminder_time' => '09:00',
            'banks_auto_reminders_enabled' => true,
            'banks_first_sent_at' => Carbon::parse('next monday')->subDays(3),
        ])->save();
        $sentAt = Carbon::parse('next monday')->subDays(3);
        DB::table('proposal_email_logs')->insert([
            'proposal_id' => $proposal->id,
            'email_type_key' => 'documents_sent_to_bank',
            'recipient_email' => 'gestor@bpi-teste.pt',
            'recipient_name' => 'BPI',
            'subject' => 'Processo de crédito — Documentação',
            'sent_at' => $sentAt,
            'created_at' => $sentAt,
            'updated_at' => $sentAt,
        ]);
    }

    public function test_the_daily_reminder_goes_only_to_the_bank_by_default(): void
    {
        $proposal = $this->makeProcess();
        $this->armReminder($proposal);
        Carbon::setTestNow(Carbon::parse('next monday')->setTime(9, 30));

        try {
            Mail::fake();
            $this->artisan('banks:send-daily-reminders')->assertSuccessful();

            Mail::assertSent(ProcessDocumentsToBanksMail::class, 1);
            Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($mail) => $mail->hasTo('gestor@bpi-teste.pt') && $mail->isReminder);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_the_daily_reminder_copies_whoever_the_page_configures(): void
    {
        $this->setting('bank_daily_reminder')->update(['include_credit_manager' => true]);
        $proposal = $this->makeProcess();
        $proposal->forceFill(['credit_manager_id' => $this->creditManager->id])->save();
        $this->armReminder($proposal);
        Carbon::setTestNow(Carbon::parse('next monday')->setTime(9, 30));

        try {
            Mail::fake();
            $this->artisan('banks:send-daily-reminders')->assertSuccessful();

            Mail::assertSent(ProcessDocumentsToBanksMail::class, 2);
            Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($mail) => $mail->hasTo('gestor@bpi-teste.pt')
                && $mail->outgoingMessageId !== null);
            Mail::assertSent(ProcessDocumentsToBanksMail::class, fn ($mail) => $mail->hasTo('gc@lf-teste.pt')
                && $mail->isReminder
                && $mail->outgoingMessageId === null);
        } finally {
            Carbon::setTestNow();
        }
    }

    // -- ordem: histórico antes das cópias -----------------------------------

    /**
     * Regista, no instante em que cada cópia sai, quantas linhas do tipo
     * $typeKey o histórico do processo já tem. Uma cópia que fique pendurada
     * até ao limite de tempo do PHP mata o pedido ali mesmo; se o registo do
     * banco ainda não estivesse escrito, o envio ao banco ficava sem rasto.
     * Corre no mailer "array" (sem Mail::fake) para o MessageSending disparar.
     *
     * @return \ArrayObject<int, int> linhas no histórico, por cópia enviada
     */
    private function logRowsSeenByEachCopy(Proposal $proposal, string $copyTo, string $typeKey): \ArrayObject
    {
        $seen = new \ArrayObject();
        Event::listen(MessageSending::class, function (MessageSending $event) use ($proposal, $copyTo, $typeKey, $seen) {
            $to = array_map(fn ($a) => $a->getAddress(), $event->message->getTo());
            if (in_array($copyTo, $to, true)) {
                $seen[] = DB::table('proposal_email_logs')->where('proposal_id', $proposal->id)
                    ->where('email_type_key', $typeKey)->count();
            }
        });

        return $seen;
    }

    public function test_the_bank_documents_email_is_in_the_history_before_any_copy_leaves(): void
    {
        $this->setting('documents_sent_to_bank')->update([
            'recipient_type' => 'emails',
            'recipient_emails' => ['copia@lf-teste.pt'],
            'user_related_field' => null,
        ]);
        $proposal = $this->makeProcess();
        $seen = $this->logRowsSeenByEachCopy($proposal, 'copia@lf-teste.pt', 'documents_sent_to_bank');

        $this->sendToBpi($proposal);

        $this->assertSame([1], $seen->getArrayCopy());
    }

    public function test_the_daily_reminder_is_in_the_history_before_any_copy_leaves(): void
    {
        $this->setting('bank_daily_reminder')->update(['include_credit_manager' => true]);
        $proposal = $this->makeProcess();
        $proposal->forceFill(['credit_manager_id' => $this->creditManager->id])->save();
        $this->armReminder($proposal);
        // armReminder() já deixou a linha do envio original: o lembrete é a segunda.
        $seen = $this->logRowsSeenByEachCopy($proposal, 'gc@lf-teste.pt', 'documents_sent_to_bank');
        Carbon::setTestNow(Carbon::parse('next monday')->setTime(9, 30));

        try {
            $this->artisan('banks:send-daily-reminders')->assertSuccessful();
        } finally {
            Carbon::setTestNow();
        }

        $this->assertSame([2], $seen->getArrayCopy());
    }

    // -- cópias sem anexos (André, 23/10) ------------------------------------

    /**
     * O que cada destinatário recebeu de facto (mailer "array", sem
     * Mail::fake): o ZIP é apagado no fim do envio, por isso os anexos só se
     * veem no momento em que a mensagem sai.
     *
     * @return \ArrayObject<string, array{attachments: int, html: string}>
     */
    private function messagesByRecipient(): \ArrayObject
    {
        $seen = new \ArrayObject();
        Event::listen(MessageSending::class, function (MessageSending $event) use ($seen) {
            foreach ($event->message->getTo() as $to) {
                $seen[$to->getAddress()] = [
                    'attachments' => count($event->message->getAttachments()),
                    'html' => (string) $event->message->getHtmlBody(),
                ];
            }
        });

        return $seen;
    }

    public function test_the_internal_copy_of_the_bank_documents_email_carries_no_attachments(): void
    {
        $this->setting('documents_sent_to_bank')->update([
            'recipient_type' => 'emails',
            'recipient_emails' => ['copia@lf-teste.pt'],
            'user_related_field' => null,
        ]);
        $proposal = $this->makeProcess();
        $seen = $this->messagesByRecipient();

        $this->sendToBpi($proposal);

        // O banco continua a receber os documentos em anexo, como antes.
        $this->assertGreaterThan(0, $seen['gestor@bpi-teste.pt']['attachments']);
        $this->assertStringContainsString('Em anexo:', $seen['gestor@bpi-teste.pt']['html']);
        $this->assertStringNotContainsString('Cópia interna', $seen['gestor@bpi-teste.pt']['html']);

        // A cópia interna não leva nada e diz onde estão os documentos.
        $this->assertSame(0, $seen['copia@lf-teste.pt']['attachments']);
        $this->assertStringContainsString('Cópia interna', $seen['copia@lf-teste.pt']['html']);
        $this->assertStringContainsString('Os documentos foram enviados ao banco e podem ser consultados no processo', $seen['copia@lf-teste.pt']['html']);
        $this->assertStringNotContainsString('Em anexo:', $seen['copia@lf-teste.pt']['html']);
    }

    public function test_the_internal_copy_does_not_ask_the_team_for_the_simulation_or_to_keep_the_subject(): void
    {
        $this->setting('documents_sent_to_bank')->update([
            'recipient_type' => 'emails',
            'recipient_emails' => ['copia@lf-teste.pt'],
            'user_related_field' => null,
        ]);
        $proposal = $this->makeProcess();
        $seen = $this->messagesByRecipient();

        // First send to this bank: the bank's email carries the simulation
        // request and the keep-the-subject notice.
        $this->sendToBpi($proposal);

        $bank = $seen['gestor@bpi-teste.pt']['html'];
        $this->assertStringContainsString('Enviamos em anexo a documentação', $bank);
        $this->assertStringContainsString('sem alterar o assunto', $bank);

        $copy = $seen['copia@lf-teste.pt']['html'];
        $this->assertStringNotContainsString('Enviamos em anexo a documentação', $copy);
        $this->assertStringNotContainsString('enviar-nos a vossa simulação', $copy);
        $this->assertStringNotContainsString('sem alterar o assunto', $copy);
        $this->assertStringContainsString('Segue a documentação do processo.', $copy);
    }

    public function test_the_internal_copy_of_the_daily_reminder_carries_no_attachments(): void
    {
        $this->setting('bank_daily_reminder')->update(['include_credit_manager' => true]);
        $proposal = $this->makeProcess();
        $proposal->forceFill(['credit_manager_id' => $this->creditManager->id])->save();
        $this->armReminder($proposal);
        $seen = $this->messagesByRecipient();
        Carbon::setTestNow(Carbon::parse('next monday')->setTime(9, 30));

        try {
            $this->artisan('banks:send-daily-reminders')->assertSuccessful();
        } finally {
            Carbon::setTestNow();
        }

        $this->assertStringNotContainsString('Cópia interna', $seen['gestor@bpi-teste.pt']['html']);
        $this->assertStringContainsString('sem alterar o assunto', $seen['gestor@bpi-teste.pt']['html']);
        $this->assertStringNotContainsString('sem alterar o assunto', $seen['gc@lf-teste.pt']['html']);
        $this->assertSame(0, $seen['gc@lf-teste.pt']['attachments']);
        $this->assertStringContainsString('Os documentos foram enviados ao banco e podem ser consultados no processo', $seen['gc@lf-teste.pt']['html']);
    }

    // -- client_report_sent ---------------------------------------------------

    private function sendReport(Proposal $proposal): void
    {
        $this->actingAs($this->creditManager)
            ->post(route('process.client-report.save', ['id' => $proposal->id]), [
                'body' => 'Relatório de teste com as propostas dos bancos.',
                'action' => 'send',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
    }

    public function test_the_client_report_does_not_copy_the_consultant_when_the_page_hides_the_field(): void
    {
        // «Por Funções» sem funções: a página esconde o campo do utilizador
        // relacionado; o valor antigo lá gravado já não junta uma cópia.
        $this->setting('client_report_sent')->update([
            'recipient_type' => 'roles',
            'recipient_roles' => [],
            'recipient_emails' => [],
            'user_related_field' => 'creator_id',
            'include_supervisor' => false,
        ]);
        $proposal = $this->makeProcess();
        Mail::fake();

        $this->sendReport($proposal);

        Mail::assertSent(ClientReportMail::class, 1);
        Mail::assertSent(ClientReportMail::class, fn ($mail) => $mail->hasTo('joao@teste.pt') && $mail->audience === 'client');
        $this->assertSame('O cliente (1.º titular do processo)', $this->pageTypes()['client_report_sent']['fixed_primary_recipient']);
    }

    // LF-1526 (André 05/11): o relatório leva os dados da FINE; o consultor
    // só recebe cópia com a opção «Enviar cópia ao consultor responsável»
    // (include_assigned neste tipo), desligada por omissão.

    private function ceoAndConsultantProcess(): Proposal
    {
        $consultant = User::factory()->create(['email' => 'consultor@lf-teste.pt']);
        $consultant->assignRole('Consultant');
        $proposal = $this->makeProcess();
        $proposal->forceFill(['creator_id' => $consultant->id])->save();

        return $proposal->fresh();
    }

    private function reportRecipients(): array
    {
        $to = [];
        Mail::assertSent(ClientReportMail::class, function ($mail) use (&$to) {
            foreach ($mail->to as $r) {
                $to[$r['address']] = $mail->audience;
            }

            return true;
        });
        ksort($to);

        return $to;
    }

    public function test_by_default_the_client_report_reaches_the_client_and_the_ceo_but_not_the_consultant(): void
    {
        $proposal = $this->ceoAndConsultantProcess();
        Mail::fake();

        $this->sendReport($proposal);

        $this->assertSame(
            ['ceo@lf-teste.pt' => 'internal', 'joao@teste.pt' => 'client'],
            $this->reportRecipients()
        );
    }

    public function test_the_client_report_copies_the_consultant_when_the_option_is_on(): void
    {
        $this->setting('client_report_sent')->update(['include_assigned' => true]);
        $proposal = $this->ceoAndConsultantProcess();
        Mail::fake();

        $this->sendReport($proposal);

        $this->assertSame(
            ['ceo@lf-teste.pt' => 'internal', 'consultor@lf-teste.pt' => 'internal', 'joao@teste.pt' => 'client'],
            $this->reportRecipients()
        );
    }

    public function test_with_the_option_on_the_assigned_consultant_gets_the_copy_not_the_creator(): void
    {
        $this->setting('client_report_sent')->update(['include_assigned' => true]);
        $proposal = $this->ceoAndConsultantProcess();
        $assigned = User::factory()->create(['email' => 'atribuido@lf-teste.pt']);
        $assigned->assignRole('Consultant');
        $proposal->forceFill(['assigned_id' => $assigned->id])->save();
        Mail::fake();

        $this->sendReport($proposal->fresh());

        $this->assertSame(
            ['atribuido@lf-teste.pt' => 'internal', 'ceo@lf-teste.pt' => 'internal', 'joao@teste.pt' => 'client'],
            $this->reportRecipients()
        );
    }

    public function test_a_related_user_field_left_on_the_row_no_longer_copies_the_consultant(): void
    {
        // O que a produção tem desde o LF-100188: «Misto» + creator_id.
        $this->setting('client_report_sent')->update([
            'recipient_type' => 'mixed',
            'recipient_roles' => ['CEO'],
            'user_related_field' => 'creator_id',
            'include_assigned' => false,
        ]);
        $proposal = $this->ceoAndConsultantProcess();
        Mail::fake();

        $this->sendReport($proposal);

        $this->assertSame(
            ['ceo@lf-teste.pt' => 'internal', 'joao@teste.pt' => 'client'],
            $this->reportRecipients()
        );
    }

    public function test_the_migration_turns_the_consultant_copy_off_and_keeps_the_other_copies(): void
    {
        $id = $this->setting('client_report_sent')->id;
        DB::table('email_notification_settings')->where('id', $id)->update([
            'recipient_type' => 'mixed', 'recipient_roles' => json_encode(['CEO']),
            'recipient_emails' => json_encode(['direcao@lf-teste.pt']), 'user_related_field' => 'creator_id',
            'include_supervisor' => true, 'include_assigned' => true,
        ]);
        $other = $this->setting('funding_rgpd_signed');
        $otherBefore = $other->only(['recipient_type', 'user_related_field', 'include_assigned']);

        $migration = require base_path('database/migrations/2026_11_11_120000_client_report_consultant_copy_off.php');
        $migration->up();
        $after = $this->setting('client_report_sent')->toArray();
        $migration->up();
        $this->assertEquals(
            array_diff_key($after, ['updated_at' => 1]),
            array_diff_key($this->setting('client_report_sent')->toArray(), ['updated_at' => 1])
        );

        $s = $this->setting('client_report_sent');
        $this->assertSame('mixed', $s->recipient_type);
        $this->assertSame(['CEO'], $s->recipient_roles);
        $this->assertSame(['direcao@lf-teste.pt'], $s->recipient_emails);
        $this->assertNull($s->user_related_field);
        $this->assertFalse((bool) $s->include_assigned);
        $this->assertTrue((bool) $s->include_supervisor);
        $this->assertTrue((bool) $s->is_enabled);
        $this->assertSame($otherBefore, $this->setting('funding_rgpd_signed')->only(['recipient_type', 'user_related_field', 'include_assigned']));
    }

    public function test_the_routes_store_the_consultant_option_and_never_the_related_user_field(): void
    {
        $type = EmailNotificationType::where('key', 'client_report_sent')->firstOrFail();

        $this->actingAs($this->ceo)->put(route('admin.email-settings.update', $type->id), [
            'is_enabled' => true,
            'recipient_type' => 'user_related',
            'recipient_roles' => ['CEO'],
            'user_related_field' => 'creator_id',
            'include_assigned' => true,
        ])->assertSessionHasNoErrors();
        $s = $this->setting('client_report_sent');
        $this->assertSame(['emails', null, true], [$s->recipient_type, $s->user_related_field, (bool) $s->include_assigned]);

        $this->actingAs($this->ceo)->post(route('admin.email-settings.bulk-update'), [
            'settings' => [[
                'id' => $type->id,
                'is_enabled' => true,
                'recipient_type' => 'mixed',
                'recipient_roles' => ['CEO'],
                'recipient_emails' => [],
                'user_related_field' => 'creator_id',
                'include_assigned' => false,
            ]],
        ])->assertSessionHasNoErrors();
        $s = $this->setting('client_report_sent');
        $this->assertSame(['mixed', null, false], [$s->recipient_type, $s->user_related_field, (bool) $s->include_assigned]);
    }

    public function test_the_migration_turns_a_consultant_only_row_into_no_copies(): void
    {
        $id = $this->setting('client_report_sent')->id;
        DB::table('email_notification_settings')->where('id', $id)->update([
            'recipient_type' => 'user_related', 'recipient_roles' => json_encode(['CEO']),
            'recipient_emails' => json_encode(['ignorado@lf-teste.pt']), 'user_related_field' => 'creator_id',
        ]);

        (require base_path('database/migrations/2026_11_11_120000_client_report_consultant_copy_off.php'))->up();

        // «Por Utilizador Relacionado» lia só o consultor: sem ele, ninguém
        // (as funções e os emails que esse tipo ignorava não nascem).
        $s = $this->setting('client_report_sent');
        $this->assertSame('emails', $s->recipient_type);
        $this->assertEmpty($s->recipient_roles);
        $this->assertEmpty($s->recipient_emails);
        $this->assertNull($s->user_related_field);
    }

    // -- Migração --------------------------------------------------------------

    public function test_the_migration_keeps_what_each_row_effectively_did_and_is_idempotent(): void
    {
        $id = fn (string $key) => $this->setting($key)->id;
        DB::table('email_notification_settings')->where('id', $id('documents_sent_to_bank'))->update([
            'recipient_type' => 'roles', 'recipient_roles' => json_encode(['CEO']), 'include_supervisor' => true,
        ]);
        DB::table('email_notification_settings')->where('id', $id('bank_daily_reminder'))->update([
            'recipient_type' => 'user_related', 'user_related_field' => 'form_email', 'recipient_emails' => null,
        ]);
        DB::table('email_notification_settings')->where('id', $id('user_set_password'))->update([
            'recipient_type' => 'form_email', 'user_related_field' => null, 'recipient_roles' => json_encode(['CEO']),
        ]);
        DB::table('email_notification_settings')->where('id', $id('client_report_sent'))->update([
            'recipient_type' => 'roles', 'recipient_roles' => json_encode(['CEO']),
            'recipient_emails' => json_encode(['ignorado@lf-teste.pt']), 'user_related_field' => 'creator_id',
        ]);

        $migration = require base_path('database/migrations/2026_10_22_120000_align_fixed_recipient_email_settings.php');
        $migration->up();
        $after = EmailNotificationSetting::orderBy('id')->get()->toArray();
        $migration->up();
        $this->assertEquals(
            array_map(fn ($r) => array_diff_key($r, ['updated_at' => 1]), $after),
            array_map(fn ($r) => array_diff_key($r, ['updated_at' => 1]), EmailNotificationSetting::orderBy('id')->get()->toArray())
        );

        foreach (['documents_sent_to_bank', 'bank_daily_reminder'] as $key) {
            $s = $this->setting($key);
            $this->assertSame('emails', $s->recipient_type, $key);
            $this->assertEmpty($s->recipient_emails, $key);
            $this->assertFalse((bool) $s->include_supervisor, $key);
        }
        $s = $this->setting('user_set_password');
        $this->assertSame(['user_related', 'form_email'], [$s->recipient_type, $s->user_related_field]);
        $this->assertEmpty($s->recipient_roles);

        // «Por Funções» + consultor gravado = «Misto» com as mesmas funções e
        // o mesmo campo; os emails, que «Por Funções» ignorava, não nascem.
        $s = $this->setting('client_report_sent');
        $this->assertSame('mixed', $s->recipient_type);
        $this->assertSame(['CEO'], $s->recipient_roles);
        $this->assertEmpty($s->recipient_emails);
        $this->assertSame('creator_id', $s->user_related_field);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\FundingRequiredDocument;
use App\Models\ProcessEmail;
use App\Models\ProcessEmailAttachment;
use App\Models\ProcessEmailSummary;
use App\Models\UserMailbox;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\ProcessEmail\MailboxPoller;
use App\Services\ProcessEmail\SmtpMailerFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Support\FakeSmtpMailerFactory;
use Tests\TestCase;

/**
 * LF-100372 + LF-100393 — as rotas: ligar a caixa (credencial cifrada, nunca
 * devolvida), quem vê o fio de que processo, responder (cabeçalhos do fio,
 * token, sem injeção), anexos e «Guardar como documento», e o resumo por IA.
 */
class ProcessEmailHttpTest extends TestCase
{
    use MakesProcessEmailFixtures;
    use RefreshDatabase;

    private FakeSmtpMailerFactory $smtp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        Storage::fake('private');
        $this->smtp = new FakeSmtpMailerFactory();
        $this->app->instance(SmtpMailerFactory::class, $this->smtp);
    }

    // ------------------------------------------------------------------
    // Ligar a caixa
    // ------------------------------------------------------------------

    public function test_connecting_tests_the_password_and_stores_it_encrypted_and_never_returns_it(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $this->imap->account($gc->email, 'Segredo123');
        $this->smtp->passwords[$gc->email] = 'Segredo123';

        $this->actingAs($gc)->post(route('process-email.connect'), ['password' => 'errada'])
            ->assertSessionHasErrors(['password' => 'O servidor de email recusou a palavra-passe de gc.teste@lfimovida.pt.']);
        $this->assertSame(0, UserMailbox::count());

        $this->actingAs($gc)->post(route('process-email.connect'), ['password' => 'Segredo123'])
            ->assertSessionHasNoErrors();

        $mailbox = UserMailbox::sole();
        $this->assertSame('Segredo123', $mailbox->password);
        $raw = DB::table('user_mailboxes')->value('password');
        $this->assertStringNotContainsString('Segredo123', $raw);
        $this->assertArrayNotHasKey('password', $mailbox->toArray());

        $this->actingAs($gc)->get(route('process-email.inbox'))
            ->assertOk()
            ->assertDontSee('Segredo123')
            ->assertInertia(fn (Assert $page) => $page
                ->component('ProcessEmail/Inbox')
                ->where('mailbox.connected', true)
                ->where('mailbox.email', 'gc.teste@lfimovida.pt')
                ->missing('mailbox.password'));
    }

    public function test_only_her_own_lfimovida_address_can_be_connected(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@gmail.test');
        $this->imap->account($gc->email, 'x');

        $this->actingAs($gc)->post(route('process-email.connect'), ['password' => 'x'])
            ->assertSessionHasErrors('password');
        $this->assertSame(0, UserMailbox::count());
        $this->assertSame(0, $this->imap->opens);
    }

    public function test_disconnecting_deletes_the_credential(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $this->connectMailbox($gc);

        $this->actingAs($gc)->delete(route('process-email.disconnect'))->assertRedirect();

        $this->assertSame(0, DB::table('user_mailboxes')->count());
    }

    public function test_reconnecting_after_an_auth_failure_resumes_reading(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $mailbox = $this->connectMailbox($gc, 'antiga');
        $mailbox->forceFill(['status' => UserMailbox::STATUS_AUTH_FAILED, 'next_poll_at' => null, 'consecutive_failures' => 3, 'alerted_at' => now()])->save();
        $this->imap->setPassword($gc->email, 'nova');
        $this->smtp->passwords[$gc->email] = 'nova';

        $this->actingAs($gc)->post(route('process-email.connect'), ['password' => 'nova'])->assertSessionHasNoErrors();

        $mailbox->refresh();
        $this->assertSame(UserMailbox::STATUS_ACTIVE, $mailbox->status);
        $this->assertSame('nova', $mailbox->password);
        $this->assertNull($mailbox->alerted_at);
        $this->assertSame(1, $this->app->make(MailboxPoller::class)->pollDue()['mailboxes']);
    }

    // ------------------------------------------------------------------
    // Quem vê o quê
    // ------------------------------------------------------------------

    public function test_thread_access_follows_the_bank_manager_rule(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $otherGc = $this->staff('CreditTeamManager', 'outra.gc@lfimovida.pt');
        $super = $this->staff('CreditManager', 'super@lfimovida.pt');
        $ceo = $this->staff('CEO', 'ceo@lfimovida.pt');
        $consultant = $this->staff('Consultant', 'consultor@lfimovida.pt');
        $ops = $this->staff('OperationsDirector', 'ops@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $this->storeEmail($gc, $proposal, ['subject' => '[LF-5001] FINE', 'body_text' => 'texto do banco']);

        $this->actingAs($gc)->getJson(route('process.email.thread', ['id' => $proposal->id]))
            ->assertOk()->assertJsonPath('items.0.body', 'texto do banco');
        $this->actingAs($super)->getJson(route('process.email.thread', ['id' => $proposal->id]))->assertOk();
        $this->actingAs($ceo)->getJson(route('process.email.thread', ['id' => $proposal->id]))->assertOk();

        $this->actingAs($otherGc)->getJson(route('process.email.thread', ['id' => $proposal->id]))->assertForbidden();
        $this->actingAs($consultant)->getJson(route('process.email.thread', ['id' => $proposal->id]))->assertNotFound();
        $this->actingAs($ops)->getJson(route('process.email.thread', ['id' => $proposal->id]))->assertNotFound();
        $this->actingAs($consultant)->get(route('process-email.inbox'))->assertNotFound();
    }

    public function test_a_credit_only_gestora_uses_the_email_of_her_processes(): void
    {
        // The Gestoras de Crédito are credit-only accounts
        // (can_access_insurance = false); the feature is for them.
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $gc->forceFill(['can_access_insurance' => false])->save();
        [$proposal] = $this->creditProcess($gc, '5001');
        $this->storeEmail($gc, $proposal, ['subject' => '[LF-5001] FINE', 'body_text' => 'texto do banco']);

        $this->actingAs($gc)->get(route('process-email.inbox'))->assertOk();
        $this->actingAs($gc)->getJson(route('process.email.thread', ['id' => $proposal->id]))
            ->assertOk()->assertJsonPath('items.0.body', 'texto do banco');
        $this->actingAs($gc)->get(route('process.detail', ['processId' => $proposal->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('permissions.canUseProcessEmail', true)
                ->where('routeAccess.processEmail', true));
    }

    /**
     * LF-100454: the envelope counts what the «Por ler» filter of her mailbox
     * shows — the whole mailbox, with or without a process — and the process
     * number and link only appear for a process she still manages.
     */
    public function test_the_envelope_counts_only_what_her_inbox_shows(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $otherGc = $this->staff('CreditTeamManager', 'outra.gc@lfimovida.pt');
        [$mine] = $this->creditProcess($gc, '5001');
        [$reassigned] = $this->creditProcess($otherGc, '5002', 'Rui Costa', '123456789');
        $this->connectMailbox($gc);
        $this->storeEmail($gc, $mine, []);
        // Na caixa dela, mas de um processo que entretanto passou para outra gestora.
        $this->storeEmail($gc, $reassigned, ['sent_at' => now()->subMinute()]);
        // Mais antigo, já lido.
        $this->storeEmail($gc, $mine, ['sent_at' => now()->subDays(20), 'read_at' => now()]);
        // Na caixa da OUTRA gestora: nunca conta para ela.
        $this->storeEmail($otherGc, $reassigned, []);

        $this->actingAs($gc)->get(route('process-email.inbox'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('processEmailUnread', 2)
                ->has('emails.data', 3)
                ->where('emails.data.0.process.number', '5001')
                ->where('emails.data.1.process', null)
                ->where('emails.data.1.linked', true));
    }

    public function test_the_thread_is_split_by_who_each_email_is_with(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001'); // holder: joana.martins@cliente.test
        \App\Models\ProposalEmailLog::create([
            'proposal_id' => $proposal->id, 'email_type_key' => 'documents_sent_to_bank',
            'recipient_email' => 'gestor@bpi.test', 'recipient_name' => 'BPI', 'subject' => '[LF-5001] Documentação',
            'message_id' => 'lf.1.abc@lf.test', 'context' => ['bank_name' => 'BPI'], 'sent_at' => now()->subHour(),
        ]);
        $bank = $this->storeEmail($gc, $proposal, ['from_email' => 'outro.gestor@bpi.test']);
        $client = $this->storeEmail($gc, $proposal, ['from_email' => 'Joana.Martins@cliente.test']);
        $other = $this->storeEmail($gc, $proposal, ['from_email' => 'contabilista@escritorio.test']);
        $toBank = $this->storeEmail($gc, $proposal, ['direction' => 'out', 'from_email' => $gc->email, 'to' => [['email' => 'gestor@bpi.test', 'name' => null]], 'read_at' => now()]);

        $json = $this->actingAs($gc)->getJson(route('process.email.thread', ['id' => $proposal->id]))->assertOk()->json();

        $partyOf = collect($json['items'])->pluck('party', 'id');
        $this->assertSame('bank:BPI', $partyOf[$bank->id]);
        $this->assertSame('client', $partyOf[$client->id]);
        $this->assertSame('other', $partyOf[$other->id]);
        $this->assertSame('bank:BPI', $partyOf[$toBank->id]);
        $this->assertSame('bank:BPI', $partyOf['log-' . \App\Models\ProposalEmailLog::sole()->id]);

        // Client first, banks, then «Outros»; with counts, the unread-at-open
        // flag, and who «Novo email» in that tab writes to.
        $this->assertSame(['client', 'bank:BPI', 'other'], array_column($json['parties'], 'key'));
        $parties = collect($json['parties'])->keyBy('key');
        $this->assertSame(3, $parties['bank:BPI']['count']);
        $this->assertSame(1, $parties['bank:BPI']['new']);
        $this->assertSame('gestor@bpi.test', $parties['bank:BPI']['recipient']);
        $this->assertSame('joana.martins@cliente.test', $parties['client']['recipient']);
        $this->assertSame('contabilista@escritorio.test', $parties['other']['recipient']);
    }

    /**
     * LF-100448 — the emails that go out from «Notas sobre o processo» belong
     * in the same conversation, in the tab of whoever received them; a note
     * that failed to go out does not.
     */
    public function test_note_emails_appear_in_the_thread_in_the_recipients_tab(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001'); // holder: joana.martins@cliente.test
        $type = \App\Http\Controllers\ProcessManagementController::PROCESS_NOTE_EMAIL_TYPE;
        $toClient = \App\Models\ProposalEmailLog::create([
            'proposal_id' => $proposal->id, 'email_type_key' => $type,
            'recipient_email' => 'joana.martins@cliente.test', 'recipient_name' => 'Joana Martins',
            'subject' => 'Nova nota no seu processo de crédito 5001', 'message_id' => 'lf.1.note1@lf.test',
            'context' => ['body_preview' => 'Falta o recibo de agosto.'], 'sent_at' => now()->subHours(2),
        ]);
        // An older note, from before Message-IDs were recorded, still shows.
        $toConsultant = \App\Models\ProposalEmailLog::create([
            'proposal_id' => $proposal->id, 'email_type_key' => $type,
            'recipient_email' => 'consultor@lfimovida.pt', 'recipient_name' => 'Rui Consultor',
            'subject' => 'Nova nota no seu processo de crédito 5001',
            'context' => ['body_preview' => 'Liga ao cliente.'], 'sent_at' => now()->subHour(),
        ]);
        \App\Models\ProposalEmailLog::create([
            'proposal_id' => $proposal->id,
            'email_type_key' => \App\Http\Controllers\ProcessManagementController::PROCESS_NOTE_EMAIL_FAILED_TYPE,
            'recipient_email' => '—', 'recipient_name' => 'Cliente', 'subject' => 'Nova nota',
            'context' => ['body_preview' => 'Não saiu.', 'failed' => true], 'sent_at' => now(),
        ]);

        $json = $this->actingAs($gc)->getJson(route('process.email.thread', ['id' => $proposal->id]))->assertOk()->json();

        $items = collect($json['items'])->keyBy('id');
        $this->assertCount(2, $items, 'Só as duas notas que saíram; a falhada fica em «Emails enviados».');

        $client = $items['log-' . $toClient->id];
        $this->assertSame('platform', $client['kind']);
        $this->assertTrue($client['note']);
        $this->assertSame('Joana Martins', $client['recipient_label']);
        $this->assertSame('Falta o recibo de agosto.', $client['body']);
        $this->assertNull($client['bank_name']);
        $this->assertSame('client', $client['party']);

        $this->assertSame('other', $items['log-' . $toConsultant->id]['party']);
        $this->assertSame(['client', 'other'], array_column($json['parties'], 'key'));
    }

    /**
     * LF-100448 review: a client who works at a contacted bank is still the
     * client, and a note to the consultant does not hijack who «Novo email» in
     * «Outros» writes to.
     */
    public function test_a_holder_at_a_banks_domain_stays_in_the_client_tab_and_notes_do_not_steer_new_email(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal, $holder] = $this->creditProcess($gc, '5001');
        $holder->forceFill(['email' => 'joana@bpi.test'])->save();
        $type = \App\Http\Controllers\ProcessManagementController::PROCESS_NOTE_EMAIL_TYPE;
        \App\Models\ProposalEmailLog::create([
            'proposal_id' => $proposal->id, 'email_type_key' => 'documents_sent_to_bank',
            'recipient_email' => 'simulacoes@bpi.test', 'recipient_name' => 'BPI', 'subject' => '[LF-5001] Documentação',
            'message_id' => 'lf.1.bank@lf.test', 'context' => ['bank_name' => 'BPI'], 'sent_at' => now()->subHours(5),
        ]);
        $other = $this->storeEmail($gc, $proposal, ['from_email' => 'contabilista@escritorio.test', 'sent_at' => now()->subHours(4)]);
        $reply = $this->storeEmail($gc, $proposal, ['from_email' => 'joana@bpi.test', 'sent_at' => now()->subHours(3)]);
        $note = \App\Models\ProposalEmailLog::create([
            'proposal_id' => $proposal->id, 'email_type_key' => $type,
            'recipient_email' => 'joana@bpi.test', 'recipient_name' => 'Joana Martins', 'subject' => 'Nova nota',
            'message_id' => 'lf.1.note@lf.test', 'context' => ['body_preview' => 'x'], 'sent_at' => now()->subHours(2),
        ]);
        \App\Models\ProposalEmailLog::create([
            'proposal_id' => $proposal->id, 'email_type_key' => $type,
            'recipient_email' => 'consultor@lfimovida.pt', 'recipient_name' => 'Rui', 'subject' => 'Nova nota',
            'context' => ['body_preview' => 'y'], 'sent_at' => now()->subHour(),
        ]);

        $json = $this->actingAs($gc)->getJson(route('process.email.thread', ['id' => $proposal->id]))->assertOk()->json();

        $partyOf = collect($json['items'])->pluck('party', 'id');
        $this->assertSame('client', $partyOf['log-' . $note->id]);
        $this->assertSame('client', $partyOf[$reply->id]);
        $this->assertSame('other', $partyOf[$other->id]);

        $parties = collect($json['parties'])->keyBy('key');
        $this->assertSame('simulacoes@bpi.test', $parties['bank:BPI']['recipient']);
        $this->assertSame('contabilista@escritorio.test', $parties['other']['recipient']);
    }

    /** LF-100448 review: the client in Cc of an email to the bank does not pull it out of the bank's tab. */
    public function test_an_email_to_a_bank_with_the_client_in_cc_stays_in_the_banks_tab(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001'); // holder: joana.martins@cliente.test
        \App\Models\ProposalEmailLog::create([
            'proposal_id' => $proposal->id, 'email_type_key' => 'documents_sent_to_bank',
            'recipient_email' => 'simulacoes@bpi.test', 'recipient_name' => 'BPI', 'subject' => '[LF-5001] Documentação',
            'message_id' => 'lf.1.bank@lf.test', 'context' => ['bank_name' => 'BPI'], 'sent_at' => now()->subHours(5),
        ]);
        $toBank = $this->storeEmail($gc, $proposal, [
            'direction' => 'out', 'folder' => 'Sent', 'from_email' => 'gc.teste@lfimovida.pt',
            'to' => [['email' => 'simulacoes@bpi.test', 'name' => null]],
            'cc' => [['email' => 'joana.martins@cliente.test', 'name' => null]],
        ]);

        $json = $this->actingAs($gc)->getJson(route('process.email.thread', ['id' => $proposal->id]))->assertOk()->json();

        $this->assertSame('bank:BPI', collect($json['items'])->firstWhere('id', $toBank->id)['party']);
    }

    public function test_opening_the_thread_marks_only_her_received_emails_as_read(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $super = $this->staff('CreditManager', 'super@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        [$other] = $this->creditProcess($gc, '5002', 'Rui Costa', '123456789');
        $hers = $this->storeEmail($gc, $proposal, []);
        $supers = $this->storeEmail($super, $proposal, []);
        $this->storeEmail($gc, $other, []);

        // The thread answers with the envelope count AFTER this read: only the
        // other process's email is still unread for her.
        $this->actingAs($gc)->getJson(route('process.email.thread', ['id' => $proposal->id]))
            ->assertOk()
            ->assertJsonPath('unread', 1);

        $this->assertNotNull($hers->fresh()->read_at);
        $this->assertNull($supers->fresh()->read_at);
    }

    // ------------------------------------------------------------------
    // Responder
    // ------------------------------------------------------------------

    public function test_a_reply_goes_out_from_her_mailbox_with_the_token_and_thread_headers(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $this->connectMailbox($gc);
        $incoming = $this->storeEmail($gc, $proposal, [
            'subject' => 'RE: Re: [LF-4999] Simulação', 'message_id' => 'orig-1@bpi.test',
            'references' => '<first@lfimovida.pt>', 'from_email' => 'gestor@bpi.test',
        ]);

        $this->actingAs($gc)->postJson(route('process.email.send', ['id' => $proposal->id]), [
            'to'          => ['gestor@bpi.test'],
            'body'        => "Obrigada.\nCumprimentos",
            'reply_to_id' => $incoming->id,
        ])->assertOk();

        [$sent] = $this->smtp->sent();
        $message = $sent->getOriginalMessage();
        $this->assertSame('gc.teste@lfimovida.pt', $message->getFrom()[0]->getAddress());
        // O token deste processo, e só este; um «Re:».
        $this->assertSame('Re: [LF-5001] Simulação', $message->getSubject());
        $this->assertSame('<orig-1@bpi.test>', $message->getHeaders()->get('In-Reply-To')->getBodyAsString());
        $this->assertSame('<first@lfimovida.pt> <orig-1@bpi.test>', $message->getHeaders()->get('References')->getBodyAsString());

        $out = ProcessEmail::where('direction', 'out')->sole();
        $this->assertSame('platform', $out->matched_by);
        $this->assertSame(trim($message->getHeaders()->get('Message-ID')->getBodyAsString(), '<>'), $out->message_id);
        $this->assertStringStartsWith('lf.' . $proposal->id . '.', $out->message_id);
        $this->assertSame([['email' => 'gestor@bpi.test', 'name' => null]], $out->to);

        // Cópia na pasta dos enviados dela.
        $this->assertSame('Sent', $this->imap->appended[0]['folder']);
    }

    public function test_the_copy_goes_to_sent_even_if_recording_fails(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $this->connectMailbox($gc);
        $this->app->instance(\App\Services\ProcessEmail\ProcessEmailRecorder::class, new class($this->app->make(\App\Services\ProcessEmail\ProcessEmailMatcher::class)) extends \App\Services\ProcessEmail\ProcessEmailRecorder {
            public function record(...$args): ?ProcessEmail
            {
                throw new \RuntimeException('base de dados em baixo');
            }
        });

        // The email left: she is told so (never «não foi possível enviar»,
        // which makes her send it again and the bank get it twice).
        $this->actingAs($gc)->postJson(route('process.email.send', ['id' => $proposal->id]), ['to' => ['g@bpi.test'], 'subject' => 's', 'body' => 'b'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('id', null)
            ->assertJsonPath('message', 'Email enviado. Ainda não aparece no processo: entra na próxima leitura da tua caixa — não o voltes a enviar.');

        // O email saiu; a cópia nos enviados é o que o traz de volta ao processo.
        $this->assertCount(1, $this->smtp->sent());
        $this->assertSame(['Sent'], array_column($this->imap->appended, 'folder'));
    }

    public function test_the_reply_to_our_platform_message_comes_back_to_the_same_process(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);

        $this->actingAs($gc)->postJson(route('process.email.send', ['id' => $proposal->id]), [
            'to' => ['gestor@bpi.test'], 'subject' => 'Pedido', 'body' => 'Olá',
        ])->assertOk();
        $ours = ProcessEmail::sole()->message_id;

        // O banco responde e apaga o token do assunto.
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => 'Resposta', 'in_reply_to' => $ours]));
        DB::table('user_mailboxes')->where('id', $mailbox->id)->update(['next_poll_at' => now()->subMinute()]);
        $this->app->make(MailboxPoller::class)->pollMailbox($mailbox->id);

        $reply = ProcessEmail::where('direction', 'in')->sole();
        $this->assertSame($proposal->id, $reply->proposal_id);
        $this->assertSame('reply', $reply->matched_by);
        // A cópia nos enviados (mesmo Message-ID) não entrou uma segunda vez.
        $this->assertSame(1, ProcessEmail::where('direction', 'out')->count());
    }

    public function test_crlf_in_subject_or_recipients_never_becomes_a_header(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $this->connectMailbox($gc);

        $this->actingAs($gc)->postJson(route('process.email.send', ['id' => $proposal->id]), [
            'to' => ["gestor@bpi.test\r\nBcc: espiao@mal.test"], 'subject' => 'x', 'body' => 'y',
        ])->assertStatus(422);
        $this->assertSame([], $this->smtp->sent());

        $this->actingAs($gc)->postJson(route('process.email.send', ['id' => $proposal->id]), [
            'to' => ['gestor@bpi.test'], 'subject' => "Pedido\r\nBcc: espiao@mal.test", 'body' => 'y',
        ])->assertOk();
        $message = $this->smtp->sent()[0]->getOriginalMessage();
        $this->assertSame([], $message->getBcc());
        $this->assertSame('[LF-5001] Pedido Bcc: espiao@mal.test', $message->getSubject());
        $this->assertStringNotContainsString("\r\nBcc:", $this->smtp->sent()[0]->toString());
    }

    public function test_replying_to_an_email_of_another_process_is_refused(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$a] = $this->creditProcess($gc, '5001');
        [$b] = $this->creditProcess($gc, '5002', 'Rui Costa', '123456789');
        $this->connectMailbox($gc);
        $emailOfB = $this->storeEmail($gc, $b, []);

        $this->actingAs($gc)->postJson(route('process.email.send', ['id' => $a->id]), [
            'to' => ['x@bpi.test'], 'body' => 'y', 'reply_to_id' => $emailOfB->id,
        ])->assertNotFound();
        $this->assertSame([], $this->smtp->sent());
    }

    public function test_sending_obeys_the_email_settings_switch_and_needs_a_mailbox(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');

        $this->actingAs($gc)->postJson(route('process.email.send', ['id' => $proposal->id]), [
            'to' => ['x@bpi.test'], 'subject' => 's', 'body' => 'y',
        ])->assertStatus(422)->assertJsonPath('errors.body.0', 'Liga primeiro a tua caixa de email (Email, no topo da página).');

        $this->connectMailbox($gc);
        DB::table('email_notification_settings')
            ->where('email_notification_type_id', DB::table('email_notification_types')->where('key', 'process_email_reply')->value('id'))
            ->update(['is_enabled' => false]);

        $this->actingAs($gc)->postJson(route('process.email.send', ['id' => $proposal->id]), [
            'to' => ['x@bpi.test'], 'subject' => 's', 'body' => 'y',
        ])->assertStatus(422)->assertJsonPath('errors.body.0', 'O envio de emails a partir dos processos está desligado em Definições de Email.');
        $this->assertSame([], $this->smtp->made);
    }

    public function test_the_test_recipient_override_applies_to_her_emails_too(): void
    {
        // O listener do desvio é registado no arranque do AppServiceProvider,
        // só quando a variável existe: regista-se aqui com ela ligada.
        config(['mail.override.recipient' => 'caixa-testes@lfimovida.pt']);
        (new \App\Providers\AppServiceProvider($this->app))->boot();

        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $this->connectMailbox($gc);

        $this->actingAs($gc)->postJson(route('process.email.send', ['id' => $proposal->id]), [
            'to' => ['cliente.real@exemplo.test'], 'subject' => 's', 'body' => 'y',
        ])->assertOk();

        $message = $this->smtp->sent()[0]->getOriginalMessage();
        $this->assertSame(['caixa-testes@lfimovida.pt'], array_map(fn ($a) => $a->getAddress(), $message->getTo()));
    }

    // ------------------------------------------------------------------
    // Anexos
    // ------------------------------------------------------------------

    public function test_attachment_is_served_only_inside_its_process_with_safe_headers(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $otherGc = $this->staff('CreditTeamManager', 'outra.gc@lfimovida.pt');
        [$a] = $this->creditProcess($gc, '5001');
        [$b] = $this->creditProcess($gc, '5002', 'Rui Costa', '123456789');
        $attachment = $this->storedPdf($gc, $a);

        $this->actingAs($gc)->get(route('process.email.attachment', ['id' => $a->id, 'attachmentId' => $attachment->id]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            // Num PDF sem sandbox: o leitor de PDF do Chrome não abre em sandbox.
            ->assertHeaderMissing('Content-Security-Policy');
        $this->assertSame($this->pdfBytes(), $this->actingAs($gc)->get(route('process.email.attachment', ['id' => $a->id, 'attachmentId' => $attachment->id]))->getContent());

        // Uma imagem abre em sandbox.
        $email = $this->storeEmail($gc, $a, []);
        \App\Services\ProcessEmail\AttachmentStore::storeFor($email, [['filename' => 'foto.png', 'mime' => 'image/png', 'content' => "\x89PNG\r\n\x1A\n" . str_repeat("\0", 16)]]);
        $png = ProcessEmailAttachment::where('process_email_id', $email->id)->sole();
        $this->actingAs($gc)->get(route('process.email.attachment', ['id' => $a->id, 'attachmentId' => $png->id]))
            ->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('Content-Security-Policy', 'sandbox');

        // O id do anexo pela porta de outro processo: 404.
        $this->actingAs($gc)->get(route('process.email.attachment', ['id' => $b->id, 'attachmentId' => $attachment->id]))->assertNotFound();
        $this->actingAs($otherGc)->get(route('process.email.attachment', ['id' => $a->id, 'attachmentId' => $attachment->id]))->assertForbidden();
    }

    public function test_save_as_document_creates_a_team_upload_once(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $category = FundingRequiredDocument::create(['financing_type' => 'Crédito Pessoal', 'title' => 'Declaração do banco', 'order' => 1, 'is_per_holder' => false]);
        $attachment = $this->storedPdf($gc, $proposal);

        $this->actingAs($gc)->postJson(route('process.email.save-document', ['id' => $proposal->id, 'attachmentId' => $attachment->id]), [
            'funding_required_document_id' => $category->id,
        ])->assertOk()->assertJsonPath('message', 'Anexo guardado nos documentos do processo.');

        $document = Document::sole();
        $this->assertNotNull($document->submitted_at);
        $this->assertSame($gc->id, (int) $document->created_by);
        $this->assertSame($document->id, (int) $attachment->fresh()->document_id);

        $this->actingAs($gc)->postJson(route('process.email.save-document', ['id' => $proposal->id, 'attachmentId' => $attachment->id]), [
            'funding_required_document_id' => $category->id,
        ])->assertStatus(422);
        $this->assertSame(1, Document::count());

        // O anexo de OUTRO processo dela, pela porta deste: 404, e nada é
        // copiado (a cópia fugia ao expurgo do processo de origem).
        [$other] = $this->creditProcess($gc, '5002', 'Rui Costa', '123456789');
        $foreign = $this->storedPdf($gc, $other);
        $this->actingAs($gc)->postJson(route('process.email.save-document', ['id' => $proposal->id, 'attachmentId' => $foreign->id]), [
            'funding_required_document_id' => $category->id,
        ])->assertNotFound();
        $this->assertSame(1, Document::count());
        $this->assertNull($foreign->fresh()->document_id);
    }

    public function test_save_as_document_is_refused_after_consent_withdrawal(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $category = FundingRequiredDocument::create(['financing_type' => 'Crédito Pessoal', 'title' => 'Declaração do banco', 'order' => 1, 'is_per_holder' => false]);
        $attachment = $this->storedPdf($gc, $proposal);
        $proposal->update(['stage' => 'Recusado RGPD']);

        $this->actingAs($gc)->postJson(route('process.email.save-document', ['id' => $proposal->id, 'attachmentId' => $attachment->id]), [
            'funding_required_document_id' => $category->id,
        ])->assertForbidden();
        $this->assertSame(0, Document::count());
    }

    // ------------------------------------------------------------------
    // Resumo por IA
    // ------------------------------------------------------------------

    public function test_summary_sends_only_the_redacted_minimum_and_is_stored(): void
    {
        config(['process_email.ai_summaries' => true, 'services.mida.azure.endpoint' => 'https://ia.test', 'services.mida.azure.api_key' => 'k']);
        $provider = new class implements MidaProvider {
            public array $calls = [];

            public function chat(array $messages, array $tools = []): array
            {
                $this->calls[] = $messages;

                return ['content' => 'O BPI enviou a FINE; falta a resposta da CGD.', 'tool_calls' => [], 'finish_reason' => 'stop', 'prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0];
            }

            public function name(): string
            {
                return 'fake';
            }
        };
        $this->app->instance(MidaProvider::class, $provider);

        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $this->storeEmail($gc, $proposal, [
            'subject'   => '[LF-5001] FINE Joana',
            'body_text' => "Segue a FINE da cliente NIF 245678913, contacto joana@cliente.test.\n\nEm 27/09, Ana escreveu:\n> texto antigo",
            'from_email' => 'gestor@bpi.test', 'bank_name' => 'BPI', 'to' => [['email' => 'gc.teste@lfimovida.pt', 'name' => null]],
        ]);

        $this->actingAs($gc)->postJson(route('process.email.summarize', ['id' => $proposal->id]), ['day' => now()->toDateString()])
            ->assertOk()->assertJsonPath('text', 'O BPI enviou a FINE; falta a resposta da CGD.');

        $sent = $provider->calls[0][1]['content'];
        $this->assertStringContainsString('Recebido do banco BPI', $sent);
        // O nome do titular deste processo (no assunto) não sai.
        $this->assertStringNotContainsString('Joana', $sent);
        $this->assertStringContainsString('Segue a FINE da cliente', $sent);
        foreach (['245678913', 'joana@cliente.test', 'gc.teste@lfimovida.pt', 'texto antigo', '[LF-5001]'] as $leak) {
            $this->assertStringNotContainsString($leak, $sent);
        }
        $this->assertSame(1, ProcessEmailSummary::where('proposal_id', $proposal->id)->count());
    }

    /**
     * LF-100609 — the timeline puts the summarize answer straight on screen, so
     * it must be the same per-day payload the timeline and the thread read on
     * load: with it, «N emails analisados.» shows right after the click, not
     * only after a reload.
     */
    public function test_the_summarize_answer_is_the_day_payload_the_timeline_reads(): void
    {
        $provider = $this->fakeDaySummaryProvider();

        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $day = now()->startOfDay();
        $this->storeEmail($gc, $proposal, ['body_text' => 'Segue a FINE.', 'sent_at' => $day->copy()->addHours(10)]);
        $this->storeEmail($gc, $proposal, ['body_text' => 'Falta o IRS.', 'sent_at' => $day->copy()->addHours(11)]);

        $answer = $this->actingAs($gc)->postJson(route('process.email.summarize', ['id' => $proposal->id]), ['day' => $day->toDateString()])
            ->assertOk()->json();

        $this->assertSame($day->toDateString(), $answer['day']);
        $this->assertSame('completed', $answer['status']);
        $this->assertSame('Resumo 1.', $answer['text']);
        $this->assertSame(2, $answer['coverage']['total'] ?? null);
        $this->assertSame(2, $answer['coverage']['selected'] ?? null);
        $this->assertSame([], $answer['missing'] ?? null);

        $onLoad = $this->actingAs($gc)->getJson(route('process.email.thread', ['id' => $proposal->id]))->json('summaries.' . $day->toDateString());
        unset($answer['day']);
        $this->assertEquals($onLoad, $answer);
        $this->assertCount(1, $provider->calls);
    }

    /**
     * LF-100609 — while a new summary of a busy day is being prepared (202), the
     * answer keeps the last one («Último resumo do dia da MIDA»), as on load.
     */
    public function test_the_pending_summarize_answer_keeps_the_last_summary_of_the_day(): void
    {
        $this->fakeDaySummaryProvider();

        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $day = now()->startOfDay();
        $this->storeEmail($gc, $proposal, ['body_text' => 'mensagem número 0.', 'sent_at' => $day->copy()->addMinutes(5)]);
        $ask = fn () => $this->actingAs($gc)->postJson(route('process.email.summarize', ['id' => $proposal->id]), ['day' => $day->toDateString()]);
        $ask()->assertOk()->assertJsonPath('text', 'Resumo 1.');

        for ($i = 1; $i <= \App\Services\ProcessEmail\ProcessEmailSummarizer::MAX_EMAILS; $i++) {
            $this->storeEmail($gc, $proposal, ['body_text' => "mensagem número {$i}.", 'sent_at' => $day->copy()->addMinutes(5 + 10 * $i)]);
        }

        \App\Services\ProcessEmail\EmailSummaryBatcher::$pauser = function (int $ms) {};
        try {
            $ask()->assertStatus(202)
                ->assertJsonPath('day', $day->toDateString())
                ->assertJsonPath('status', 'pending')
                ->assertJsonPath('text', null)
                ->assertJsonPath('previous', 'Resumo 1.');
        } finally {
            \App\Services\ProcessEmail\EmailSummaryBatcher::$pauser = null;
        }
    }

    /** A fake model answering «Resumo N.» on its N-th call. */
    private function fakeDaySummaryProvider(): MidaProvider
    {
        config(['process_email.ai_summaries' => true, 'services.mida.azure.endpoint' => 'https://ia.test', 'services.mida.azure.api_key' => 'k']);
        $provider = new class implements MidaProvider {
            public array $calls = [];

            public function chat(array $messages, array $tools = []): array
            {
                $this->calls[] = $messages;

                return ['content' => 'Resumo ' . count($this->calls) . '.', 'tool_calls' => [], 'finish_reason' => 'stop', 'prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0];
            }

            public function name(): string
            {
                return 'fake';
            }
        };
        $this->app->instance(MidaProvider::class, $provider);

        return $provider;
    }

    public function test_on_a_busy_day_the_summary_reads_every_email_in_batches_and_goes_stale_on_a_new_one(): void
    {
        config(['process_email.ai_summaries' => true, 'services.mida.azure.endpoint' => 'https://ia.test', 'services.mida.azure.api_key' => 'k']);
        $provider = new class implements MidaProvider {
            public array $calls = [];

            public function chat(array $messages, array $tools = []): array
            {
                $this->calls[] = $messages;

                return ['content' => 'Resumo do dia.', 'tool_calls' => [], 'finish_reason' => 'stop', 'prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0];
            }

            public function name(): string
            {
                return 'fake';
            }
        };
        $this->app->instance(MidaProvider::class, $provider);

        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $day = now()->startOfDay();
        $max = \App\Services\ProcessEmail\ProcessEmailSummarizer::MAX_EMAILS;
        for ($i = 1; $i <= $max + 1; $i++) {
            $this->storeEmail($gc, $proposal, ['body_text' => "mensagem número {$i}.", 'sent_at' => $day->copy()->addMinutes(10 * $i)]);
        }

        $pauses = [];
        \App\Services\ProcessEmail\EmailSummaryBatcher::$pauser = function (int $ms) use (&$pauses) { $pauses[] = $ms; };
        try {
            // LF-1550 (MED-2) — more than one batch is never generated inside the
            // request: 202 «pending», the batches run after the response.
            $this->actingAs($gc)->postJson(route('process.email.summarize', ['id' => $proposal->id]), ['day' => $day->toDateString()])
                ->assertStatus(202)->assertJsonPath('status', 'pending')->assertJsonPath('text', null);
        } finally {
            \App\Services\ProcessEmail\EmailSummaryBatcher::$pauser = null;
        }
        // LOW-2 — a pause before the 2nd batch and before the reduce, none before the 1st.
        $this->assertSame([1500, 1500], $pauses);

        // LF-1550 — no email is left out: two batches (20 + 1), then one reduce
        // of the two partial summaries.
        $this->assertCount(3, $provider->calls);
        $batches = $provider->calls[0][1]['content'] . "\n" . $provider->calls[1][1]['content'];
        for ($i = 1; $i <= $max + 1; $i++) {
            $this->assertSame(1, substr_count($batches, "mensagem número {$i}."), "email {$i}");
        }
        $this->assertSame(\App\Services\ProcessEmail\EmailSummaryBatcher::REDUCE_PROMPT, $provider->calls[2][0]['content']);
        $this->assertCount(2, json_decode($provider->calls[2][1]['content'], true));

        $thread = $this->actingAs($gc)->getJson(route('process.email.thread', ['id' => $proposal->id]))->json('summaries.' . $day->toDateString());
        $this->assertSame('completed', $thread['status']);
        $this->assertSame('Resumo do dia.', $thread['text']);
        $this->assertSame(21, $thread['coverage']['selected']);
        $this->assertSame(21, $thread['coverage']['total']);
        $this->assertSame([], $thread['missing']);

        $stale = fn () => $this->actingAs($gc)->getJson(route('process.email.thread', ['id' => $proposal->id]))
            ->json('summaries.' . $day->toDateString() . '.stale');
        $this->assertFalse($stale());

        // One more email that day: the summary says there is something new.
        $this->storeEmail($gc, $proposal, ['body_text' => 'mais uma.', 'sent_at' => $day->copy()->addHours(23)]);
        $this->assertTrue($stale());
    }

    public function test_a_failed_batch_of_a_busy_day_gives_a_partial_summary_that_lists_the_missed_emails(): void
    {
        config(['process_email.ai_summaries' => true, 'services.mida.azure.endpoint' => 'https://ia.test', 'services.mida.azure.api_key' => 'k',
            'process_email.summary_batch_pause_ms' => 0]);
        $provider = new class implements MidaProvider {
            public int $calls = 0;

            public function chat(array $messages, array $tools = []): array
            {
                if (++$this->calls === 2) {
                    throw new \App\Services\Mida\MidaProviderException('synthetic 500', 500);
                }

                return ['content' => 'Resumo do dia.', 'tool_calls' => [], 'finish_reason' => 'stop'];
            }

            public function name(): string
            {
                return 'fake';
            }
        };
        $this->app->instance(MidaProvider::class, $provider);
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $day = now()->startOfDay();
        for ($i = 1; $i <= 45; $i++) {
            $this->storeEmail($gc, $proposal, ['subject' => "[LF-{$proposal->number}] assunto {$i}", 'body_text' => "mensagem {$i}.", 'sent_at' => $day->copy()->addMinutes(10 * $i)]);
        }

        $this->actingAs($gc)->postJson(route('process.email.summarize', ['id' => $proposal->id]), ['day' => $day->toDateString()])->assertStatus(202);

        $summary = $this->actingAs($gc)->getJson(route('process.email.thread', ['id' => $proposal->id]))->json('summaries.' . $day->toDateString());
        $this->assertSame('completed', $summary['status']);
        $this->assertSame(25, $summary['coverage']['selected']);
        $this->assertSame(20, $summary['coverage']['failed']);
        $this->assertCount(20, $summary['missing']);
        $this->assertSame('assunto 21', $summary['missing'][0]['subject']); // the token is not shown
        $this->assertSame(4, $provider->calls); // 3 batches (one failed) + 1 reduce
    }

    public function test_re_asking_a_stale_busy_day_keeps_the_previous_summary_when_every_batch_fails(): void
    {
        config(['process_email.ai_summaries' => true, 'services.mida.azure.endpoint' => 'https://ia.test', 'services.mida.azure.api_key' => 'k',
            'process_email.summary_batch_pause_ms' => 0]);
        $provider = new class implements MidaProvider {
            public bool $fail = false;

            public function chat(array $messages, array $tools = []): array
            {
                if ($this->fail) {
                    throw new \App\Services\Mida\MidaProviderException('synthetic 500', 500);
                }

                return ['content' => 'RESUMO_ANTERIOR do dia.', 'tool_calls' => [], 'finish_reason' => 'stop'];
            }

            public function name(): string
            {
                return 'fake';
            }
        };
        $this->app->instance(MidaProvider::class, $provider);
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $day = now()->startOfDay();
        for ($i = 1; $i <= 25; $i++) {
            $this->storeEmail($gc, $proposal, ['body_text' => "mensagem {$i}.", 'sent_at' => $day->copy()->addMinutes(10 * $i)]);
        }
        $ask = fn () => $this->actingAs($gc)->postJson(route('process.email.summarize', ['id' => $proposal->id]), ['day' => $day->toDateString()])->assertStatus(202);
        $read = fn () => $this->actingAs($gc)->getJson(route('process.email.thread', ['id' => $proposal->id]))->json('summaries.' . $day->toDateString());
        $ask();
        $this->assertSame('completed', $read()['status']);

        // A new email makes it stale; re-asking fails in every batch.
        $this->storeEmail($gc, $proposal, ['body_text' => 'mais uma.', 'sent_at' => $day->copy()->addHours(23)]);
        $this->assertTrue($read()['stale']);
        $provider->fail = true;
        $ask();

        $summary = $read();
        $this->assertSame('failed', $summary['status']);
        $this->assertNull($summary['text']);
        $this->assertSame('RESUMO_ANTERIOR do dia.', $summary['previous']);
        $row = \App\Models\ProcessEmailSummary::where('proposal_id', $proposal->id)->firstOrFail();
        $this->assertSame('RESUMO_ANTERIOR do dia.', $row->summary);
        $this->assertSame(25, (int) $row->email_count); // the counts it was made from, not the new day
    }

    /** #787 review — a provider that counts its calls and answers each with a short synthetic text. */
    private function countingProvider(?\Closure $during = null): MidaProvider
    {
        $provider = new class implements MidaProvider {
            public int $calls = 0;

            public ?\Closure $during = null;

            public function chat(array $messages, array $tools = []): array
            {
                $this->calls++;
                if ($this->during) {
                    ($this->during)($this->calls);
                }

                return ['content' => 'Resumo sintético do dia.', 'tool_calls' => [], 'finish_reason' => 'stop'];
            }

            public function name(): string
            {
                return 'fake';
            }
        };
        $provider->during = $during;
        $this->app->instance(MidaProvider::class, $provider);
        config(['process_email.ai_summaries' => true, 'services.mida.azure.endpoint' => 'https://ia.test', 'services.mida.azure.api_key' => 'k',
            'process_email.summary_batch_pause_ms' => 0]);

        return $provider;
    }

    private function busyDay($gc, $proposal, int $count, ?\Illuminate\Support\Carbon $day = null): \Illuminate\Support\Carbon
    {
        $day ??= now()->startOfDay();
        for ($i = 1; $i <= $count; $i++) {
            $this->storeEmail($gc, $proposal, ['subject' => "[LF-{$proposal->number}] assunto {$i}", 'body_text' => "mensagem {$i}.", 'sent_at' => $day->copy()->addMinutes(5 * $i)]);
        }

        return $day;
    }

    /**
     * #787 review HIGH-1 — consent withdrawn during the first batch of a busy
     * day: no further batch and no reduce reach the provider, and the purged
     * summary row is not written back.
     */
    public function test_a_withdrawal_during_the_first_batch_of_a_busy_day_stops_every_further_call(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal, , $consent] = $this->creditProcess($gc, '5001');
        $provider = $this->countingProvider(function (int $call) use ($consent) {
            if ($call === 1) {
                \App\Services\RgpdConsentWithdrawalService::withdraw($consent, '245678913', \Illuminate\Http\Request::create('/', 'POST'));
            }
        });
        $day = $this->busyDay($gc, $proposal, 45); // 3 batches + 1 reduce without the guard

        $this->actingAs($gc)->postJson(route('process.email.summarize', ['id' => $proposal->id]), ['day' => $day->toDateString()])->assertStatus(202);

        $this->assertSame('Recusado RGPD', $proposal->fresh()->stage);
        $this->assertSame(1, $provider->calls);
        $this->assertSame(0, ProcessEmailSummary::count());
    }

    /** HIGH-1 — the consent check stands on its own, and a row deleted mid-run (any purge) stops the run too. */
    public function test_a_busy_day_stops_when_the_stage_turns_rgpd_or_the_row_disappears_mid_run(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $day = $this->busyDay($gc, $proposal, 45);
        $summarizer = fn () => app(\App\Services\ProcessEmail\ProcessEmailSummarizer::class);

        $provider = $this->countingProvider(fn (int $call) => $call === 1 ? DB::table('process_email_summaries')->delete() : null);
        $row = $summarizer()->summarize($proposal, $day->toDateString(), $gc);
        $summarizer()->generate($row->id, $row->generation);
        $this->assertSame(1, $provider->calls);
        $this->assertSame(0, ProcessEmailSummary::count());

        $provider = $this->countingProvider(fn (int $call) => $call === 1 ? DB::table('proposals')->where('id', $proposal->id)->update(['stage' => 'Recusado RGPD']) : null);
        $row = $summarizer()->summarize($proposal, $day->toDateString(), $gc);
        $summarizer()->generate($row->id, $row->generation);
        $this->assertSame(1, $provider->calls);
        $this->assertNull($row->fresh()->summary);
    }

    /**
     * #787 re-review R1 — a 429, consent withdrawn during the wait: neither the
     * batched day (after the response) nor the one-batch day (in the request)
     * sends the same emails again.
     */
    public function test_consent_withdrawn_during_a_429_wait_is_not_followed_by_a_retry_on_a_day(): void
    {
        foreach ([45 => 202, 10 => 422] as $count => $status) {
            $gc = $this->staff('CreditTeamManager', "gc.r1.{$count}@lfimovida.pt");
            [$proposal, , $consent] = $this->creditProcess($gc, "50{$count}");
            $provider = $this->countingProvider(function (int $call) {
                if ($call === 1) {
                    throw new \App\Services\Mida\MidaProviderException('synthetic 429', 429);
                }
            });
            $day = $this->busyDay($gc, $proposal, $count);
            \App\Services\ProcessEmail\EmailSummaryBatcher::$sleeper = function () use ($consent) {
                \App\Services\RgpdConsentWithdrawalService::withdraw($consent, '245678913', \Illuminate\Http\Request::create('/', 'POST'));
            };
            try {
                $this->actingAs($gc)->postJson(route('process.email.summarize', ['id' => $proposal->id]), ['day' => $day->toDateString()])->assertStatus($status);
            } finally {
                \App\Services\ProcessEmail\EmailSummaryBatcher::$sleeper = null;
            }

            $this->assertSame('Recusado RGPD', $proposal->fresh()->stage);
            $this->assertSame(1, $provider->calls, "{$count} emails");
            $this->assertSame(0, ProcessEmailSummary::where('proposal_id', $proposal->id)->count());
        }
    }

    /** #787 re-review R4 — the process reassigned during the first batch of a busy day: nothing more is sent. */
    public function test_losing_access_to_the_process_during_a_busy_day_stops_every_further_call(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $other = $this->staff('CreditTeamManager', 'outra.gc@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $provider = $this->countingProvider(function (int $call) use ($proposal, $other) {
            if ($call === 1) {
                $proposal->update(['creator_id' => $other->id, 'credit_manager_id' => $other->id, 'assigned_id' => $other->id]);
            }
        });
        $day = $this->busyDay($gc, $proposal, 45);

        $this->actingAs($gc)->postJson(route('process.email.summarize', ['id' => $proposal->id]), ['day' => $day->toDateString()])->assertStatus(202);

        $this->assertSame(1, $provider->calls);
        $this->assertNull(ProcessEmailSummary::sole()->summary);
    }

    /**
     * #787 re-review round 3 (R4) — the requester archived (role Inactive, the
     * credit role kept) mid-run: the platform answers her 403, and the day
     * sends nothing more — batched (after the response) and one-batch with a
     * 429 (the retry).
     */
    public function test_an_account_archived_mid_run_stops_every_further_call_on_a_batched_day(): void
    {
        $this->archivedMidRun(45, 202);
    }

    public function test_an_account_archived_during_a_429_wait_is_not_followed_by_a_retry_on_a_one_batch_day(): void
    {
        $this->archivedMidRun(10, 422);
    }

    private function archivedMidRun(int $count, int $status): void
    {
        $gc = $this->staff('CreditTeamManager', "gc.inactive.{$count}@lfimovida.pt");
        [$proposal] = $this->creditProcess($gc, "51{$count}");
        $archive = fn () => $gc->fresh()->assignRole(\App\Http\Middleware\EnsureUserIsActive::INACTIVE_ROLE);
        $provider = $this->countingProvider(function (int $call) use ($count, $archive) {
            if ($call === 1) {
                if ($count > 20) {
                    $archive();

                    return;
                }
                throw new \App\Services\Mida\MidaProviderException('synthetic 429', 429);
            }
        });
        $day = $this->busyDay($gc, $proposal, $count);
        \App\Services\ProcessEmail\EmailSummaryBatcher::$sleeper = fn () => $archive();
        try {
            $this->actingAs($gc)->postJson(route('process.email.summarize', ['id' => $proposal->id]), ['day' => $day->toDateString()])->assertStatus($status);
        } finally {
            \App\Services\ProcessEmail\EmailSummaryBatcher::$sleeper = null;
        }

        $this->assertTrue($gc->fresh()->hasRole('CreditTeamManager'));
        $this->actingAs($gc->fresh())->getJson(route('process.email.thread', ['id' => $proposal->id]))->assertForbidden();
        $this->assertSame(1, $provider->calls, "{$count} emails");
        $this->assertNull(ProcessEmailSummary::where('proposal_id', $proposal->id)->value('summary'));
    }

    /**
     * #787 re-review R5 — an email deleted between the day count and the read:
     * the coverage is what was read (44 of 44), never «1 over the limit».
     */
    public function test_an_email_deleted_between_the_count_and_the_read_is_not_reported_as_over_the_limit(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $this->countingProvider();
        $summarizer = app(\App\Services\ProcessEmail\ProcessEmailSummarizer::class);
        $deleteAfterCount = function () use ($proposal) {
            $armed = true;
            DB::listen(function ($query) use (&$armed, $proposal) {
                if ($armed && str_contains($query->sql, 'COUNT(*) AS c')) {
                    $armed = false;
                    DB::table('process_emails')->where('id', ProcessEmail::where('proposal_id', $proposal->id)->min('id'))->delete();
                }
            });
        };

        $day = $this->busyDay($gc, $proposal, 45);
        $row = $summarizer->summarize($proposal, $day->toDateString(), $gc);
        $deleteAfterCount();
        $summarizer->generate($row->id, $row->generation);
        $coverage = $row->fresh()->coverage;
        $this->assertSame(44, $coverage['total']);
        $this->assertSame(44, $coverage['selected']);
        $this->assertSame(0, $coverage['over_limit']);
        $this->assertFalse($coverage['partial']);

        ProcessEmail::where('proposal_id', $proposal->id)->delete();
        ProcessEmailSummary::query()->delete();
        $quiet = $this->busyDay($gc, $proposal, 10);
        $deleteAfterCount();
        $synced = $summarizer->summarize($proposal, $quiet->toDateString(), $gc);
        $this->assertSame(9, $synced->coverage['total']);
        $this->assertSame(9, $synced->coverage['selected']);
    }

    /**
     * #787 review MED-1 — 200 emails when asked, a 201st before the batches
     * run: the summary says 200 of 201, partial, never full coverage.
     */
    public function test_an_email_past_the_daily_cap_arriving_before_generation_is_not_full_coverage(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $this->countingProvider();
        $day = now()->startOfDay();
        for ($i = 1; $i <= 200; $i++) {
            $this->storeEmail($gc, $proposal, ['body_text' => "mensagem {$i}.", 'sent_at' => $day->copy()->addSeconds(60 * $i)]);
        }
        $summarizer = app(\App\Services\ProcessEmail\ProcessEmailSummarizer::class);
        $row = $summarizer->summarize($proposal, $day->toDateString(), $gc);
        $this->storeEmail($gc, $proposal, ['body_text' => 'a 201.ª', 'sent_at' => $day->copy()->addHours(20)]);
        $summarizer->generate($row->id, $row->generation);

        $summary = $this->actingAs($gc)->getJson(route('process.email.thread', ['id' => $proposal->id]))->json('summaries.' . $day->toDateString());
        $this->assertSame('completed', $summary['status']);
        $this->assertSame(201, $summary['coverage']['total']);
        $this->assertSame(200, $summary['coverage']['selected']);
        $this->assertSame(1, $summary['coverage']['over_limit']);
        $this->assertTrue($summary['coverage']['partial']);
    }

    /**
     * #787 review MED-2 — a partial day summary (a failed batch) can be asked
     * again with no new email: the whole day runs again.
     */
    public function test_a_partial_day_summary_can_be_retried_without_a_new_email(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $this->countingProvider(function (int $call) {
            if ($call === 2) {
                throw new \App\Services\Mida\MidaProviderException('synthetic 500', 500);
            }
        });
        $day = $this->busyDay($gc, $proposal, 45);
        $ask = fn () => $this->actingAs($gc)->postJson(route('process.email.summarize', ['id' => $proposal->id]), ['day' => $day->toDateString()])->assertStatus(202);
        $read = fn () => $this->actingAs($gc)->getJson(route('process.email.thread', ['id' => $proposal->id]))->json('summaries.' . $day->toDateString());
        $ask();
        $this->assertSame(20, $read()['coverage']['failed']);
        $this->assertFalse($read()['stale']);

        $ask();

        $this->assertSame(0, $read()['coverage']['failed']);
        $this->assertSame(45, $read()['coverage']['selected']);
    }

    /**
     * #787 review MED-3 — a summary saved before LF-1550 read at most 20 emails
     * of the day: on a busier day it reads as partial and stale, and can be
     * summarised again.
     */
    public function test_a_legacy_summary_of_a_busy_day_reads_as_partial_and_can_be_regenerated(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $provider = $this->countingProvider();
        $quiet = $this->busyDay($gc, $proposal, 12, now()->startOfDay()->subDays(3));
        $quietLast = ProcessEmail::max('id');
        $day = $this->busyDay($gc, $proposal, 85);
        $legacy = ['proposal_id' => $proposal->id, 'day' => $day->toDateString(), 'summary' => 'RESUMO_ANTIGO',
            'email_count' => 85, 'last_email_id' => ProcessEmail::max('id'), 'generated_by' => $gc->id, 'created_at' => now(), 'updated_at' => now()];
        DB::table('process_email_summaries')->insert($legacy);
        // A legacy day of 12 emails was read whole.
        DB::table('process_email_summaries')->insert(['day' => $quiet->toDateString(), 'email_count' => 12, 'last_email_id' => $quietLast] + $legacy);
        $read = fn (string $d) => $this->actingAs($gc)->getJson(route('process.email.thread', ['id' => $proposal->id]))->json('summaries.' . $d);

        $busy = $read($day->toDateString());
        $this->assertSame('completed', $busy['status']);
        $this->assertTrue($busy['stale']);
        $this->assertTrue($busy['coverage']['legacy']);
        $this->assertSame(85, $busy['coverage']['total']);
        $this->assertSame(\App\Services\ProcessEmail\ProcessEmailSummarizer::MAX_EMAILS, $busy['coverage']['selected']);
        $this->assertTrue($busy['coverage']['partial']);
        $this->assertFalse($read($quiet->toDateString())['stale']);
        $this->assertNull($read($quiet->toDateString())['coverage']);

        $this->actingAs($gc)->postJson(route('process.email.summarize', ['id' => $proposal->id]), ['day' => $day->toDateString()])->assertStatus(202);
        $again = $read($day->toDateString());
        $this->assertSame(85, $again['coverage']['selected']);
        $this->assertFalse($again['stale']);
        $this->assertGreaterThan(0, $provider->calls);
    }

    /** #787 review LOW-1 — a regenerated day summary records who asked for the new one. */
    public function test_a_regenerated_busy_day_records_who_regenerated_it(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $other = $this->staff('CreditTeamManager', 'outra.gc@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $this->countingProvider();
        $day = $this->busyDay($gc, $proposal, 45);
        $ask = fn ($who) => $this->actingAs($who)->postJson(route('process.email.summarize', ['id' => $proposal->id]), ['day' => $day->toDateString()])->assertStatus(202);
        $ask($gc);
        $this->assertSame($gc->id, (int) ProcessEmailSummary::sole()->generated_by);

        $proposal->update(['creator_id' => $other->id, 'credit_manager_id' => $other->id, 'assigned_id' => $other->id]);
        $ask($other);

        $this->assertSame($other->id, (int) ProcessEmailSummary::sole()->generated_by);
    }

    public function test_a_summary_finished_after_a_withdrawal_is_not_kept(): void
    {
        config(['process_email.ai_summaries' => true, 'services.mida.azure.endpoint' => 'https://ia.test', 'services.mida.azure.api_key' => 'k']);
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal, , $consent] = $this->creditProcess($gc, '5001');
        $this->storeEmail($gc, $proposal, []);
        // O titular retira o consentimento enquanto o modelo escreve.
        $provider = new class($consent) implements MidaProvider {
            public function __construct(private $consent) {}

            public function chat(array $messages, array $tools = []): array
            {
                \App\Services\RgpdConsentWithdrawalService::withdraw($this->consent, '245678913', \Illuminate\Http\Request::create('/', 'POST'));

                return ['content' => 'A Joana Martins ganha 3000 euros.'];
            }

            public function name(): string
            {
                return 'fake';
            }
        };
        $this->app->instance(MidaProvider::class, $provider);

        $this->actingAs($gc)->postJson(route('process.email.summarize', ['id' => $proposal->id]), ['day' => now()->toDateString()])
            ->assertStatus(422);

        $this->assertSame('Recusado RGPD', $proposal->fresh()->stage);
        $this->assertSame(0, ProcessEmailSummary::count());
    }

    public function test_sync_now_during_a_backoff_says_when_the_next_attempt_is(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $mailbox = $this->connectMailbox($gc);
        $mailbox->forceFill(['last_error_code' => 'connection', 'next_poll_at' => now()->addMinutes(30), 'consecutive_failures' => 3])->save();

        $this->actingAs($gc)->post(route('process-email.sync'))
            ->assertSessionHasErrors(['sync' => 'A última leitura falhou (sem ligação ao servidor de email). A próxima tentativa é às ' . now()->addMinutes(30)->format('H:i') . '.']);
        $this->assertSame(0, $this->imap->opens);
    }

    /**
     * LF-100454: «Atualizar agora» never reads the mailbox inside the web
     * request (mod_php would hold the browser); it only brings the mailbox's
     * turn forward, and the scheduler reads it.
     */
    public function test_sync_now_only_brings_the_turn_forward_and_the_scheduler_reads(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);
        $mailbox->forceFill(['next_poll_at' => now()->addMinutes(4)])->save();
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] novo']));

        $this->actingAs($gc)->post(route('process-email.sync'))->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(0, $this->imap->opens, 'o pedido web não abre a caixa');
        $this->assertSame(0, ProcessEmail::count());
        $this->assertFalse($mailbox->fresh()->next_poll_at->isFuture());

        $this->artisan('process-email:poll')->assertSuccessful();
        $this->assertSame(1, ProcessEmail::where('proposal_id', $proposal->id)->count());
    }

    public function test_with_ai_off_nothing_is_sent(): void
    {
        config(['process_email.ai_summaries' => false, 'services.mida.azure.endpoint' => 'https://ia.test', 'services.mida.azure.api_key' => 'k']);
        $provider = new class implements MidaProvider {
            public int $calls = 0;

            public function chat(array $messages, array $tools = []): array
            {
                $this->calls++;

                return ['content' => 'x'];
            }

            public function name(): string
            {
                return 'fake';
            }
        };
        $this->app->instance(MidaProvider::class, $provider);
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $this->storeEmail($gc, $proposal, []);

        $this->actingAs($gc)->postJson(route('process.email.summarize', ['id' => $proposal->id]), ['day' => now()->toDateString()])
            ->assertStatus(422);
        $this->assertSame(0, $provider->calls);
    }

    // ------------------------------------------------------------------

    private function storeEmail($owner, $proposal, array $attrs): ProcessEmail
    {
        $messageId = $attrs['message_id'] ?? uniqid('t', true) . '@banco.test';

        return ProcessEmail::create(array_merge([
            'proposal_id'     => $proposal->id,
            'user_id'         => $owner->id,
            'direction'       => 'in',
            'folder'          => 'INBOX',
            'message_id'      => $messageId,
            'message_id_hash' => ProcessEmail::hashMessageId($messageId),
            'from_email'      => 'gestor@bpi.test',
            'subject'         => '[LF-' . $proposal->number . '] assunto',
            'body_text'       => 'corpo',
            'matched_by'      => 'token',
            'sent_at'         => now(),
        ], $attrs));
    }

    private function storedPdf($owner, $proposal): ProcessEmailAttachment
    {
        $email = $this->storeEmail($owner, $proposal, []);
        \App\Services\ProcessEmail\AttachmentStore::storeFor($email, [['filename' => 'FINE.pdf', 'mime' => 'application/pdf', 'content' => $this->pdfBytes()]]);

        return ProcessEmailAttachment::where('process_email_id', $email->id)->sole();
    }
}

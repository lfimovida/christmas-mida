<?php

namespace Tests\Feature;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\ProcessEmail;
use App\Models\ProcessEmailAttachment;
use App\Models\UserMailbox;
use App\Notifications\MailboxNewEmailNotification;
use App\Services\ProcessEmail\AttachmentStore;
use App\Services\ProcessEmail\MailboxPoller;
use App\Services\ProcessEmail\SmtpMailerFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Support\FakeSmtpMailerFactory;
use Tests\TestCase;

/**
 * LF-100454 — a página Email é a caixa de email de cada gestora dentro da app:
 * todos os emails da caixa, ligar a um processo à mão, escrever/responder/
 * encaminhar pela caixa dela, leitura só pelo scheduler (idempotente) e aviso
 * de email novo no sino (sem o corpo).
 */
class MailboxInboxTest extends TestCase
{
    use MakesProcessEmailFixtures;
    use RefreshDatabase;

    private FakeSmtpMailerFactory $smtp;

    private const SECRET_BODY = 'Texto privado do email 555-CORPO-555';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        Storage::fake('private');
        $this->smtp = new FakeSmtpMailerFactory();
        $this->app->instance(SmtpMailerFactory::class, $this->smtp);
    }

    private function poller(): MailboxPoller
    {
        return $this->app->make(MailboxPoller::class);
    }

    private function due(UserMailbox $mailbox): void
    {
        DB::table('user_mailboxes')->where('id', $mailbox->id)->update(['next_poll_at' => now()->subMinute()]);
    }

    private function setting(string $key): EmailNotificationSetting
    {
        return EmailNotificationSetting::where('email_notification_type_id', EmailNotificationType::where('key', $key)->value('id'))->firstOrFail();
    }

    private function storeUnlinked($owner, array $attrs = []): ProcessEmail
    {
        $messageId = $attrs['message_id'] ?? uniqid('u', true) . '@fora.test';

        return ProcessEmail::create(array_merge([
            'proposal_id'     => null,
            'user_id'         => $owner->id,
            'direction'       => 'in',
            'folder'          => 'INBOX',
            'message_id'      => $messageId,
            'message_id_hash' => ProcessEmail::hashMessageId($messageId),
            'from_email'      => 'amigo@fora.test',
            'from_name'       => 'Amigo',
            'to'              => [['email' => $owner->email, 'name' => null]],
            'subject'         => 'Pessoal',
            'body_text'       => 'corpo pessoal',
            'matched_by'      => null,
            'sent_at'         => now(),
        ], $attrs));
    }

    // ------------------------------------------------------------------
    // Quem vê a página
    // ------------------------------------------------------------------

    public function test_only_who_can_connect_a_mailbox_sees_the_page_and_its_routes(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $super = $this->staff('CreditManager', 'super@lfimovida.pt');
        $ceo = $this->staff('CEO', 'ceo@lfimovida.pt');
        $consultant = $this->staff('Consultant', 'consultor@lfimovida.pt');
        $ops = $this->staff('OperationsDirector', 'ops@lfimovida.pt');

        foreach ([$gc, $super, $ceo] as $allowed) {
            $this->actingAs($allowed)->get(route('process-email.inbox'))->assertOk();
        }
        foreach ([$consultant, $ops] as $refused) {
            $this->actingAs($refused)->get(route('process-email.inbox'))->assertNotFound();
            $this->actingAs($refused)->getJson(route('process-email.processes'))->assertNotFound();
            $this->actingAs($refused)->postJson(route('process-email.send'), ['mode' => 'new', 'to' => ['a@b.pt'], 'subject' => 'x', 'body' => 'y'])->assertNotFound();
            $this->actingAs($refused)->post(route('process-email.link', ['emailId' => 1]), ['proposal_id' => 1])->assertNotFound();
            $this->actingAs($refused)->get(route('process-email.attachment', ['attachmentId' => 1]))->assertNotFound();
        }

        // Interruptor geral desligado: ninguém.
        config(['process_email.enabled' => false]);
        $this->actingAs($gc)->get(route('process-email.inbox'))->assertNotFound();
    }

    public function test_first_access_without_a_mailbox_shows_only_the_connect_screen(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');

        $this->actingAs($gc)->get(route('process-email.inbox'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('ProcessEmail/Inbox')
                ->where('mailbox.connected', false)
                ->where('emails', null)
                ->where('send.allowed', false));
    }

    public function test_she_sees_only_her_own_mailbox_never_another_gestoras(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $ceo = $this->staff('CEO', 'ceo@lfimovida.pt');
        $this->connectMailbox($gc);
        $this->connectMailbox($ceo);
        $hers = $this->storeUnlinked($gc, ['subject' => 'Dela']);

        $this->actingAs($ceo)->get(route('process-email.inbox', ['email' => $hers->id]))
            ->assertInertia(fn (Assert $page) => $page->has('emails.data', 0)->where('selected', null));
        $this->actingAs($ceo)->post(route('process-email.link', ['emailId' => $hers->id]), ['proposal_id' => 1])->assertNotFound();
        $this->actingAs($ceo)->postJson(route('process-email.send'), ['mode' => 'reply', 'email_id' => $hers->id, 'to' => ['a@b.pt'], 'body' => 'x'])->assertNotFound();
    }

    // ------------------------------------------------------------------
    // A lista
    // ------------------------------------------------------------------

    public function test_the_list_is_the_whole_mailbox_paginated_with_folders_and_search(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $this->connectMailbox($gc);
        for ($i = 0; $i < 27; $i++) {
            $this->storeUnlinked($gc, ['subject' => "Newsletter {$i}", 'sent_at' => now()->subHours($i + 2), 'read_at' => now()]);
        }
        $this->storeUnlinked($gc, ['subject' => 'Proposta de jantar', 'body_text' => 'restaurante no porto', 'sent_at' => now()->subMinutes(5)]);
        $this->storeUnlinked($gc, ['subject' => 'Enviado por mim', 'direction' => 'out', 'from_email' => $gc->email, 'read_at' => now(), 'sent_at' => now()->subMinutes(10)]);
        ProcessEmail::create([
            'proposal_id' => $proposal->id, 'user_id' => $gc->id, 'direction' => 'in', 'folder' => 'INBOX',
            'message_id_hash' => sha1('p1'), 'from_email' => 'gestor@bpi.test', 'subject' => '[LF-5001] FINE',
            'body_text' => 'segue', 'matched_by' => 'token', 'sent_at' => now()->subMinute(),
        ]);

        $this->actingAs($gc)->get(route('process-email.inbox'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('emails.total', 30)
                ->has('emails.data', 25)
                ->where('emails.last_page', 2)
                ->where('emails.data.0.subject', '[LF-5001] FINE')
                ->where('emails.data.0.process.number', '5001')
                ->where('emails.data.1.subject', 'Proposta de jantar')
                ->where('emails.data.1.process', null)
                ->where('emails.data.1.unread', true));

        $this->actingAs($gc)->get(route('process-email.inbox', ['page' => 2]))
            ->assertInertia(fn (Assert $page) => $page->has('emails.data', 5));
        $this->actingAs($gc)->get(route('process-email.inbox', ['q' => 'restaurante']))
            ->assertInertia(fn (Assert $page) => $page->where('emails.total', 1)->where('emails.data.0.subject', 'Proposta de jantar'));
        // Um «%» na pesquisa é texto, não um curinga.
        $this->actingAs($gc)->get(route('process-email.inbox', ['q' => '%']))
            ->assertInertia(fn (Assert $page) => $page->where('emails.total', 0));
        $this->actingAs($gc)->get(route('process-email.inbox', ['pasta' => 'enviados']))
            ->assertInertia(fn (Assert $page) => $page->where('emails.total', 1)->where('emails.data.0.from', 'Tu'));
        $this->actingAs($gc)->get(route('process-email.inbox', ['pasta' => 'por_ler']))
            ->assertInertia(fn (Assert $page) => $page->where('emails.total', 2)->where('processEmailUnread', 2));
    }

    public function test_opening_an_email_shows_it_and_marks_it_read(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $mailbox = $this->connectMailbox($gc);
        $mailbox->forceFill(['last_success_at' => now()->subMinutes(3)])->save();
        $email = $this->storeUnlinked($gc, ['subject' => 'Ler', 'body_text' => "Olá\n\nTexto inteiro"]);

        $this->actingAs($gc)->get(route('process-email.inbox', ['email' => $email->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('selected.id', $email->id)
                ->where('selected.body', "Olá\n\nTexto inteiro")
                ->where('selected.can_link', true)
                ->where('mailbox.last_success_iso', fn ($v) => is_string($v) && $v !== '')
                ->where('unread', 0));

        $this->assertNotNull($email->fresh()->read_at);
    }

    // ------------------------------------------------------------------
    // Ligar a um processo
    // ------------------------------------------------------------------

    public function test_linking_moves_the_email_and_its_attachment_into_the_process_and_the_timeline(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $this->connectMailbox($gc);
        $email = $this->storeUnlinked($gc, ['subject' => 'Documentos sem token']);
        AttachmentStore::storeFor($email, [['filename' => 'IRS.pdf', 'mime' => 'application/pdf', 'content' => $this->pdfBytes()]]);
        $attachment = ProcessEmailAttachment::sole();
        $this->assertStringStartsWith('process-emails/mailbox/' . $gc->id . '/', $attachment->path);
        $oldPath = $attachment->path;

        // Antes: não está no processo.
        $this->actingAs($gc)->getJson(route('process.email.thread', ['id' => $proposal->id]))
            ->assertOk()->assertJsonCount(0, 'items');

        $this->actingAs($gc)->post(route('process-email.link', ['emailId' => $email->id]), ['proposal_id' => $proposal->id])
            ->assertSessionHasNoErrors()->assertRedirect();

        $email->refresh();
        $attachment->refresh();
        $this->assertSame($proposal->id, $email->proposal_id);
        $this->assertSame('manual', $email->matched_by);
        $this->assertSame($proposal->id, $attachment->proposal_id);
        $this->assertStringStartsWith('process-emails/' . $proposal->id . '/', $attachment->path);
        Storage::disk('private')->assertMissing($oldPath);
        $this->assertSame($this->pdfBytes(), AttachmentStore::read($attachment));

        // Depois: no fio do processo e na timeline (#512), com o anexo.
        $this->actingAs($gc)->getJson(route('process.email.thread', ['id' => $proposal->id]))
            ->assertOk()->assertJsonPath('items.0.subject', 'Documentos sem token');
        $this->actingAs($gc)->getJson(route('process.timeline', ['processId' => $proposal->id]))
            ->assertOk()->assertSee('Documentos sem token');
        // E o expurgo RGPD do processo alcança o ficheiro (pasta do processo).
        \App\Services\ProcessEmail\AttachmentStore::purgeFilesFor($proposal->id);
        Storage::disk('private')->assertMissing($attachment->path);

        // Uma segunda ligação é recusada (já tem processo).
        $this->actingAs($gc)->post(route('process-email.link', ['emailId' => $email->id]), ['proposal_id' => $proposal->id])
            ->assertSessionHasErrors('proposal_id');
    }

    public function test_linking_is_refused_for_a_process_she_does_not_manage_or_after_consent_withdrawal(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $other = $this->staff('CreditTeamManager', 'outra.gc@lfimovida.pt');
        [$theirs] = $this->creditProcess($other, '6002', 'Rui Costa', '123456789');
        [$withdrawn] = $this->creditProcess($gc, '5003');
        DB::table('proposals')->where('id', $withdrawn->id)->update(['stage' => 'Recusado RGPD']);
        $this->connectMailbox($gc);
        $email = $this->storeUnlinked($gc);

        $this->actingAs($gc)->post(route('process-email.link', ['emailId' => $email->id]), ['proposal_id' => $theirs->id])
            ->assertSessionHasErrors('proposal_id');
        $this->actingAs($gc)->post(route('process-email.link', ['emailId' => $email->id]), ['proposal_id' => $withdrawn->id])
            ->assertForbidden();
        $this->assertNull($email->fresh()->proposal_id);

        // O seletor só oferece os processos dela, sem os retirados.
        $this->actingAs($gc)->getJson(route('process-email.processes', ['q' => '']))
            ->assertOk()->assertJsonCount(0, 'processes');
        [$mine] = $this->creditProcess($gc, '5001');
        $this->actingAs($gc)->getJson(route('process-email.processes', ['q' => 'Joana']))
            ->assertOk()->assertJsonPath('processes.0.id', $mine->id)->assertJsonPath('processes.0.number', '5001');
    }

    // ------------------------------------------------------------------
    // Escrever, responder, encaminhar
    // ------------------------------------------------------------------

    public function test_compose_reply_all_and_forward_go_out_from_her_mailbox_and_are_stored(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $this->connectMailbox($gc);
        $original = $this->storeUnlinked($gc, [
            'subject' => 'Re: Reunião', 'message_id' => 'orig-1@fora.test',
            'to' => [['email' => 'gc.teste@lfimovida.pt', 'name' => null], ['email' => 'colega@fora.test', 'name' => null]],
        ]);
        AttachmentStore::storeFor($original, [['filename' => 'ata.pdf', 'mime' => 'application/pdf', 'content' => $this->pdfBytes()]]);

        // Escrever de raiz.
        $this->actingAs($gc)->postJson(route('process-email.send'), ['mode' => 'new', 'to' => ['cliente@fora.test'], 'subject' => 'Olá', 'body' => 'Primeira mensagem'])
            ->assertOk()->assertJsonPath('success', true);
        $sent = $this->smtp->sent();
        $this->assertCount(1, $sent);
        $this->assertSame('Olá', $sent[0]->getOriginalMessage()->getSubject());
        $this->assertSame('gc.teste@lfimovida.pt', $sent[0]->getOriginalMessage()->getFrom()[0]->getAddress());

        // Responder a todos: In-Reply-To do original, «Re: » uma só vez.
        $this->actingAs($gc)->postJson(route('process-email.send'), ['mode' => 'reply_all', 'email_id' => $original->id, 'to' => ['amigo@fora.test'], 'cc' => ['colega@fora.test'], 'body' => 'Combinado'])
            ->assertOk();
        $reply = $this->smtp->sent()[0]->getOriginalMessage();
        $this->assertSame('Re: Reunião', $reply->getSubject());
        $this->assertSame('<orig-1@fora.test>', $reply->getHeaders()->get('In-Reply-To')->getBodyAsString());
        $this->assertSame(['colega@fora.test'], array_map(fn ($a) => $a->getAddress(), $reply->getCc()));

        // Encaminhar: leva o anexo guardado.
        $this->actingAs($gc)->postJson(route('process-email.send'), ['mode' => 'forward', 'email_id' => $original->id, 'to' => ['outro@fora.test'], 'body' => 'Vê isto'])
            ->assertOk();
        $forward = $this->smtp->sent()[0]->getOriginalMessage();
        $this->assertSame('Enc: Reunião', $forward->getSubject());
        $this->assertSame(['ata.pdf'], array_map(fn ($p) => $p->getFilename(), $forward->getAttachments()));

        // Os três ficam na caixa dela, como enviados, sem processo.
        $out = ProcessEmail::where('direction', 'out')->orderBy('id')->get();
        $this->assertSame(['Olá', 'Re: Reunião', 'Enc: Reunião'], $out->pluck('subject')->all());
        $this->assertSame([null, null, null], $out->pluck('proposal_id')->all());

        // A cópia nos enviados vai depois da resposta (ReleaseClientEarly → terminating).
        $this->assertCount(3, array_filter($this->imap->appended, fn ($a) => $a['folder'] === 'Sent'));
    }

    public function test_replying_to_a_process_email_goes_through_the_process_with_its_token(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $this->connectMailbox($gc);
        $email = ProcessEmail::create([
            'proposal_id' => $proposal->id, 'user_id' => $gc->id, 'direction' => 'in', 'folder' => 'INBOX',
            'message_id' => 'banco-1@bpi.test', 'message_id_hash' => ProcessEmail::hashMessageId('banco-1@bpi.test'),
            'from_email' => 'gestor@bpi.test', 'subject' => '[LF-5001] FINE', 'body_text' => 'segue', 'matched_by' => 'token', 'sent_at' => now(),
        ]);

        $this->actingAs($gc)->postJson(route('process-email.send'), ['mode' => 'reply', 'email_id' => $email->id, 'to' => ['gestor@bpi.test'], 'body' => 'Obrigada'])
            ->assertOk();

        $this->assertSame('Re: [LF-5001] FINE', $this->smtp->sent()[0]->getOriginalMessage()->getSubject());
        $this->assertSame($proposal->id, ProcessEmail::where('direction', 'out')->sole()->proposal_id);
    }

    public function test_sending_obeys_its_email_settings_switch(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $this->connectMailbox($gc);
        $this->setting('mailbox_email_send')->update(['is_enabled' => false]);

        $this->actingAs($gc)->postJson(route('process-email.send'), ['mode' => 'new', 'to' => ['a@fora.test'], 'subject' => 'x', 'body' => 'y'])
            ->assertStatus(422)->assertJsonValidationErrors('body');
        $this->assertSame([], $this->smtp->sent());
        $this->actingAs($gc)->get(route('process-email.inbox'))
            ->assertInertia(fn (Assert $page) => $page->where('send.allowed', false));
    }

    // ------------------------------------------------------------------
    // Leitura (scheduler): idempotente, avisos sem corpo
    // ------------------------------------------------------------------

    public function test_reading_is_idempotent_by_message_id(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $mailbox = $this->connectMailbox($gc);
        $raw = $this->rawEmail(['subject' => 'Uma vez', 'message_id' => 'unico-1@fora.test']);
        $this->imap->deliver($gc->email, $raw);

        $this->poller()->pollMailbox($mailbox->id);
        // A mesma mensagem outra vez, com UID novo (copiada de volta para a
        // caixa de entrada, ou entregue duas vezes pelo servidor).
        $this->imap->deliver($gc->email, $raw);
        $this->due($mailbox);
        $this->poller()->pollMailbox($mailbox->id);
        $this->due($mailbox);
        $this->poller()->pollMailbox($mailbox->id);
        // UIDVALIDITY nova: a pasta é relida pela janela, nada entra duas vezes.
        $this->imap->resetUidValidity($gc->email, 'INBOX', 4242);
        $this->due($mailbox);
        $this->poller()->pollMailbox($mailbox->id);

        $this->assertSame(1, ProcessEmail::count());
        $this->assertSame(1, DB::table('notifications')->where('type', MailboxNewEmailNotification::class)->count());
    }

    public function test_new_mail_rings_her_bell_grouped_by_sender_and_subject_without_the_body(): void
    {
        Mail::fake();
        Log::spy();
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $mailbox = $this->connectMailbox($gc);

        // Chegou antes de ela ligar a caixa: entra lido e sem aviso.
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => 'Antigo', 'date' => now()->subDays(3)->format(DATE_RFC2822)]));
        $this->imap->deliver($gc->email, $this->rawEmail(['from' => 'Banco BPI <gestor@bpi.test>', 'subject' => 'Simulação', 'body' => self::SECRET_BODY]));
        $this->imap->deliver($gc->email, $this->rawEmail(['from' => 'Banco BPI <gestor@bpi.test>', 'subject' => 'Re: Simulação', 'body' => self::SECRET_BODY]));
        $this->imap->deliver($gc->email, $this->rawEmail(['from' => 'Outra <outra@fora.test>', 'subject' => 'Almoço', 'body' => self::SECRET_BODY]));
        // Resposta automática: entra, mas não toca o sino.
        $this->imap->deliver($gc->email, "Auto-Submitted: auto-replied\r\n" . $this->rawEmail(['subject' => 'Fora do escritório']));

        $this->poller()->pollMailbox($mailbox->id);

        $this->assertSame(5, ProcessEmail::count());
        $this->assertNotNull(ProcessEmail::where('subject', 'Antigo')->value('read_at'));

        $bells = DB::table('notifications')->where('notifiable_id', $gc->id)->where('type', MailboxNewEmailNotification::class)->get();
        $this->assertCount(2, $bells);
        $payloads = $bells->map(fn ($n) => json_decode($n->data, true))->keyBy(fn ($d) => $d['data']['from']);
        $this->assertSame(2, $payloads['Banco BPI']['data']['count']);
        $this->assertSame('Simulação', $payloads['Banco BPI']['data']['subject']);
        $this->assertSame(1, $payloads['Outra']['data']['count']);
        $this->assertSame('mailbox_new_email', $payloads['Outra']['type']);
        foreach ($bells as $bell) {
            $this->assertStringNotContainsString('555-CORPO-555', $bell->data);
        }

        // Email desligado por omissão: nada sai.
        Mail::assertNothingOutgoing();

        // Um email novo do mesmo grupo, na leitura seguinte: soma, não abre outra entrada.
        $this->due($mailbox);
        $this->imap->deliver($gc->email, $this->rawEmail(['from' => 'Banco BPI <gestor@bpi.test>', 'subject' => 'RE: Simulação', 'body' => self::SECRET_BODY]));
        $this->poller()->pollMailbox($mailbox->id);
        $this->assertSame(2, DB::table('notifications')->where('type', MailboxNewEmailNotification::class)->count());
        $bpi = json_decode(DB::table('notifications')->where('type', MailboxNewEmailNotification::class)->where('data', 'like', '%Banco BPI%')->value('data'), true);
        $this->assertSame(3, $bpi['data']['count']);

        // O corpo nunca vai ao log.
        Log::shouldNotHaveReceived('info', [\Mockery::on(fn ($m) => str_contains((string) $m, '555-CORPO-555')), \Mockery::any()]);
        Log::shouldNotHaveReceived('warning', [\Mockery::on(fn ($m) => str_contains((string) $m, '555-CORPO-555')), \Mockery::any()]);
    }

    public function test_the_mail_and_push_of_a_new_email_follow_the_settings_and_never_carry_the_body(): void
    {
        Notification::fake();
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $mailbox = $this->connectMailbox($gc);
        $this->imap->deliver($gc->email, $this->rawEmail(['from' => 'Banco BPI <gestor@bpi.test>', 'subject' => 'Simulação', 'body' => self::SECRET_BODY]));
        $this->imap->deliver($gc->email, $this->rawEmail(['from' => 'Outra <outra@fora.test>', 'subject' => 'Almoço', 'body' => self::SECRET_BODY]));

        // Por omissão: o tipo está ligado (sino) e o email e o push desligados.
        $setting = $this->setting('mailbox_new_email');
        $this->assertTrue($setting->is_enabled);
        $this->assertFalse($setting->mail_enabled);
        $this->assertFalse($setting->push_enabled);

        $this->poller()->pollMailbox($mailbox->id);

        // Nem email nem push: a notificação nem sai (o sino já foi escrito à parte).
        Notification::assertNothingSent();
        $this->assertSame(2, DB::table('notifications')->where('type', MailboxNewEmailNotification::class)->count());

        // Com o email ligado nas Definições: sai por email, uma vez por
        // leitura, e nunca por um segundo sino.
        $setting->update(['mail_enabled' => true]);
        $this->due($mailbox);
        $this->imap->deliver($gc->email, $this->rawEmail(['from' => 'Banco BPI <gestor@bpi.test>', 'subject' => 'Simulação', 'body' => self::SECRET_BODY]));
        $this->imap->deliver($gc->email, $this->rawEmail(['from' => 'Outra <outra@fora.test>', 'subject' => 'Almoço', 'body' => self::SECRET_BODY]));
        $this->poller()->pollMailbox($mailbox->id);
        Notification::assertSentToTimes($gc, MailboxNewEmailNotification::class, 1);
        Notification::assertSentTo($gc, MailboxNewEmailNotification::class, function (MailboxNewEmailNotification $n) use ($gc) {
            $this->assertSame(['mail'], $n->via($gc));
            $push = $n->toPush($gc);
            $this->assertSame('Email novo', $push['title']);
            $this->assertSame('2 emails novos na tua caixa.', $push['body']);
            $this->assertStringNotContainsString('BPI', json_encode($push));
            $html = (string) $n->toMail($gc)->render();
            $this->assertStringContainsString('Simulação', $html);
            $this->assertStringContainsString('Banco BPI', $html);
            $this->assertStringNotContainsString('555-CORPO-555', $html);

            return true;
        });

        // Tipo desligado: nada, nem sino.
        $setting->update(['is_enabled' => false]);
        DB::table('notifications')->delete();
        $this->due($mailbox);
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => 'Silêncio']));
        $this->poller()->pollMailbox($mailbox->id);
        $this->assertSame(0, DB::table('notifications')->count());
    }

    // ------------------------------------------------------------------
    // Retenção
    // ------------------------------------------------------------------

    public function test_disconnecting_forgets_the_mailbox_copy_but_keeps_process_emails(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $this->connectMailbox($gc);
        $personal = $this->storeUnlinked($gc);
        AttachmentStore::storeFor($personal, [['filename' => 'foto.png', 'mime' => 'image/png', 'content' => "\x89PNG\r\n\x1A\n" . str_repeat('x', 50)]]);
        $path = ProcessEmailAttachment::sole()->path;
        ProcessEmail::create([
            'proposal_id' => $proposal->id, 'user_id' => $gc->id, 'direction' => 'in', 'folder' => 'INBOX',
            'message_id_hash' => sha1('p'), 'subject' => '[LF-5001] x', 'matched_by' => 'token', 'sent_at' => now(),
        ]);

        $this->actingAs($gc)->delete(route('process-email.disconnect'))->assertRedirect();

        $this->assertSame([$proposal->id], ProcessEmail::pluck('proposal_id')->all());
        $this->assertSame(0, ProcessEmailAttachment::count());
        Storage::disk('private')->assertMissing($path);
    }

    public function test_unlinked_emails_older_than_the_retention_are_pruned_on_the_next_read(): void
    {
        config(['process_email.mailbox_retention_days' => 90]);
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);
        $this->storeUnlinked($gc, ['subject' => 'Velho', 'sent_at' => now()->subDays(91)]);
        $this->storeUnlinked($gc, ['subject' => 'Recente', 'sent_at' => now()->subDays(10)]);
        ProcessEmail::create([
            'proposal_id' => $proposal->id, 'user_id' => $gc->id, 'direction' => 'in', 'folder' => 'INBOX',
            'message_id_hash' => sha1('p'), 'subject' => 'Do processo', 'matched_by' => 'token', 'sent_at' => now()->subDays(200),
        ]);

        $this->poller()->pollMailbox($mailbox->id);

        $this->assertEqualsCanonicalizing(['Recente', 'Do processo'], ProcessEmail::pluck('subject')->all());
    }

    // ------------------------------------------------------------------
    // Revisão A do #574: a limpeza diária, os ficheiros, o sino, o IDOR
    // ------------------------------------------------------------------

    /** Um email sem processo, com um PDF no disco e a entrada do sino. */
    private function unlinkedWithFile($owner, array $attrs = []): array
    {
        $email = $this->storeUnlinked($owner, $attrs);
        AttachmentStore::storeFor($email, [['filename' => 'doc.pdf', 'mime' => 'application/pdf', 'content' => $this->pdfBytes()]]);
        $owner->notifications()->create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'type' => MailboxNewEmailNotification::class,
            'data' => ['type' => 'mailbox_new_email', 'data' => ['group' => 'g' . $email->id, 'from' => 'Amigo', 'subject' => $email->subject, 'count' => 1, 'email_id' => $email->id]],
        ]);

        return [$email, ProcessEmailAttachment::where('process_email_id', $email->id)->sole()->path];
    }

    private function bells($owner): int
    {
        return DB::table('notifications')->where('notifiable_id', $owner->id)->where('type', MailboxNewEmailNotification::class)->count();
    }

    public function test_the_prune_deletes_the_file_on_disk_and_the_bell_of_the_email(): void
    {
        config(['process_email.mailbox_retention_days' => 90]);
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $mailbox = $this->connectMailbox($gc);
        [, $oldPath] = $this->unlinkedWithFile($gc, ['subject' => 'Velho', 'sent_at' => now()->subDays(91)]);
        [, $newPath] = $this->unlinkedWithFile($gc, ['subject' => 'Recente', 'sent_at' => now()->subDays(1)]);

        $this->poller()->pollMailbox($mailbox->id);

        Storage::disk('private')->assertMissing($oldPath);
        Storage::disk('private')->assertExists($newPath);
        $this->assertSame(['Recente'], ProcessEmail::pluck('subject')->all());
        $this->assertSame(1, ProcessEmailAttachment::count());
        $this->assertSame(1, $this->bells($gc));
    }

    public function test_the_daily_sweep_prunes_an_auth_failed_mailbox_the_poller_no_longer_reads(): void
    {
        config(['process_email.mailbox_retention_days' => 90]);
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $mailbox = $this->connectMailbox($gc);
        $mailbox->forceFill(['status' => UserMailbox::STATUS_AUTH_FAILED, 'next_poll_at' => null])->save();
        [, $oldPath] = $this->unlinkedWithFile($gc, ['subject' => 'Velho', 'sent_at' => now()->subDays(200)]);
        $this->unlinkedWithFile($gc, ['subject' => 'Recente', 'sent_at' => now()->subDays(2)]);

        // O poller não lhe toca (auth_failed)…
        $this->artisan('process-email:poll')->assertSuccessful();
        $this->assertSame(2, ProcessEmail::count());

        // …a limpeza diária sim.
        $this->artisan('process-email:sweep-mailboxes')->assertSuccessful();

        $this->assertSame(['Recente'], ProcessEmail::pluck('subject')->all());
        Storage::disk('private')->assertMissing($oldPath);
        $this->assertSame(1, $this->bells($gc));
        $this->assertSame(1, UserMailbox::count(), 'a caixa dela fica (só o prazo)');
    }

    public function test_the_daily_sweep_forgets_the_mailbox_of_someone_who_lost_access_even_when_auth_failed(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);
        $mailbox->forceFill(['status' => UserMailbox::STATUS_AUTH_FAILED, 'next_poll_at' => null])->save();
        [, $path] = $this->unlinkedWithFile($gc, ['subject' => 'Recente', 'sent_at' => now()->subDays(2)]);
        ProcessEmail::create([
            'proposal_id' => $proposal->id, 'user_id' => $gc->id, 'direction' => 'in', 'folder' => 'INBOX',
            'message_id_hash' => sha1('p'), 'subject' => 'Do processo', 'matched_by' => 'token', 'sent_at' => now(),
        ]);
        $gc->syncRoles(['Consultant']);

        $this->artisan('process-email:sweep-mailboxes')->assertSuccessful();

        $this->assertSame(['Do processo'], ProcessEmail::pluck('subject')->all());
        Storage::disk('private')->assertMissing($path);
        $this->assertSame(0, $this->bells($gc));
        $this->assertSame(0, UserMailbox::count(), 'a credencial de quem perdeu o acesso sai');
    }

    public function test_the_daily_sweep_forgets_rows_left_without_a_mailbox_and_survives_the_switch_off(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $other = $this->staff('CreditTeamManager', 'outra.gc@lfimovida.pt');
        $this->connectMailbox($other);
        // Gravado por uma leitura que acabou depois de ela desligar: sem caixa.
        [, $path] = $this->unlinkedWithFile($gc, ['subject' => 'Órfão', 'sent_at' => now()->subDay()]);
        $this->storeUnlinked($other, ['subject' => 'Da outra', 'sent_at' => now()->subDay()]);

        // Com o email desligado, a regra de quem pode usar a caixa diz «ninguém»:
        // isso não é perder o acesso, a caixa da outra fica.
        config(['process_email.enabled' => false]);
        $this->artisan('process-email:sweep-mailboxes')->assertSuccessful();

        $this->assertSame(['Da outra'], ProcessEmail::pluck('subject')->all());
        Storage::disk('private')->assertMissing($path);
        $this->assertSame(0, $this->bells($gc));
        $this->assertSame(1, UserMailbox::count());
    }

    public function test_the_daily_sweep_deletes_orphan_files_left_by_a_failed_delete(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $this->connectMailbox($gc);
        [, $kept] = $this->unlinkedWithFile($gc, ['sent_at' => now()->subDay()]);
        $disk = Storage::disk('private');
        $orphan = AttachmentStore::directoryFor(null, $gc->id) . '/' . \Illuminate\Support\Str::uuid() . '.pdf';
        $fresh = AttachmentStore::directoryFor(null, $gc->id) . '/' . \Illuminate\Support\Str::uuid() . '.pdf';
        $disk->put($orphan, 'x');
        $disk->put($fresh, 'x');
        touch($disk->path($orphan), time() - 7200);
        touch($disk->path($kept), time() - 7200);

        $this->artisan('process-email:sweep-mailboxes')->assertSuccessful();

        $disk->assertMissing($orphan);
        $disk->assertExists($kept);
        // Um ficheiro acabado de escrever (a linha ainda vem a caminho) fica.
        $disk->assertExists($fresh);
    }

    public function test_another_gestora_gets_404_on_her_attachment_link_and_forward(): void
    {
        $a = $this->staff('CreditTeamManager', 'gc.a@lfimovida.pt');
        $b = $this->staff('CreditTeamManager', 'gc.b@lfimovida.pt');
        [$bProcess] = $this->creditProcess($b, '7001');
        $this->connectMailbox($a);
        $this->connectMailbox($b);
        [$email] = $this->unlinkedWithFile($a, ['subject' => 'Privado de A']);
        $attachment = ProcessEmailAttachment::sole();

        // Âncora: a dona abre o anexo.
        $this->actingAs($a)->get(route('process-email.attachment', ['attachmentId' => $attachment->id]))->assertOk();

        $this->actingAs($b)->get(route('process-email.attachment', ['attachmentId' => $attachment->id]))->assertNotFound();
        $this->actingAs($b)->post(route('process-email.link', ['emailId' => $email->id]), ['proposal_id' => $bProcess->id])->assertNotFound();
        $this->actingAs($b)->postJson(route('process-email.send'), ['mode' => 'forward', 'email_id' => $email->id, 'to' => ['fora@fora.test'], 'body' => 'x'])->assertNotFound();

        $this->assertNull($email->fresh()->proposal_id);
        $this->assertSame([], $this->smtp->sent());
    }

    // ------------------------------------------------------------------
    // Revisão B do #574
    // ------------------------------------------------------------------

    public function test_a_dead_scheduler_never_shows_reading_forever(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $mailbox = $this->connectMailbox($gc);
        $mailbox->forceFill(['last_success_at' => now()->subDays(3), 'next_poll_at' => now()->subDays(3)->addMinutes(5)])->save();

        $this->actingAs($gc)->get(route('process-email.inbox'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('mailbox.refresh_pending', false)
                ->where('mailbox.last_success_iso', $mailbox->fresh()->last_success_at->toIso8601String()));

        // «Atualizar agora» acabado de pedir: sim, dentro da janela curta.
        $this->actingAs($gc)->post(route('process-email.sync'))->assertSessionHasNoErrors();
        $this->actingAs($gc)->get(route('process-email.inbox'))
            ->assertInertia(fn (Assert $page) => $page->where('mailbox.refresh_pending', true));
    }

    public function test_forwarding_a_process_email_records_the_attachments_that_left(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $this->connectMailbox($gc);
        $email = ProcessEmail::create([
            'proposal_id' => $proposal->id, 'user_id' => $gc->id, 'direction' => 'in', 'folder' => 'INBOX',
            'message_id' => 'cli-1@fora.test', 'message_id_hash' => ProcessEmail::hashMessageId('cli-1@fora.test'),
            'from_email' => 'joana.martins@cliente.test', 'subject' => '[LF-5001] IRS', 'body_text' => 'segue', 'matched_by' => 'token', 'sent_at' => now(),
        ]);
        AttachmentStore::storeFor($email, [['filename' => 'IRS.pdf', 'mime' => 'application/pdf', 'content' => $this->pdfBytes()]]);

        $this->actingAs($gc)->postJson(route('process-email.send'), ['mode' => 'forward', 'email_id' => $email->id, 'to' => ['simulacoes@bpi.test'], 'body' => 'Para análise'])
            ->assertOk();

        $sentNames = array_map(fn ($p) => $p->getFilename(), $this->smtp->sent()[0]->getOriginalMessage()->getAttachments());
        $out = ProcessEmail::where('direction', 'out')->sole();
        $this->assertSame($proposal->id, $out->proposal_id);
        $storedNames = ProcessEmailAttachment::where('process_email_id', $out->id)->pluck('original_name')->all();
        $this->assertSame(['IRS.pdf'], $sentNames);
        $this->assertSame($sentNames, $storedNames);
    }

    public function test_the_page_uses_the_same_switch_as_the_server_for_each_email(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $this->connectMailbox($gc);
        $this->setting('mailbox_email_send')->update(['is_enabled' => false]);
        $processEmail = ProcessEmail::create([
            'proposal_id' => $proposal->id, 'user_id' => $gc->id, 'direction' => 'in', 'folder' => 'INBOX',
            'message_id' => 'b-1@bpi.test', 'message_id_hash' => ProcessEmail::hashMessageId('b-1@bpi.test'),
            'from_email' => 'gestor@bpi.test', 'subject' => '[LF-5001] FINE', 'body_text' => 'x', 'matched_by' => 'token', 'sent_at' => now(),
        ]);
        $personal = $this->storeUnlinked($gc);

        $this->actingAs($gc)->get(route('process-email.inbox', ['email' => $processEmail->id]))
            ->assertInertia(fn (Assert $page) => $page->where('send.allowed', false)->where('selected.send.allowed', true));
        $this->actingAs($gc)->get(route('process-email.inbox', ['email' => $personal->id]))
            ->assertInertia(fn (Assert $page) => $page->where('selected.send.allowed', false));

        // E o servidor faz o mesmo: a resposta ao email do processo sai.
        $this->actingAs($gc)->postJson(route('process-email.send'), ['mode' => 'reply', 'email_id' => $processEmail->id, 'to' => ['gestor@bpi.test'], 'body' => 'ok'])->assertOk();
        $this->actingAs($gc)->postJson(route('process-email.send'), ['mode' => 'reply', 'email_id' => $personal->id, 'to' => ['amigo@fora.test'], 'body' => 'ok'])->assertStatus(422);

        $this->setting('process_email_reply')->update(['is_enabled' => false]);
        $this->actingAs($gc)->get(route('process-email.inbox', ['email' => $processEmail->id]))
            ->assertInertia(fn (Assert $page) => $page->where('selected.send.allowed', false));
    }
}

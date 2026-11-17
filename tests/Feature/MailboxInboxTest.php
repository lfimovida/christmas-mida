<?php

namespace Tests\Feature;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\ProcessEmail;
use App\Models\ProcessEmailAttachment;
use App\Models\ProposalEmailLog;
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
            // Linha de índice (LF-100454): sem texto.
            'body_text'       => null,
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
        $this->storeUnlinked($gc, ['subject' => 'Proposta de jantar', 'from_name' => 'Restaurante do Porto', 'sent_at' => now()->subMinutes(5)]);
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
        // Pesquisa no índice: assunto, remetente, data (não no texto).
        $this->actingAs($gc)->get(route('process-email.inbox', ['q' => 'restaurante']))
            ->assertInertia(fn (Assert $page) => $page->where('emails.total', 1)->where('emails.data.0.subject', 'Proposta de jantar'));
        $this->actingAs($gc)->get(route('process-email.inbox', ['q' => 'segue']))
            ->assertInertia(fn (Assert $page) => $page->where('emails.total', 0));
        $this->actingAs($gc)->get(route('process-email.inbox', ['ate' => now()->subDays(3)->toDateString()]))
            ->assertInertia(fn (Assert $page) => $page->where('emails.total', 0)->where('filters.ate', now()->subDays(3)->toDateString()));
        $this->actingAs($gc)->get(route('process-email.inbox', ['desde' => now()->subDays(3)->toDateString(), 'q' => 'jantar']))
            ->assertInertia(fn (Assert $page) => $page->where('emails.total', 1));
        // Um «%» na pesquisa é texto, não um curinga.
        $this->actingAs($gc)->get(route('process-email.inbox', ['q' => '%']))
            ->assertInertia(fn (Assert $page) => $page->where('emails.total', 0));
        $this->actingAs($gc)->get(route('process-email.inbox', ['pasta' => 'enviados']))
            ->assertInertia(fn (Assert $page) => $page->where('emails.total', 1)->where('emails.data.0.from', 'Tu'));
        $this->actingAs($gc)->get(route('process-email.inbox', ['pasta' => 'por_ler']))
            ->assertInertia(fn (Assert $page) => $page->where('emails.total', 2)->where('processEmailUnread', 2));
    }

    /**
     * Um email da caixa só como linha de ÍNDICE (regra do André, 07/10), com a
     * mensagem verdadeira no servidor IMAP falso — é de lá que abrir, ligar,
     * encaminhar e descarregar a leem.
     */
    private function indexed($owner, array $raw = [], array $attrs = [], string $folder = 'INBOX'): ProcessEmail
    {
        $messageId = $raw['message_id'] ?? uniqid('i', true) . '@fora.test';
        $message = $this->rawEmail($raw + ['message_id' => $messageId, 'from' => 'Amigo <amigo@fora.test>', 'subject' => 'Pessoal', 'to' => $owner->email]);
        $uid = $this->imap->deliver($owner->email, $message, $folder);

        return $this->storeUnlinked($owner, $attrs + [
            'message_id'      => $messageId,
            'folder'          => $folder,
            'imap_uid'        => $uid,
            'uid_validity'    => $this->imap->accounts[mb_strtolower($owner->email)]['folders'][$folder]['uidvalidity'],
            'subject'         => $raw['subject'] ?? 'Pessoal',
            'has_attachments' => ! empty($raw['attachments']),
            'size'            => strlen($message),
        ]);
    }

    private function bells($owner): int
    {
        return DB::table('notifications')->where('notifiable_id', $owner->id)->where('type', MailboxNewEmailNotification::class)->count();
    }

    private function bellFor($owner, ProcessEmail $email): void
    {
        $owner->notifications()->create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'type' => MailboxNewEmailNotification::class,
            'data' => ['type' => 'mailbox_new_email', 'data' => ['group' => 'g' . $email->id, 'from' => 'Amigo', 'subject' => $email->subject, 'count' => 1, 'email_id' => $email->id]],
        ]);
    }

    // ------------------------------------------------------------------
    // Índice: o que fica guardado e o que se lê do servidor
    // ------------------------------------------------------------------

    public function test_an_email_without_a_process_is_only_an_index_row_with_no_body_and_no_file(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);
        $this->imap->deliver($gc->email, $this->rawEmail(['from' => 'Amigo <amigo@fora.test>', 'subject' => 'Jantar', 'body' => self::SECRET_BODY,
            'attachments' => [['foto.pdf', 'application/pdf', $this->pdfBytes()]]]));
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] FINE', 'body' => 'do processo',
            'attachments' => [['FINE.pdf', 'application/pdf', $this->pdfBytes()]]]));

        $this->poller()->pollMailbox($mailbox->id);

        $index = ProcessEmail::whereNull('proposal_id')->sole();
        $this->assertSame('Jantar', $index->subject);
        $this->assertNull($index->body_text);
        $this->assertNull($index->cc);
        $this->assertTrue($index->has_attachments);
        $this->assertGreaterThan(0, $index->size);
        $this->assertSame(0, ProcessEmailAttachment::where('process_email_id', $index->id)->count());
        $this->assertStringNotContainsString('555-CORPO-555', json_encode(ProcessEmail::all()->toArray()));

        // O corpo do email sem processo nunca foi pedido ao servidor na leitura.
        $linked = ProcessEmail::where('proposal_id', $proposal->id)->sole();
        $this->assertSame([$linked->imap_uid], array_column($this->imap->rawFetches, 'uid'));
        $this->assertSame('do processo', $linked->body_text);
        $this->assertSame(1, ProcessEmailAttachment::where('process_email_id', $linked->id)->count());
        // Só os anexos do processo estão no disco.
        $this->assertCount(1, Storage::disk('private')->allFiles(AttachmentStore::DIRECTORY));
    }

    public function test_opening_an_index_email_reads_it_live_from_the_server_and_stores_nothing(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $mailbox = $this->connectMailbox($gc);
        $mailbox->forceFill(['last_success_at' => now()->subMinutes(3)])->save();
        $email = $this->indexed($gc, ['subject' => 'Ler', 'body' => "Olá\n\nTexto inteiro", 'attachments' => [['ata.pdf', 'application/pdf', $this->pdfBytes()], ['x.exe', 'application/pdf', "MZ\x90"]]]);

        $this->actingAs($gc)->get(route('process-email.inbox', ['email' => $email->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('selected.id', $email->id)
                ->where('selected.body', "Olá\n\nTexto inteiro")
                ->where('selected.live', true)
                ->where('selected.live_error', null)
                ->where('selected.can_link', true)
                ->where('selected.attachments.0.name', 'ata.pdf')
                ->where('selected.attachments.0.url', route('process-email.live-attachment', ['emailId' => $email->id, 'index' => 0]))
                ->where('selected.attachments.1.url', null)
                ->where('mailbox.last_success_iso', fn ($v) => is_string($v) && $v !== '')
                ->where('unread', 0));

        $this->assertNotNull($email->fresh()->read_at);
        $this->assertNull($email->fresh()->body_text, 'abrir não guarda o texto');
        $this->assertSame(0, ProcessEmailAttachment::count());
        $this->assertSame([], Storage::disk('private')->allFiles());

        // O anexo vem do servidor, com os cabeçalhos seguros, e não fica guardado.
        $this->actingAs($gc)->get(route('process-email.live-attachment', ['emailId' => $email->id, 'index' => 0]))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($gc)->get(route('process-email.live-attachment', ['emailId' => $email->id, 'index' => 1]))->assertNotFound();
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_a_server_error_while_opening_shows_a_message_never_a_crash(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $this->connectMailbox($gc);
        $email = $this->indexed($gc, ['subject' => 'Ler']);
        $this->imap->failWith = \App\Services\ProcessEmail\MailboxException::CONNECTION;

        $this->actingAs($gc)->get(route('process-email.inbox', ['email' => $email->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('selected.live_error', 'Não foi possível ler este email no servidor de email agora. Tenta de novo dentro de instantes.')
                ->where('selected.body', '')
                ->where('selected.can_link', false));

        // Um UID que entretanto aponta para outra mensagem nunca a mostra.
        $this->imap->failWith = null;
        $other = $this->indexed($gc, ['subject' => 'Outra']);
        $other->forceFill(['imap_uid' => $email->imap_uid])->save();
        $this->actingAs($gc)->get(route('process-email.inbox', ['email' => $other->id]))
            ->assertInertia(fn (Assert $page) => $page->where('selected.live_error', 'Este email já não está nessa pasta do servidor. Tenta daqui a um minuto.'));
    }

    // ------------------------------------------------------------------
    // Ligar / desligar
    // ------------------------------------------------------------------

    public function test_linking_stores_the_body_and_attachments_and_unlinking_removes_them(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $this->connectMailbox($gc);
        $email = $this->indexed($gc, ['subject' => 'Documentos sem token', 'body' => 'Segue o IRS', 'attachments' => [['IRS.pdf', 'application/pdf', $this->pdfBytes()]]]);

        $this->actingAs($gc)->getJson(route('process.email.thread', ['id' => $proposal->id]))->assertOk()->assertJsonCount(0, 'items');

        $this->actingAs($gc)->post(route('process-email.link', ['emailId' => $email->id]), ['proposal_id' => $proposal->id])
            ->assertSessionHasNoErrors()->assertRedirect();

        $email->refresh();
        $this->assertSame($proposal->id, $email->proposal_id);
        $this->assertSame('manual', $email->matched_by);
        $this->assertSame('Segue o IRS', $email->body_text);
        $attachment = ProcessEmailAttachment::sole();
        $this->assertSame($proposal->id, $attachment->proposal_id);
        $this->assertStringStartsWith('process-emails/' . $proposal->id . '/', $attachment->path);
        $this->assertSame($this->pdfBytes(), AttachmentStore::read($attachment));

        // No fio do processo e na timeline (#512).
        $this->actingAs($gc)->getJson(route('process.email.thread', ['id' => $proposal->id]))
            ->assertOk()->assertJsonPath('items.0.subject', 'Documentos sem token')->assertJsonPath('items.0.body', 'Segue o IRS');
        $this->actingAs($gc)->getJson(route('process.timeline', ['processId' => $proposal->id]))
            ->assertOk()->assertSee('Documentos sem token');
        $this->actingAs($gc)->get(route('process-email.inbox', ['email' => $email->id]))
            ->assertInertia(fn (Assert $page) => $page->where('selected.live', false)->where('selected.can_unlink', true));

        // Uma segunda ligação é recusada.
        $this->actingAs($gc)->post(route('process-email.link', ['emailId' => $email->id]), ['proposal_id' => $proposal->id])
            ->assertSessionHasErrors('proposal_id');

        // Desligar: volta a ser só índice; o ficheiro sai do disco.
        $this->actingAs($gc)->post(route('process-email.unlink', ['emailId' => $email->id]))->assertSessionHasNoErrors()->assertRedirect();
        $email->refresh();
        $this->assertNull($email->proposal_id);
        $this->assertNull($email->body_text);
        $this->assertSame(0, ProcessEmailAttachment::count());
        Storage::disk('private')->assertMissing($attachment->path);
        $this->actingAs($gc)->getJson(route('process.email.thread', ['id' => $proposal->id]))->assertOk()->assertJsonCount(0, 'items');
    }

    public function test_an_email_the_poller_linked_by_token_cannot_be_unlinked_by_hand(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] FINE']));
        $this->poller()->pollMailbox($mailbox->id);
        $email = ProcessEmail::sole();

        $this->actingAs($gc)->post(route('process-email.unlink', ['emailId' => $email->id]))->assertSessionHasErrors('proposal_id');
        $this->assertSame($proposal->id, $email->fresh()->proposal_id);
    }

    public function test_linking_is_refused_for_a_process_she_does_not_manage_or_after_consent_withdrawal(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $other = $this->staff('CreditTeamManager', 'outra.gc@lfimovida.pt');
        [$theirs] = $this->creditProcess($other, '6002', 'Rui Costa', '123456789');
        [$withdrawn] = $this->creditProcess($gc, '5003');
        DB::table('proposals')->where('id', $withdrawn->id)->update(['stage' => 'Recusado RGPD']);
        $this->connectMailbox($gc);
        $email = $this->indexed($gc);

        $this->actingAs($gc)->post(route('process-email.link', ['emailId' => $email->id]), ['proposal_id' => $theirs->id])
            ->assertSessionHasErrors('proposal_id');
        $this->actingAs($gc)->post(route('process-email.link', ['emailId' => $email->id]), ['proposal_id' => $withdrawn->id])
            ->assertForbidden();
        $this->assertNull($email->fresh()->proposal_id);
        $this->assertNull($email->fresh()->body_text);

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

    public function test_compose_reply_all_and_forward_go_out_from_her_mailbox_and_are_only_indexed(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $mailbox = $this->connectMailbox($gc);
        $original = $this->indexed($gc, ['subject' => 'Re: Reunião', 'message_id' => 'orig-1@fora.test', 'attachments' => [['ata.pdf', 'application/pdf', $this->pdfBytes()]]],
            ['to' => [['email' => 'gc.teste@lfimovida.pt', 'name' => null], ['email' => 'colega@fora.test', 'name' => null]]]);

        $this->actingAs($gc)->postJson(route('process-email.send'), ['mode' => 'new', 'to' => ['cliente@fora.test'], 'subject' => 'Olá', 'body' => 'Primeira mensagem'])
            ->assertOk()->assertJsonPath('success', true);
        $sent = $this->smtp->sent();
        $this->assertSame('Olá', $sent[0]->getOriginalMessage()->getSubject());
        $this->assertSame('gc.teste@lfimovida.pt', $sent[0]->getOriginalMessage()->getFrom()[0]->getAddress());

        $this->actingAs($gc)->postJson(route('process-email.send'), ['mode' => 'reply_all', 'email_id' => $original->id, 'to' => ['amigo@fora.test'], 'cc' => ['colega@fora.test'], 'body' => 'Combinado'])
            ->assertOk();
        $reply = $this->smtp->sent()[0]->getOriginalMessage();
        $this->assertSame('Re: Reunião', $reply->getSubject());
        $this->assertSame('<orig-1@fora.test>', $reply->getHeaders()->get('In-Reply-To')->getBodyAsString());

        // Encaminhar: o anexo é lido agora do servidor e segue.
        $this->actingAs($gc)->postJson(route('process-email.send'), ['mode' => 'forward', 'email_id' => $original->id, 'to' => ['outro@fora.test'], 'body' => 'Vê isto'])
            ->assertOk();
        $forward = $this->smtp->sent()[0]->getOriginalMessage();
        $this->assertSame('Enc: Reunião', $forward->getSubject());
        $this->assertSame(['ata.pdf'], array_map(fn ($p) => $p->getFilename(), $forward->getAttachments()));

        // Os três ficam só como índice: sem texto, sem ficheiros.
        $out = ProcessEmail::where('direction', 'out')->orderBy('id')->get();
        $this->assertSame(['Olá', 'Re: Reunião', 'Enc: Reunião'], $out->pluck('subject')->all());
        $this->assertSame([null, null, null], $out->pluck('body_text')->all());
        $this->assertSame([null, null, null], $out->pluck('proposal_id')->all());
        $this->assertSame(0, ProcessEmailAttachment::count());

        // A cópia nos Enviados chega pela leitura e o índice passa a apontar para ela.
        $this->assertCount(3, array_filter($this->imap->appended, fn ($a) => $a['folder'] === 'Sent'));
        $this->poller()->pollMailbox($mailbox->id);
        $first = $out->first()->fresh();
        $this->assertSame('Sent', $first->folder);
        $this->assertNotNull($first->imap_uid);
        $this->actingAs($gc)->get(route('process-email.inbox', ['email' => $first->id]))
            ->assertInertia(fn (Assert $page) => $page->where('selected.body', fn ($b) => str_contains($b, 'Primeira mensagem')));
        $this->assertSame(3, ProcessEmail::where('direction', 'out')->count());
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
        $out = ProcessEmail::where('direction', 'out')->sole();
        $this->assertSame($proposal->id, $out->proposal_id);
        $this->assertSame('Obrigada', $out->body_text, 'o enviado de um processo fica inteiro');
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
    // Leitura (scheduler): idempotente, avisos sem corpo, RGPD
    // ------------------------------------------------------------------

    public function test_reading_is_idempotent_by_message_id(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $mailbox = $this->connectMailbox($gc);
        $raw = $this->rawEmail(['subject' => 'Uma vez', 'message_id' => 'unico-1@fora.test']);
        $this->imap->deliver($gc->email, $raw);

        $this->poller()->pollMailbox($mailbox->id);
        $this->imap->deliver($gc->email, $raw);
        $this->due($mailbox);
        $this->poller()->pollMailbox($mailbox->id);
        // UIDVALIDITY nova: a pasta é relida pela janela; nada entra duas vezes,
        // e o índice passa a apontar para o UID novo (é por aí que se abre).
        $this->imap->resetUidValidity($gc->email, 'INBOX', 4242);
        $this->due($mailbox);
        $this->poller()->pollMailbox($mailbox->id);

        $row = ProcessEmail::sole();
        $this->assertSame(4242, (int) $row->uid_validity);
        $this->assertSame(1, DB::table('notifications')->where('type', MailboxNewEmailNotification::class)->count());
    }

    public function test_a_withdrawn_process_leaves_no_index_row_and_a_live_one_gets_the_email(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$withdrawn] = $this->creditProcess($gc, '5001');
        [$live] = $this->creditProcess($gc, '5002', 'Rui Costa', '123456789');
        $withdrawnId = \App\Services\BankEmailCorrelation::messageId($withdrawn);
        $liveId = \App\Services\BankEmailCorrelation::messageId($live);
        foreach ([[$withdrawn, $withdrawnId], [$live, $liveId]] as [$p, $id]) {
            ProposalEmailLog::create([
                'proposal_id' => $p->id, 'email_type_key' => 'documents_sent_to_bank', 'recipient_email' => 'simulacoes@bpi.test',
                'recipient_name' => 'BPI', 'subject' => '[LF]', 'message_id' => $id, 'context' => ['bank_name' => 'BPI'], 'sent_at' => now()->subDays(2),
            ]);
        }
        $withdrawn->update(['stage' => 'Recusado RGPD']);
        $mailbox = $this->connectMailbox($gc);

        // Só o retirado: nada, nem índice.
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] depois da retirada']));
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => 'Re: docs', 'in_reply_to' => $withdrawnId]));
        // O retirado E um vivo: liga ao vivo, nunca ao retirado.
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => 'Re: dois processos', 'in_reply_to' => $liveId, 'references' => '<' . $withdrawnId . '> <' . $liveId . '>']));
        // Um [LF-x] de um número que não existe: entra como índice.
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-99999] escrito à mão']));

        $this->poller()->pollMailbox($mailbox->id);

        $this->assertSame(0, ProcessEmail::where('proposal_id', $withdrawn->id)->count());
        $this->assertSame(['Re: dois processos'], ProcessEmail::where('proposal_id', $live->id)->pluck('subject')->all());
        $this->assertSame(['[LF-99999] escrito à mão'], ProcessEmail::whereNull('proposal_id')->pluck('subject')->all());
        $this->assertSame(2, ProcessEmail::count());
    }

    public function test_new_mail_rings_her_bell_grouped_by_sender_and_subject_without_the_body(): void
    {
        Mail::fake();
        Log::spy();
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $mailbox = $this->connectMailbox($gc);

        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => 'Antigo', 'date' => now()->subDays(3)->format(DATE_RFC2822)]));
        $this->imap->deliver($gc->email, $this->rawEmail(['from' => 'Banco BPI <gestor@bpi.test>', 'subject' => 'Simulação', 'body' => self::SECRET_BODY]));
        $this->imap->deliver($gc->email, $this->rawEmail(['from' => 'Banco BPI <gestor@bpi.test>', 'subject' => 'Re: Simulação', 'body' => self::SECRET_BODY]));
        $this->imap->deliver($gc->email, $this->rawEmail(['from' => 'Outra <outra@fora.test>', 'subject' => 'Almoço', 'body' => self::SECRET_BODY]));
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
        foreach ($bells as $bell) {
            $this->assertStringNotContainsString('555-CORPO-555', $bell->data);
        }
        Mail::assertNothingOutgoing();

        $this->due($mailbox);
        $this->imap->deliver($gc->email, $this->rawEmail(['from' => 'Banco BPI <gestor@bpi.test>', 'subject' => 'RE: Simulação', 'body' => self::SECRET_BODY]));
        $this->poller()->pollMailbox($mailbox->id);
        $this->assertSame(2, DB::table('notifications')->where('type', MailboxNewEmailNotification::class)->count());
        $bpi = json_decode(DB::table('notifications')->where('type', MailboxNewEmailNotification::class)->where('data', 'like', '%Banco BPI%')->value('data'), true);
        $this->assertSame(3, $bpi['data']['count']);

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

        $setting = $this->setting('mailbox_new_email');
        $this->assertTrue($setting->is_enabled);
        $this->assertFalse($setting->mail_enabled);
        $this->assertFalse($setting->push_enabled);

        $this->poller()->pollMailbox($mailbox->id);

        Notification::assertNothingSent();
        $this->assertSame(2, DB::table('notifications')->where('type', MailboxNewEmailNotification::class)->count());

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
            $html = (string) $n->toMail($gc)->render();
            $this->assertStringContainsString('Simulação', $html);
            $this->assertStringNotContainsString('555-CORPO-555', $html);

            return true;
        });

        $setting->update(['is_enabled' => false]);
        DB::table('notifications')->delete();
        $this->due($mailbox);
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => 'Silêncio']));
        $this->poller()->pollMailbox($mailbox->id);
        $this->assertSame(0, DB::table('notifications')->count());
    }

    // ------------------------------------------------------------------
    // Retenção do índice
    // ------------------------------------------------------------------

    public function test_disconnecting_forgets_the_index_and_its_bells_but_keeps_process_emails(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $this->connectMailbox($gc);
        $this->bellFor($gc, $this->indexed($gc));
        ProcessEmail::create([
            'proposal_id' => $proposal->id, 'user_id' => $gc->id, 'direction' => 'in', 'folder' => 'INBOX',
            'message_id_hash' => sha1('p'), 'subject' => '[LF-5001] x', 'body_text' => 'do processo', 'matched_by' => 'token', 'sent_at' => now(),
        ]);

        $this->actingAs($gc)->delete(route('process-email.disconnect'))->assertRedirect();

        $this->assertSame([$proposal->id], ProcessEmail::pluck('proposal_id')->all());
        $this->assertSame(0, $this->bells($gc));
    }

    public function test_the_prune_deletes_old_index_rows_and_their_bells_on_the_next_read(): void
    {
        config(['process_email.mailbox_retention_days' => 90]);
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);
        $this->bellFor($gc, $this->storeUnlinked($gc, ['subject' => 'Velho', 'sent_at' => now()->subDays(91)]));
        $this->bellFor($gc, $this->storeUnlinked($gc, ['subject' => 'Recente', 'sent_at' => now()->subDays(10)]));
        ProcessEmail::create([
            'proposal_id' => $proposal->id, 'user_id' => $gc->id, 'direction' => 'in', 'folder' => 'INBOX',
            'message_id_hash' => sha1('p'), 'subject' => 'Do processo', 'matched_by' => 'token', 'sent_at' => now()->subDays(200),
        ]);

        $this->poller()->pollMailbox($mailbox->id);

        $this->assertEqualsCanonicalizing(['Recente', 'Do processo'], ProcessEmail::pluck('subject')->all());
        $this->assertSame(1, $this->bells($gc));
    }

    public function test_the_daily_sweep_prunes_an_auth_failed_mailbox_the_poller_no_longer_reads(): void
    {
        config(['process_email.mailbox_retention_days' => 90]);
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $mailbox = $this->connectMailbox($gc);
        $mailbox->forceFill(['status' => UserMailbox::STATUS_AUTH_FAILED, 'next_poll_at' => null])->save();
        $this->bellFor($gc, $this->storeUnlinked($gc, ['subject' => 'Velho', 'sent_at' => now()->subDays(200)]));
        $this->bellFor($gc, $this->storeUnlinked($gc, ['subject' => 'Recente', 'sent_at' => now()->subDays(2)]));

        $this->artisan('process-email:poll')->assertSuccessful();
        $this->assertSame(2, ProcessEmail::count());

        $this->artisan('process-email:sweep-mailboxes')->assertSuccessful();

        $this->assertSame(['Recente'], ProcessEmail::pluck('subject')->all());
        $this->assertSame(1, $this->bells($gc));
        $this->assertSame(1, UserMailbox::count(), 'a caixa dela fica (só o prazo)');
    }

    public function test_the_daily_sweep_forgets_the_index_of_someone_who_lost_access_even_when_auth_failed(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);
        $mailbox->forceFill(['status' => UserMailbox::STATUS_AUTH_FAILED, 'next_poll_at' => null])->save();
        $this->bellFor($gc, $this->storeUnlinked($gc, ['subject' => 'Recente', 'sent_at' => now()->subDays(2)]));
        ProcessEmail::create([
            'proposal_id' => $proposal->id, 'user_id' => $gc->id, 'direction' => 'in', 'folder' => 'INBOX',
            'message_id_hash' => sha1('p'), 'subject' => 'Do processo', 'matched_by' => 'token', 'sent_at' => now(),
        ]);
        $gc->syncRoles(['Consultant']);

        $this->artisan('process-email:sweep-mailboxes')->assertSuccessful();

        $this->assertSame(['Do processo'], ProcessEmail::pluck('subject')->all());
        $this->assertSame(0, $this->bells($gc));
        $this->assertSame(0, UserMailbox::count(), 'a credencial de quem perdeu o acesso sai');
    }

    public function test_the_daily_sweep_forgets_index_rows_left_without_a_mailbox_and_survives_the_switch_off(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $other = $this->staff('CreditTeamManager', 'outra.gc@lfimovida.pt');
        $this->connectMailbox($other);
        $this->bellFor($gc, $this->storeUnlinked($gc, ['subject' => 'Órfão', 'sent_at' => now()->subDay()]));
        $this->storeUnlinked($other, ['subject' => 'Da outra', 'sent_at' => now()->subDay()]);

        config(['process_email.enabled' => false]);
        $this->artisan('process-email:sweep-mailboxes')->assertSuccessful();

        $this->assertSame(['Da outra'], ProcessEmail::pluck('subject')->all());
        $this->assertSame(0, $this->bells($gc));
        $this->assertSame(1, UserMailbox::count());
    }

    /**
     * The sweep only ever touches INDEX rows: a row the RGPD purge left
     * (purged_at, still on its process), or an unlinked row that carries a
     * body written by another flow, is never deleted by it. Neither the
     * withdrawal purge nor the second-holder purge unlinks: both keep
     * proposal_id (checked here on a real withdrawal-shaped row).
     */
    public function test_the_sweep_never_touches_rows_it_does_not_own(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $gc->syncRoles(['Consultant']); // perdeu o acesso: o caso mais agressivo
        $purged = ProcessEmail::create([
            'proposal_id' => $proposal->id, 'user_id' => $gc->id, 'direction' => 'in', 'folder' => 'INBOX',
            'message_id_hash' => sha1('purged'), 'subject' => '[conteúdo removido]', 'matched_by' => 'token', 'sent_at' => now()->subDays(400), 'purged_at' => now(),
        ]);
        $purgedUnlinked = $this->storeUnlinked($gc, ['subject' => 'Expurgado', 'purged_at' => now(), 'sent_at' => now()->subDays(400)]);
        $withBody = $this->storeUnlinked($gc, ['subject' => 'Com texto', 'body_text' => 'de outro fluxo', 'sent_at' => now()->subDays(400)]);
        $index = $this->storeUnlinked($gc, ['subject' => 'Índice', 'sent_at' => now()->subDays(400)]);

        $this->artisan('process-email:sweep-mailboxes')->assertSuccessful();

        $this->assertEqualsCanonicalizing([$purged->id, $purgedUnlinked->id, $withBody->id], ProcessEmail::pluck('id')->all());
        $this->assertNull(ProcessEmail::find($index->id));

        // The withdrawal purge keeps proposal_id (it anonymises, never unlinks).
        $src = file_get_contents(app_path('Services/RgpdConsentWithdrawalService.php'));
        $this->assertStringNotContainsString("'proposal_id' => null", $src);
        $this->assertStringNotContainsString('process_emails', file_get_contents(app_path('Services/SecondHolderService.php')));
    }

    // ------------------------------------------------------------------
    // Tamanho
    // ------------------------------------------------------------------

    public function test_a_process_over_its_attachment_cap_keeps_new_attachments_on_the_server(): void
    {
        Log::spy();
        config(['process_email.max_attachment_bytes_per_process' => 150]);
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] um', 'attachments' => [['a.pdf', 'application/pdf', $this->pdfBytes('A')]]]));
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] dois', 'attachments' => [['b.pdf', 'application/pdf', $this->pdfBytes('B')]]]));

        $this->poller()->pollMailbox($mailbox->id);

        $rows = ProcessEmailAttachment::orderBy('id')->get();
        $this->assertSame(['stored', 'refused'], $rows->pluck('status')->all());
        $this->assertSame('process_quota', $rows[1]->refusal_reason);
        $this->assertNull($rows[1]->path);
        $this->assertCount(1, Storage::disk('private')->allFiles(AttachmentStore::DIRECTORY . '/' . $proposal->id));
        Log::shouldHaveReceived('warning')->with('Anexo de email não guardado: o processo passou o limite de anexos', \Mockery::on(fn ($c) => $c['proposal_id'] === $proposal->id));
    }

    public function test_the_monthly_size_report_goes_to_the_webhook_with_numbers_only(): void
    {
        \Illuminate\Support\Facades\Http::fake(['discord.test/*' => \Illuminate\Support\Facades\Http::response('', 204)]);
        config(['process_email.size_report_webhook' => 'https://discord.test/api/webhooks/x']);
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $this->connectMailbox($gc);
        $this->storeUnlinked($gc, ['subject' => 'Joana Martins pessoal']);
        $linked = ProcessEmail::create([
            'proposal_id' => $proposal->id, 'user_id' => $gc->id, 'direction' => 'in', 'folder' => 'INBOX',
            'message_id_hash' => sha1('p'), 'subject' => 'x', 'body_text' => 'y', 'matched_by' => 'token', 'sent_at' => now(),
        ]);
        AttachmentStore::storeFor($linked, [['filename' => 'a.pdf', 'mime' => 'application/pdf', 'content' => $this->pdfBytes()]]);

        $this->travelTo(now()->setDay(15));
        $this->artisan('process-email:sweep-mailboxes')->assertSuccessful();
        \Illuminate\Support\Facades\Http::assertNothingSent();

        $this->artisan('process-email:sweep-mailboxes --report')->assertSuccessful();
        \Illuminate\Support\Facades\Http::assertSent(function ($request) {
            $content = $request['content'];

            return str_contains($content, '1 linhas de índice') && str_contains($content, '1 emails de processo guardados com texto')
                && ! str_contains($content, 'Joana');
        });
    }

    // ------------------------------------------------------------------
    // IDOR
    // ------------------------------------------------------------------

    public function test_another_gestora_gets_404_on_her_live_attachment_link_and_forward(): void
    {
        $a = $this->staff('CreditTeamManager', 'gc.a@lfimovida.pt');
        $b = $this->staff('CreditTeamManager', 'gc.b@lfimovida.pt');
        [$bProcess] = $this->creditProcess($b, '7001');
        $this->connectMailbox($a);
        $this->connectMailbox($b);
        $email = $this->indexed($a, ['subject' => 'Privado de A', 'attachments' => [['doc.pdf', 'application/pdf', $this->pdfBytes()]]]);
        $live = route('process-email.live-attachment', ['emailId' => $email->id, 'index' => 0]);

        // Âncora: a dona abre o anexo do servidor.
        $this->actingAs($a)->get($live)->assertOk();

        $this->actingAs($b)->get($live)->assertNotFound();
        $this->actingAs($b)->get(route('process-email.inbox', ['email' => $email->id]))->assertInertia(fn (Assert $page) => $page->where('selected', null));
        $this->actingAs($b)->post(route('process-email.link', ['emailId' => $email->id]), ['proposal_id' => $bProcess->id])->assertNotFound();
        $this->actingAs($b)->postJson(route('process-email.send'), ['mode' => 'forward', 'email_id' => $email->id, 'to' => ['fora@fora.test'], 'body' => 'x'])->assertNotFound();

        $this->assertNull($email->fresh()->proposal_id);
        $this->assertSame([], $this->smtp->sent());
    }

    public function test_another_gestora_gets_404_on_a_stored_attachment_of_her_process_email(): void
    {
        $a = $this->staff('CreditTeamManager', 'gc.a@lfimovida.pt');
        $b = $this->staff('CreditTeamManager', 'gc.b@lfimovida.pt');
        [$proposal] = $this->creditProcess($a, '5001');
        $this->connectMailbox($a);
        $this->connectMailbox($b);
        $email = ProcessEmail::create([
            'proposal_id' => $proposal->id, 'user_id' => $a->id, 'direction' => 'in', 'folder' => 'INBOX',
            'message_id_hash' => sha1('a1'), 'subject' => 'x', 'body_text' => 'y', 'matched_by' => 'token', 'sent_at' => now(),
        ]);
        AttachmentStore::storeFor($email, [['filename' => 'a.pdf', 'mime' => 'application/pdf', 'content' => $this->pdfBytes()]]);
        $attachment = ProcessEmailAttachment::sole();

        $this->actingAs($a)->get(route('process-email.attachment', ['attachmentId' => $attachment->id]))->assertOk();
        $this->actingAs($b)->get(route('process-email.attachment', ['attachmentId' => $attachment->id]))->assertNotFound();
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
        $this->assertSame(['IRS.pdf'], $sentNames);
        $this->assertSame($sentNames, ProcessEmailAttachment::where('process_email_id', $out->id)->pluck('original_name')->all());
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
        $personal = $this->indexed($gc);

        $this->actingAs($gc)->get(route('process-email.inbox', ['email' => $processEmail->id]))
            ->assertInertia(fn (Assert $page) => $page->where('send.allowed', false)->where('selected.send.allowed', true));
        $this->actingAs($gc)->get(route('process-email.inbox', ['email' => $personal->id]))
            ->assertInertia(fn (Assert $page) => $page->where('selected.send.allowed', false));

        $this->actingAs($gc)->postJson(route('process-email.send'), ['mode' => 'reply', 'email_id' => $processEmail->id, 'to' => ['gestor@bpi.test'], 'body' => 'ok'])->assertOk();
        $this->actingAs($gc)->postJson(route('process-email.send'), ['mode' => 'reply', 'email_id' => $personal->id, 'to' => ['amigo@fora.test'], 'body' => 'ok'])->assertStatus(422);

        $this->setting('process_email_reply')->update(['is_enabled' => false]);
        $this->actingAs($gc)->get(route('process-email.inbox', ['email' => $processEmail->id]))
            ->assertInertia(fn (Assert $page) => $page->where('selected.send.allowed', false));
    }

    // ------------------------------------------------------------------
    // Ronda 4 (revisão da ronda 3)
    // ------------------------------------------------------------------

    public function test_unlinking_also_deletes_the_ai_summary_made_from_that_text(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $this->connectMailbox($gc);
        $email = $this->indexed($gc, ['subject' => 'IRS', 'body' => 'Rendimento de 30 mil']);
        $this->actingAs($gc)->post(route('process-email.link', ['emailId' => $email->id]), ['proposal_id' => $proposal->id])->assertSessionHasNoErrors();
        $day = $email->fresh()->sent_at->toDateString();
        \App\Models\ProcessEmailSummary::create(['proposal_id' => $proposal->id, 'day' => $day, 'summary' => 'O cliente declarou 30 mil.', 'email_count' => 1, 'last_email_id' => $email->id]);
        // Âncora: o resumo de OUTRO dia fica.
        \App\Models\ProcessEmailSummary::create(['proposal_id' => $proposal->id, 'day' => now()->subDays(5)->toDateString(), 'summary' => 'outro dia', 'email_count' => 1, 'last_email_id' => 1]);

        $this->actingAs($gc)->post(route('process-email.unlink', ['emailId' => $email->id]))->assertSessionHasNoErrors();

        $this->assertSame(['outro dia'], \App\Models\ProcessEmailSummary::pluck('summary')->all());
    }

    public function test_a_uidvalidity_change_never_shows_another_message_even_without_a_message_id(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $mailbox = $this->connectMailbox($gc);
        // Sem Message-ID: o hash é o da posição, e só o UIDVALIDITY a protege.
        $raw = "From: Amigo <amigo@fora.test>\r\nTo: {$gc->email}\r\nSubject: Sem id\r\nDate: " . now()->format(DATE_RFC2822) . "\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nTexto do primeiro\r\n";
        $this->imap->deliver($gc->email, $raw);
        $this->poller()->pollMailbox($mailbox->id);
        $email = ProcessEmail::sole();

        // A pasta é recriada no servidor: o mesmo UID passa a ser outra mensagem.
        $this->imap->accounts[mb_strtolower($gc->email)]['folders']['INBOX']['messages'][$email->imap_uid] =
            "From: Outro <outro@fora.test>\r\nTo: {$gc->email}\r\nSubject: Outra\r\nContent-Type: text/plain\r\n\r\nTexto de outra mensagem\r\n";
        $this->imap->resetUidValidity($gc->email, 'INBOX', 9999);

        $this->actingAs($gc)->get(route('process-email.inbox', ['email' => $email->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('selected.live_error', 'A pasta deste email mudou no servidor. Tenta daqui a um minuto.')
                ->where('selected.body', ''));
    }

    public function test_a_refused_password_on_a_live_read_counts_like_the_poller_and_stops_retrying(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $mailbox = $this->connectMailbox($gc);
        $email = $this->indexed($gc, ['subject' => 'Ler']);
        $this->imap->setPassword($gc->email, 'mudou-no-servidor');

        $this->actingAs($gc)->get(route('process-email.inbox', ['email' => $email->id]))
            ->assertInertia(fn (Assert $page) => $page->where('selected.live_error', 'O servidor de email recusou a palavra-passe. Volta a ligar a caixa.'));
        $mailbox->refresh();
        $this->assertSame(1, (int) $mailbox->consecutive_failures);
        $this->assertSame('auth', $mailbox->last_error_code);
        // LF-100521: à primeira recusa a caixa para (MAX_AUTH_FAILURES = 1),
        // como no poller: fica à espera de voltar a ser ligada.
        $this->assertSame(UserMailbox::STATUS_AUTH_FAILED, $mailbox->status);
        $this->assertNull($mailbox->next_poll_at);
        $opens = $this->imap->opens;

        // Clicar outra vez não tenta entrar.
        $this->actingAs($gc)->get(route('process-email.inbox', ['email' => $email->id]))
            ->assertInertia(fn (Assert $page) => $page->where('selected.live_error', fn ($m) => is_string($m) && str_contains($m, 'palavra-passe')));
        $this->assertSame($opens, $this->imap->opens);
    }

    public function test_the_live_read_has_one_deadline_for_the_whole_session(): void
    {
        $client = new \App\Services\ProcessEmail\ImapClient('mail.test', 993, true, 10, 1024, microtime(true) - 1);
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, "* OK pronto\r\n");
        rewind($stream);
        (new \ReflectionProperty($client, 'stream'))->setValue($client, $stream);

        try {
            (new \ReflectionMethod($client, 'readLine'))->invoke($client);
            $this->fail('passada a hora-limite, não se lê mais nada');
        } catch (\App\Services\ProcessEmail\MailboxException $e) {
            $this->assertSame(\App\Services\ProcessEmail\MailboxException::CONNECTION, $e->kind);
        }

        // E a leitura na hora põe-na (e tira-a no fim).
        config(['process_email.live_deadline' => null]);
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $mailbox = $this->connectMailbox($gc);
        $seen = null;
        $this->app->instance(\App\Services\ProcessEmail\MailboxConnector::class, new class($this->imap, $seen) implements \App\Services\ProcessEmail\MailboxConnector {
            public function __construct(private $inner, public &$seen) {}
            public function open(string $email, string $password): \App\Services\ProcessEmail\MailboxSession
            {
                $this->seen = config('process_email.live_deadline');

                return $this->inner->open($email, $password);
            }
        });
        $email = $this->indexed($gc, ['subject' => 'Ler']);
        $this->app->make(\App\Services\ProcessEmail\MailboxLiveReader::class)->read($mailbox, $email);
        $this->assertIsFloat($seen);
        $this->assertLessThanOrEqual(microtime(true) + \App\Services\ProcessEmail\MailboxLiveReader::LIVE_TIMEOUT_SECONDS, $seen);
        $this->assertNull(config('process_email.live_deadline'));
    }

    public function test_an_empty_webhook_sends_nothing_and_logs_nothing(): void
    {
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake();
        Log::spy();
        config(['process_email.size_report_webhook' => '']);

        $this->artisan('process-email:sweep-mailboxes --report')->assertSuccessful();

        \Illuminate\Support\Facades\Http::assertNothingSent();
        Log::shouldNotHaveReceived('warning');
    }

    /**
     * Os dois agendamentos e as variáveis dos dois PRs que mexeram nos mesmos
     * sítios (#574 e #575): perder um num merge fica vermelho.
     */
    public function test_both_the_sweep_and_the_dev_autolink_stay_scheduled_and_configured(): void
    {
        $flat = fn (string $file) => preg_replace('/\s+/', '', file_get_contents(base_path($file)));

        $console = $flat('routes/console.php');
        $this->assertStringContainsString("Schedule::command('process-email:sweep-mailboxes')->dailyAt(", $console);
        $this->assertStringContainsString("Schedule::command('process-email:dev-autolink')->hourly()", $console);
        $this->assertStringContainsString("->when(fn()=>(bool)config('process_email.dev_autolink'));", $console);

        $compose = file_get_contents(base_path('docker-compose.yml'));
        foreach (['PROCESS_EMAIL_DEV_AUTOLINK', 'PROCESS_EMAIL_MAILBOX_RETENTION_DAYS', 'PROCESS_EMAIL_MAX_ATTACHMENT_BYTES_PER_PROCESS', 'PROCESS_EMAIL_SIZE_REPORT_WEBHOOK'] as $var) {
            $this->assertSame(2, substr_count($compose, "{$var}: \${{$var}}"), "{$var} no app e no scheduler");
        }
        $this->assertStringContainsString('process-email:dev-autolink', file_get_contents(base_path('docker/entrypoint.sh')));
        $this->assertArrayHasKey('dev_autolink', config('process_email'));
        $this->assertArrayHasKey('mailbox_retention_days', config('process_email'));
    }
}

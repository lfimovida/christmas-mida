<?php

namespace Tests\Feature;

use App\Models\ProcessEmail;
use App\Models\ProcessEmailAttachment;
use App\Models\ProposalBankResponse;
use App\Models\ProposalEmailLog;
use App\Models\UserMailbox;
use App\Notifications\MailboxConnectionFailedNotification;
use App\Services\ProcessEmail\AttachmentStore;
use App\Services\ProcessEmail\MailboxException;
use App\Services\ProcessEmail\MailboxPoller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-100372 — a leitura das caixas: só entram emails de processos que a dona
 * da caixa gere, o resto nunca é descarregado, e as falhas param antes de
 * bloquear a conta.
 */
class ProcessEmailPollerTest extends TestCase
{
    use MakesProcessEmailFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        Storage::fake('private');
    }

    /** A vez da caixa chegou (pela base de dados: o modelo em memória não grava um valor igual). */
    private function due(UserMailbox $mailbox): void
    {
        DB::table('user_mailboxes')->where('id', $mailbox->id)->update(['next_poll_at' => now()->subMinute()]);
    }

    private function poller(): MailboxPoller
    {
        return $this->app->make(MailboxPoller::class);
    }

    public function test_only_process_emails_enter_and_the_rest_is_never_downloaded(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);

        $personal = $this->imap->deliver($gc->email, $this->rawEmail(['subject' => 'Jantar de sexta', 'body' => 'privado']));
        $process = $this->imap->deliver($gc->email, $this->rawEmail([
            'subject'     => 'RE: [LF-5001] Pedido de simulação',
            'body'        => 'Segue a FINE.',
            'attachments' => [['FINE.pdf', 'application/pdf', $this->pdfBytes()], ['setup.exe', 'application/pdf', "MZ\x90binary"]],
        ]));

        $result = $this->poller()->pollMailbox($mailbox->id);

        $this->assertSame(['ok' => true, 'stored' => 1], $result);
        $email = ProcessEmail::sole();
        $this->assertSame($proposal->id, $email->proposal_id);
        $this->assertSame('in', $email->direction);
        $this->assertSame('token', $email->matched_by);
        $this->assertSame('Segue a FINE.', $email->body_text);

        // O email pessoal só foi visto pelos cabeçalhos; o corpo nunca foi pedido.
        $this->assertSame([$process], array_column($this->imap->rawFetches, 'uid'));
        $this->assertContains($personal, $this->imap->headerFetches[0]['uids']);
        $this->assertSame(0, ProcessEmail::where('subject', 'like', '%Jantar%')->count());

        // O PDF guardado cifrado no disco privado; o executável recusado, sem ficheiro.
        $stored = ProcessEmailAttachment::where('status', 'stored')->sole();
        $this->assertSame('application/pdf', $stored->mime);
        $this->assertNotSame($this->pdfBytes(), Storage::disk('private')->get($stored->path));
        $this->assertSame($this->pdfBytes(), Crypt::decrypt(Storage::disk('private')->get($stored->path)));
        $refused = ProcessEmailAttachment::where('status', 'refused')->sole();
        $this->assertSame('executable', $refused->refusal_reason);
        $this->assertNull($refused->path);
        $this->assertCount(1, Storage::disk('private')->allFiles(AttachmentStore::DIRECTORY));
    }

    public function test_reading_is_incremental_by_uid(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);

        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] primeiro']));
        $this->poller()->pollMailbox($mailbox->id);
        $this->assertSame(1, ProcessEmail::count());
        $this->assertSame(1, $mailbox->fresh()->folders['INBOX']['last_uid']);

        $this->due($mailbox);
        $second = $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] segundo']));
        $this->imap->headerFetches = [];
        $this->poller()->pollMailbox($mailbox->id);

        $this->assertSame(2, ProcessEmail::count());
        $inboxFetches = array_values(array_filter($this->imap->headerFetches, fn ($f) => $f['folder'] === 'INBOX'));
        $this->assertSame([[$second]], array_column($inboxFetches, 'uids'));
    }

    public function test_a_token_for_a_process_she_does_not_manage_is_ignored(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $other = $this->staff('CreditTeamManager', 'outra.gc@lfimovida.pt');
        [$mine] = $this->creditProcess($gc, '5001');
        [$theirs] = $this->creditProcess($other, '6002', 'Rui Costa', '123456789');
        $mailbox = $this->connectMailbox($gc);

        // Âncora: o token do processo dela entra.
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] ok']));
        // Um assunto forjado com o número do processo de OUTRA gestora.
        $forged = $this->imap->deliver($gc->email, $this->rawEmail(['subject' => 'Re: [LF-6002] documentos', 'body' => 'NIF do Rui']));

        $this->poller()->pollMailbox($mailbox->id);

        $this->assertSame([$mine->id], ProcessEmail::pluck('proposal_id')->all());
        $this->assertSame(0, ProcessEmail::where('proposal_id', $theirs->id)->count());
        $this->assertNotContains($forged, array_column($this->imap->rawFetches, 'uid'));
    }

    public function test_a_reply_to_our_message_id_matches_even_without_the_token_but_a_lookalike_id_does_not(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);

        DB::table('proposal_email_logs')->insert([
            'proposal_id' => $proposal->id, 'email_type_key' => 'documents_sent_to_bank',
            'recipient_email' => 'simulacoes@bpi.test', 'recipient_name' => 'BPI', 'subject' => '[LF-5001] Documentação',
            'message_id' => 'lf.' . $proposal->id . '.abcdefghijklmnopqrstuvwx@lfimovida.pt',
            'context' => json_encode(['bank_name' => 'BPI']), 'sent_at' => now()->subDay(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->imap->deliver($gc->email, $this->rawEmail([
            'subject' => 'Resposta do banco', 'in_reply_to' => 'lf.' . $proposal->id . '.abcdefghijklmnopqrstuvwx@lfimovida.pt',
        ]));
        // O mesmo formato, com o id do processo lá dentro, mas que nós nunca
        // escrevemos: não casa (ler o id do Message-ID seria forjável).
        $this->imap->deliver($gc->email, $this->rawEmail([
            'subject' => 'Falso', 'in_reply_to' => 'lf.' . $proposal->id . '.zzzzzzzzzzzzzzzzzzzzzzzz@lfimovida.pt',
        ]));

        $this->poller()->pollMailbox($mailbox->id);

        $email = ProcessEmail::sole();
        $this->assertSame('Resposta do banco', $email->subject);
        $this->assertSame('reply', $email->matched_by);
    }

    public function test_a_bank_reply_marks_the_bank_as_responded_but_a_webmail_sender_does_not(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);
        foreach (['BPI' => 'simulacoes@bpi.test', 'CGD' => 'credito@cgd.test'] as $bank => $address) {
            ProposalEmailLog::create([
                'proposal_id' => $proposal->id, 'email_type_key' => 'documents_sent_to_bank',
                'recipient_email' => $address, 'recipient_name' => $bank, 'subject' => '[LF-5001]',
                'context' => ['bank_name' => $bank], 'sent_at' => now()->subDays(2),
            ]);
        }

        $this->imap->deliver($gc->email, $this->rawEmail(['from' => 'Gestor <gestor@bpi.test>', 'subject' => 'Re: [LF-5001] FINE']));
        $this->imap->deliver($gc->email, $this->rawEmail(['from' => 'Alguem <cgd.falso@gmail.com>', 'subject' => 'Re: [LF-5001] sou a CGD']));

        $this->poller()->pollMailbox($mailbox->id);

        $this->assertSame(['BPI'], ProposalBankResponse::whereNotNull('responded_at')->pluck('bank_name')->all());
        $this->assertSame('BPI', ProcessEmail::where('from_email', 'gestor@bpi.test')->value('bank_name'));
        $this->assertNull(ProcessEmail::where('from_email', 'cgd.falso@gmail.com')->value('bank_name'));
        $this->assertNull(ProposalBankResponse::where('bank_name', 'BPI')->value('responded_by'));
    }

    public function test_the_same_message_in_inbox_and_sent_is_stored_once_as_hers(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);

        $raw = $this->rawEmail(['from' => 'GC <gc.teste@lfimovida.pt>', 'to' => 'gestor@bpi.test, gc.teste@lfimovida.pt', 'subject' => '[LF-5001] envio', 'message_id' => 'dup-1@lfimovida.pt']);
        $this->imap->deliver($gc->email, $raw, 'INBOX');
        $this->imap->deliver($gc->email, $raw, 'Sent');

        $this->poller()->pollMailbox($mailbox->id);

        $email = ProcessEmail::sole();
        $this->assertSame('out', $email->direction);
        $this->assertNotNull($email->read_at);
    }

    public function test_a_withdrawn_process_receives_nothing(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        [$live] = $this->creditProcess($gc, '5002', 'Rui Costa', '123456789');
        $proposal->update(['stage' => 'Recusado RGPD']);
        $mailbox = $this->connectMailbox($gc);

        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5002] ok']));
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] depois da retirada', 'attachments' => [['a.pdf', 'application/pdf', $this->pdfBytes()]]]));

        $this->poller()->pollMailbox($mailbox->id);

        $this->assertSame([$live->id], ProcessEmail::pluck('proposal_id')->all());
        $this->assertSame([], Storage::disk('private')->allFiles(AttachmentStore::DIRECTORY . '/' . $proposal->id));
    }

    public function test_auth_failures_back_off_then_stop_and_alert_her_once(): void
    {
        Notification::fake();
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $mailbox = $this->connectMailbox($gc);
        $this->imap->setPassword($gc->email, 'mudou-no-servidor');

        $this->poller()->pollMailbox($mailbox->id);
        $mailbox->refresh();
        $this->assertSame(UserMailbox::STATUS_ACTIVE, $mailbox->status);
        $this->assertSame(1, $mailbox->consecutive_failures);
        $this->assertTrue($mailbox->next_poll_at->between(now()->addMinutes(9), now()->addMinutes(11)));
        Notification::assertNothingSent();

        // Antes da hora marcada, não tenta de novo.
        $opens = $this->imap->opens;
        $this->assertNull($this->poller()->pollMailbox($mailbox->id));
        $this->assertSame($opens, $this->imap->opens);

        foreach ([2, 3] as $attempt) {
            $this->due($mailbox);
            $this->poller()->pollMailbox($mailbox->id);
        }
        $mailbox->refresh();
        $this->assertSame(UserMailbox::STATUS_AUTH_FAILED, $mailbox->status);
        $this->assertNull($mailbox->next_poll_at);
        Notification::assertSentToTimes($gc, MailboxConnectionFailedNotification::class, 1);

        // Parada: o cron já não lhe toca.
        $opens = $this->imap->opens;
        $this->poller()->pollDue();
        $this->assertSame($opens, $this->imap->opens);
    }

    public function test_the_alert_obeys_the_email_settings_switch(): void
    {
        Notification::fake();
        DB::table('email_notification_settings')
            ->where('email_notification_type_id', DB::table('email_notification_types')->where('key', 'mailbox_connection_failed')->value('id'))
            ->update(['is_enabled' => false]);
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $mailbox = $this->connectMailbox($gc);
        DB::table('user_mailboxes')->where('id', $mailbox->id)->update(['password' => 'nao-decifra']);

        $this->poller()->pollMailbox($mailbox->id);

        // Uma palavra-passe que já não se decifra pára logo (só ela a resolve).
        $this->assertSame(UserMailbox::STATUS_AUTH_FAILED, $mailbox->fresh()->status);
        $this->assertSame(MailboxException::CREDENTIAL, $mailbox->fresh()->last_error_code);
        Notification::assertNothingSent();
    }

    public function test_connection_failures_back_off_without_alerting(): void
    {
        Notification::fake();
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $mailbox = $this->connectMailbox($gc);
        $this->imap->failWith = MailboxException::CONNECTION;

        for ($i = 0; $i < 6; $i++) {
            $this->due($mailbox);
            $this->poller()->pollMailbox($mailbox->id);
        }

        $mailbox->refresh();
        $this->assertSame(UserMailbox::STATUS_ACTIVE, $mailbox->status);
        $this->assertSame(6, $mailbox->consecutive_failures);
        $this->assertTrue($mailbox->next_poll_at->between(now()->addMinutes(59), now()->addMinutes(61)));
        Notification::assertNothingSent();

        // Volta a ligar: tudo limpo.
        $this->imap->failWith = null;
        $this->due($mailbox);
        $this->poller()->pollMailbox($mailbox->id);
        $this->assertSame(0, $mailbox->fresh()->consecutive_failures);
        $this->assertNull($mailbox->fresh()->last_error_code);
    }

    public function test_a_mailbox_whose_owner_left_credit_management_is_not_read(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] x']));
        $gc->syncRoles(['Consultant']);

        $this->poller()->pollMailbox($mailbox->id);

        $this->assertSame(0, $this->imap->opens);
        $this->assertSame(0, ProcessEmail::count());
    }
}

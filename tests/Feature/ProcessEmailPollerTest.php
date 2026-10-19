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

    /**
     * LF-100454: a caixa inteira entra (a página Email mostra-a), mas só o
     * email de um processo dela fica LIGADO ao processo; o pessoal fica sem
     * processo, só para ela.
     */
    public function test_only_process_emails_enter_a_process_and_the_rest_stays_in_her_mailbox(): void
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

        $this->assertSame(['ok' => true, 'stored' => 2], $result); // o do processo + a linha de índice
        $email = ProcessEmail::whereNotNull('proposal_id')->sole();
        $this->assertSame($proposal->id, $email->proposal_id);
        $this->assertSame('in', $email->direction);
        $this->assertSame('token', $email->matched_by);
        $this->assertSame('Segue a FINE.', $email->body_text);

        // O email pessoal entra na caixa dela, sem processo.
        $this->assertSame(0, ProcessEmail::whereNotNull('proposal_id')->where('subject', 'like', '%Jantar%')->count());
        $mine = ProcessEmail::whereNull('proposal_id')->sole();
        $this->assertSame('Jantar de sexta', $mine->subject);
        $this->assertSame($gc->id, $mine->user_id);
        $this->assertNull($mine->matched_by);
        // Só como índice (regra do André, 07/10): o corpo nunca foi pedido.
        $this->assertNull($mine->body_text);
        $this->assertSame([$process], array_column($this->imap->rawFetches, 'uid'));
        $this->assertContains($personal, $this->imap->headerFetches[0]['uids']);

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
        $this->assertSame(1, ProcessEmail::whereNotNull('proposal_id')->count());
        $this->assertSame(1, $mailbox->fresh()->folders['INBOX']['last_uid']);

        $this->due($mailbox);
        $second = $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] segundo']));
        $this->imap->headerFetches = [];
        $this->poller()->pollMailbox($mailbox->id);

        $this->assertSame(2, ProcessEmail::whereNotNull('proposal_id')->count());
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

        $this->assertSame([$mine->id], ProcessEmail::whereNotNull('proposal_id')->pluck('proposal_id')->all());
        $this->assertSame(0, ProcessEmail::whereNotNull('proposal_id')->where('proposal_id', $theirs->id)->count());
        // Entra na caixa dela, mas sem processo (nem no dela nem no da outra).
        $this->assertNull(ProcessEmail::where('subject', 'like', '%6002%')->sole()->proposal_id);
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

        $email = ProcessEmail::whereNotNull('proposal_id')->sole();
        $this->assertSame('Resposta do banco', $email->subject);
        $this->assertSame('reply', $email->matched_by);
    }

    public function test_a_bank_reply_marks_the_bank_as_responded_but_not_spoofs_bounces_or_old_mail(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);
        $ids = [];
        foreach (['BPI' => 'simulacoes@bpi.test', 'CGD' => 'credito@cgd.test', 'NB' => 'credito@nb.test', 'SANT' => 'credito@sant.test'] as $bank => $address) {
            $ids[$bank] = 'lf.' . $proposal->id . '.' . str_pad(strtolower($bank), 24, 'x') . '@lfimovida.pt';
            ProposalEmailLog::create([
                'proposal_id' => $proposal->id, 'email_type_key' => 'documents_sent_to_bank',
                'recipient_email' => $address, 'recipient_name' => $bank, 'subject' => '[LF-5001]',
                'message_id' => $ids[$bank], 'context' => ['bank_name' => $bank], 'sent_at' => now()->subDays(2),
            ]);
        }

        // Âncora: o gestor do BPI responde ao nosso email.
        $this->imap->deliver($gc->email, $this->rawEmail(['from' => 'Gestor <gestor@bpi.test>', 'subject' => 'Re: FINE', 'in_reply_to' => $ids['BPI']]));
        // Webmail a fingir ser a CGD, com o token no assunto.
        $this->imap->deliver($gc->email, $this->rawEmail(['from' => 'Alguem <cgd.falso@gmail.com>', 'subject' => 'Re: [LF-5001] sou a CGD', 'in_reply_to' => $ids['CGD']]));
        // O domínio certo mas só pelo token (sem o nosso Message-ID): texto que qualquer um escreve.
        $this->imap->deliver($gc->email, $this->rawEmail(['from' => 'x <x@cgd.test>', 'subject' => 'Re: [LF-5001] ok']));
        // Aviso de não entrega do Exchange do Novo Banco, a responder ao nosso email.
        $this->imap->deliver($gc->email, "Auto-Submitted: auto-replied\r\n" . $this->rawEmail(['from' => 'MicrosoftExchange <postmaster@nb.test>', 'subject' => 'Undeliverable: [LF-5001] Documentação', 'in_reply_to' => $ids['NB']]));
        // Uma resposta do Santander de ANTES do último pedido a esse banco.
        $this->imap->deliver($gc->email, $this->rawEmail(['from' => 'g <g@sant.test>', 'subject' => 'Re: antigo', 'in_reply_to' => $ids['SANT'], 'date' => now()->subDays(3)->format(DATE_RFC2822)]));

        $this->poller()->pollMailbox($mailbox->id);

        $this->assertSame(5, ProcessEmail::whereNotNull('proposal_id')->count());
        $this->assertSame(['BPI'], ProposalBankResponse::whereNotNull('responded_at')->pluck('bank_name')->all());
        $this->assertSame('BPI', ProcessEmail::whereNotNull('proposal_id')->where('from_email', 'gestor@bpi.test')->value('bank_name'));
        $this->assertNull(ProcessEmail::whereNotNull('proposal_id')->where('from_email', 'cgd.falso@gmail.com')->value('bank_name'));
        $this->assertNull(ProposalBankResponse::where('bank_name', 'BPI')->value('responded_by'));
    }

    /**
     * LF-100448 — a client answering a process note by email: no token in the
     * subject, only our Message-ID in In-Reply-To. It must land in the process,
     * and never count as a bank's answer, even when the client's own address
     * is at the domain of a bank this process contacted.
     */
    public function test_a_reply_to_a_note_email_lands_in_the_process_and_never_marks_a_bank(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);

        ProposalEmailLog::create([
            'proposal_id' => $proposal->id, 'email_type_key' => 'documents_sent_to_bank',
            'recipient_email' => 'simulacoes@bpi.test', 'recipient_name' => 'BPI', 'subject' => '[LF-5001]',
            'context' => ['bank_name' => 'BPI'], 'sent_at' => now()->subDays(2),
        ]);
        $noteId = 'lf.' . $proposal->id . '.notenotenotenotenotenote@lfimovida.pt';
        ProposalEmailLog::create([
            'proposal_id' => $proposal->id, 'email_type_key' => \App\Http\Controllers\ProcessManagementController::PROCESS_NOTE_EMAIL_TYPE,
            'recipient_email' => 'joana.martins@cliente.test', 'recipient_name' => 'Joana Martins',
            'subject' => 'Nova nota no seu processo de crédito 5001',
            'message_id' => $noteId, 'context' => ['body_preview' => 'Falta o recibo.'], 'sent_at' => now()->subDay(),
        ]);

        // The client works at the bank: her address is at the BPI's domain.
        $this->imap->deliver($gc->email, $this->rawEmail([
            'from' => 'Joana <joana@bpi.test>', 'subject' => 'Re: Nova nota no seu processo de crédito 5001',
            'body' => 'Envio amanhã.', 'in_reply_to' => $noteId,
        ]));

        $this->poller()->pollMailbox($mailbox->id);

        $email = ProcessEmail::whereNotNull('proposal_id')->sole();
        $this->assertSame($proposal->id, $email->proposal_id);
        $this->assertSame('reply', $email->matched_by);
        $this->assertNull($email->bank_name);
        $this->assertSame(0, ProposalBankResponse::whereNotNull('responded_at')->count());
    }

    /**
     * LF-100448 review — the same client, one reply later: she now answers the
     * GC's own email (stored from her mailbox), so the reply quotes no log row.
     * Being a holder, she still never counts as the bank she works at.
     */
    public function test_a_holder_at_a_banks_domain_never_marks_the_bank_later_in_the_conversation(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal, $holder] = $this->creditProcess($gc, '5001');
        $holder->forceFill(['email' => 'joana@bpi.test'])->save();
        $mailbox = $this->connectMailbox($gc);

        ProposalEmailLog::create([
            'proposal_id' => $proposal->id, 'email_type_key' => 'documents_sent_to_bank',
            'recipient_email' => 'simulacoes@bpi.test', 'recipient_name' => 'BPI', 'subject' => '[LF-5001]',
            'context' => ['bank_name' => 'BPI'], 'sent_at' => now()->subDays(2),
        ]);
        $gcReply = 'resposta.da.gc@lfimovida.pt';
        ProcessEmail::create([
            'proposal_id' => $proposal->id, 'user_id' => $gc->id, 'direction' => 'out', 'folder' => 'Sent',
            'message_id' => $gcReply, 'message_id_hash' => ProcessEmail::hashMessageId($gcReply),
            'from_email' => 'gc.teste@lfimovida.pt', 'to' => [['email' => 'joana@bpi.test', 'name' => null]],
            'subject' => 'Re: Nova nota no seu processo de crédito 5001', 'body_text' => 'Obrigada.',
            'matched_by' => 'reply', 'sent_at' => now()->subHours(3),
        ]);

        $this->imap->deliver($gc->email, $this->rawEmail([
            'from' => 'Joana <joana@bpi.test>', 'subject' => 'Re: Re: Nova nota no seu processo de crédito 5001',
            'body' => 'Mais uma coisa.', 'in_reply_to' => $gcReply,
        ]));

        $this->poller()->pollMailbox($mailbox->id);

        $email = ProcessEmail::whereNotNull('proposal_id')->where('direction', 'in')->sole();
        $this->assertSame($proposal->id, $email->proposal_id);
        $this->assertNull($email->bank_name);
        $this->assertSame(0, ProposalBankResponse::whereNotNull('responded_at')->count());
    }

    public function test_a_daily_reminder_after_the_bank_reply_does_not_stop_it_counting(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);
        $id = 'lf.' . $proposal->id . '.bbbbbbbbbbbbbbbbbbbbbbbb@lfimovida.pt';
        ProposalEmailLog::create([
            'proposal_id' => $proposal->id, 'email_type_key' => 'documents_sent_to_bank',
            'recipient_email' => 'simulacoes@bpi.test', 'recipient_name' => 'BPI', 'subject' => '[LF-5001]',
            'message_id' => $id, 'context' => ['bank_name' => 'BPI'], 'sent_at' => now()->subDays(3),
        ]);
        // O lembrete desta manhã, já depois de o banco ter respondido ontem.
        ProposalEmailLog::create([
            'proposal_id' => $proposal->id, 'email_type_key' => 'documents_sent_to_bank',
            'recipient_email' => 'simulacoes@bpi.test', 'recipient_name' => 'BPI', 'subject' => '[LF-5001] Lembrete',
            'context' => ['bank_name' => 'BPI', 'daily_reminder' => true], 'sent_at' => now()->subHour(),
        ]);
        $this->imap->deliver($gc->email, $this->rawEmail(['from' => 'g@bpi.test', 'subject' => 'Re: x', 'in_reply_to' => $id, 'date' => now()->subDay()->format(DATE_RFC2822)]));

        $this->poller()->pollMailbox($mailbox->id);

        $this->assertSame(['BPI'], ProposalBankResponse::whereNotNull('responded_at')->pluck('bank_name')->all());
    }

    public function test_an_oversized_message_keeps_its_date_and_an_auto_reply_does_not_mark_the_bank(): void
    {
        config(['process_email.max_message_bytes' => 1000]);
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);
        $id = 'lf.' . $proposal->id . '.cccccccccccccccccccccccc@lfimovida.pt';
        ProposalEmailLog::create([
            'proposal_id' => $proposal->id, 'email_type_key' => 'documents_sent_to_bank',
            'recipient_email' => 'simulacoes@bpi.test', 'recipient_name' => 'BPI', 'subject' => '[LF-5001]',
            'message_id' => $id, 'context' => ['bank_name' => 'BPI'], 'sent_at' => now()->subDays(3),
        ]);
        $big = str_repeat('x', 5000);
        $this->imap->deliver($gc->email, "Auto-Submitted: auto-replied\r\n" . $this->rawEmail([
            'from' => 'g@bpi.test', 'subject' => 'Re: x', 'in_reply_to' => $id, 'date' => 'Mon, 28 Sep 2026 09:30:00 +0100', 'body' => $big,
        ]));

        $this->poller()->pollMailbox($mailbox->id);

        $email = ProcessEmail::whereNotNull('proposal_id')->sole();
        $this->assertTrue($email->truncated);
        $this->assertSame([], $this->imap->rawFetches);
        // A hora do Date do email, na hora da aplicação (não a hora da leitura).
        $this->assertSame(
            \Illuminate\Support\Carbon::parse('2026-09-28 09:30:00 +0100')->setTimezone(config('app.timezone'))->format('Y-m-d H:i'),
            $email->sent_at->format('Y-m-d H:i')
        );
        $this->assertSame(0, ProposalBankResponse::count());
    }

    public function test_direction_comes_from_the_folder_not_from_a_forged_from(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);

        // From forjado com o endereço dela, e um com a palavra codificada que
        // esconde o endereço dela no nome.
        $this->imap->deliver($gc->email, $this->rawEmail(['from' => 'gc.teste@lfimovida.pt', 'subject' => '[LF-5001] a']));
        $hidden = '=?UTF-8?B?' . base64_encode('x, gc.teste@lfimovida.pt,') . '?= <atacante@evil.test>';
        $this->imap->deliver($gc->email, $this->rawEmail(['from' => $hidden, 'subject' => '[LF-5001] b']));

        $this->poller()->pollMailbox($mailbox->id);

        $this->assertSame(['in', 'in'], ProcessEmail::orderBy('id')->pluck('direction')->all());
        $this->assertSame(0, ProcessEmail::whereNotNull('read_at')->count());
        $this->assertSame('atacante@evil.test', ProcessEmail::whereNotNull('proposal_id')->where('subject', '[LF-5001] b')->value('from_email'));
    }

    public function test_a_transient_failure_retries_instead_of_losing_the_email(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] resposta do banco']));

        $recorder = new class($this->app->make(\App\Services\ProcessEmail\ProcessEmailMatcher::class)) extends \App\Services\ProcessEmail\ProcessEmailRecorder {
            public int $calls = 0;

            public function record(...$args): ?ProcessEmail
            {
                if ($this->calls++ === 0) {
                    throw new \RuntimeException('SQLSTATE[HY000]: 1205 Lock wait timeout exceeded');
                }

                return parent::record(...$args);
            }
        };
        $this->app->instance(\App\Services\ProcessEmail\ProcessEmailRecorder::class, $recorder);

        $this->poller()->pollMailbox($mailbox->id);
        $this->assertSame(0, ProcessEmail::whereNotNull('proposal_id')->count());

        $this->due($mailbox);
        $this->poller()->pollMailbox($mailbox->id);
        $this->assertSame(1, ProcessEmail::whereNotNull('proposal_id')->count());
        $this->assertArrayNotHasKey('pending', $mailbox->fresh()->folders['INBOX']);
    }

    public function test_a_message_the_server_keeps_refusing_is_stored_headers_only_and_does_not_block_the_next(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);
        $bad = $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] envenenado']));
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] seguinte']));
        $this->imap->refuseRawUids = [$bad];

        foreach (range(1, MailboxPoller::MAX_BODY_ATTEMPTS + 1) as $run) {
            $this->due($mailbox);
            $this->poller()->pollMailbox($mailbox->id);
        }

        $this->assertSame(['[LF-5001] envenenado', '[LF-5001] seguinte'], ProcessEmail::orderBy('id')->pluck('subject')->all());
        $this->assertTrue((bool) ProcessEmail::whereNotNull('proposal_id')->where('subject', '[LF-5001] envenenado')->value('truncated'));
        $this->assertSame(MailboxPoller::MAX_BODY_ATTEMPTS, count(array_filter($this->imap->rawFetches, fn ($f) => $f['uid'] === $bad)));
    }

    public function test_an_empty_first_window_does_not_lead_to_reading_the_whole_history(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] de 2024', 'date' => 'Mon, 1 Jan 2024 10:00:00 +0000']));

        $this->poller()->pollMailbox($mailbox->id);
        $this->due($mailbox);
        $new = $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] de hoje']));
        $this->poller()->pollMailbox($mailbox->id);

        $this->assertSame(['[LF-5001] de hoje'], ProcessEmail::whereNotNull('proposal_id')->pluck('subject')->all());
        $this->assertSame($new, $mailbox->fresh()->folders['INBOX']['last_uid']);
    }

    public function test_a_first_sync_interrupted_on_its_first_email_does_not_read_the_whole_history_next(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] de 2024', 'date' => 'Mon, 1 Jan 2024 10:00:00 +0000']));
        $today = $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] de hoje']));
        $this->imap->refuseRawUids = [$today];

        $this->poller()->pollMailbox($mailbox->id);
        $this->assertSame(0, ProcessEmail::whereNotNull('proposal_id')->count());

        $this->imap->refuseRawUids = [];
        $this->due($mailbox);
        $this->poller()->pollMailbox($mailbox->id);

        $this->assertSame(['[LF-5001] de hoje'], ProcessEmail::whereNotNull('proposal_id')->pluck('subject')->all());
    }

    public function test_a_reply_to_an_id_an_outsider_planted_does_not_mark_the_bank(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);
        ProposalEmailLog::create([
            'proposal_id' => $proposal->id, 'email_type_key' => 'documents_sent_to_bank',
            'recipient_email' => 'simulacoes@bpi.test', 'recipient_name' => 'BPI', 'subject' => '[LF-5001]',
            'message_id' => 'lf.' . $proposal->id . '.aaaaaaaaaaaaaaaaaaaaaaaa@lfimovida.pt',
            'context' => ['bank_name' => 'BPI'], 'sent_at' => now()->subDays(2),
        ]);

        // 1.º email: qualquer pessoa, com o token, escolhe o seu Message-ID.
        $this->imap->deliver($gc->email, $this->rawEmail(['from' => 'x@evil.test', 'subject' => '[LF-5001] ola', 'message_id' => 'plantado@evil.test']));
        // 2.º: «do BPI», em resposta a esse id escolhido por fora.
        $this->imap->deliver($gc->email, $this->rawEmail(['from' => 'gestor@bpi.test', 'subject' => 'Re: ola', 'in_reply_to' => 'plantado@evil.test']));

        $this->poller()->pollMailbox($mailbox->id);

        // Entra no processo (pela conversa), mas não diz que o banco respondeu.
        $this->assertSame(2, ProcessEmail::whereNotNull('proposal_id')->count());
        $this->assertSame(0, ProposalBankResponse::count());
        $this->assertNull(ProcessEmail::whereNotNull('proposal_id')->where('from_email', 'gestor@bpi.test')->value('bank_name'));

        // Âncora: a resposta ao NOSSO email marca.
        $this->imap->deliver($gc->email, $this->rawEmail(['from' => 'gestor@bpi.test', 'subject' => 'Re: doc', 'in_reply_to' => 'lf.' . $proposal->id . '.aaaaaaaaaaaaaaaaaaaaaaaa@lfimovida.pt']));
        $this->due($mailbox);
        $this->poller()->pollMailbox($mailbox->id);
        $this->assertSame(['BPI'], ProposalBankResponse::pluck('bank_name')->all());
    }

    public function test_a_message_that_cannot_be_stored_even_headers_only_does_not_freeze_the_folder(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] mau']));
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] seguinte']));

        $recorder = new class($this->app->make(\App\Services\ProcessEmail\ProcessEmailMatcher::class)) extends \App\Services\ProcessEmail\ProcessEmailRecorder {
            public function record(...$args): ?ProcessEmail
            {
                if (str_contains($args[2]->subject, 'mau')) {
                    throw new \RuntimeException('SQLSTATE[22001]: Data too long; values (Joana Martins …)');
                }

                return parent::record(...$args);
            }
        };
        $this->app->instance(\App\Services\ProcessEmail\ProcessEmailRecorder::class, $recorder);
        \Illuminate\Support\Facades\Log::spy();

        foreach (range(1, MailboxPoller::MAX_BODY_ATTEMPTS + 2) as $run) {
            $this->due($mailbox);
            $this->poller()->pollMailbox($mailbox->id);
        }

        $this->assertSame(['[LF-5001] seguinte'], ProcessEmail::whereNotNull('proposal_id')->pluck('subject')->all());
        // O texto da exceção (que pode trazer dados do cliente) nunca vai para o log.
        \Illuminate\Support\Facades\Log::shouldNotHaveReceived('error', [\Mockery::any(), \Mockery::on(fn ($ctx) => str_contains(json_encode($ctx), 'Joana'))]);
    }

    public function test_a_huge_references_header_is_capped_not_fatal(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);
        $refs = implode(' ', array_map(fn ($i) => '<' . str_repeat('r', 880) . $i . '@x.test>', range(1, 50)));
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] muitas referencias', 'references' => $refs]));

        $this->poller()->pollMailbox($mailbox->id);

        $email = ProcessEmail::whereNotNull('proposal_id')->sole();
        $this->assertLessThanOrEqual(8000, strlen($email->references));
        $this->assertStringContainsString('50@x.test>', $email->references);
    }

    public function test_more_than_the_per_run_limit_resumes_on_the_next_run(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);
        foreach (range(1, MailboxPoller::MAX_BODIES_PER_RUN + 3) as $i) {
            $this->imap->deliver($gc->email, $this->rawEmail(['subject' => "[LF-5001] n{$i}"]));
        }

        $this->poller()->pollMailbox($mailbox->id);
        $this->assertSame(MailboxPoller::MAX_BODIES_PER_RUN, ProcessEmail::whereNotNull('proposal_id')->count());
        $this->due($mailbox);
        $this->poller()->pollMailbox($mailbox->id);
        $this->assertSame(MailboxPoller::MAX_BODIES_PER_RUN + 3, ProcessEmail::whereNotNull('proposal_id')->count());
    }

    public function test_a_uidvalidity_change_neither_duplicates_nor_re_downloads(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] um']));
        $this->poller()->pollMailbox($mailbox->id);

        $this->imap->resetUidValidity($gc->email, 'INBOX', 9999);
        $this->imap->rawFetches = [];
        $this->due($mailbox);
        $this->poller()->pollMailbox($mailbox->id);

        $this->assertSame(1, ProcessEmail::whereNotNull('proposal_id')->count());
        $this->assertSame([], $this->imap->rawFetches);
        $this->assertSame(9999, $mailbox->fresh()->folders['INBOX']['uidvalidity']);
    }

    public function test_the_recorder_itself_refuses_a_process_withdrawn_after_matching(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $parsed = \App\Services\ProcessEmail\MimeParser::parse($this->rawEmail(['subject' => '[LF-5001] x', 'attachments' => [['a.pdf', 'application/pdf', $this->pdfBytes()]]]));
        $recorder = $this->app->make(\App\Services\ProcessEmail\ProcessEmailRecorder::class);

        // Âncora: com o processo vivo, grava.
        $this->assertNotNull($recorder->record($gc, $proposal, $parsed, 'in', 'token'));

        // A retirada chega entre o casamento e a gravação.
        $proposal->update(['stage' => 'Recusado RGPD']);
        $other = \App\Services\ProcessEmail\MimeParser::parse($this->rawEmail(['subject' => '[LF-5001] y', 'attachments' => [['b.pdf', 'application/pdf', $this->pdfBytes('b')]]]));
        $this->assertNull($recorder->record($gc, $proposal->fresh(), $other, 'in', 'token'));
        $this->assertSame(1, ProcessEmail::whereNotNull('proposal_id')->count());
        $this->assertCount(1, Storage::disk('private')->allFiles(AttachmentStore::DIRECTORY . '/' . $proposal->id));
    }

    public function test_a_date_before_1970_does_not_lose_the_email(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);
        DB::table('user_mailboxes')->where('id', $mailbox->id)->update(['folders' => json_encode(['INBOX' => ['uidvalidity' => 1000, 'last_uid' => 0]])]);
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] data estranha', 'date' => 'Mon, 1 Jan 0000 00:00:00 +0000']));

        $this->poller()->pollMailbox($mailbox->id);

        $this->assertSame(now()->toDateString(), ProcessEmail::whereNotNull('proposal_id')->sole()->sent_at->toDateString());
    }

    public function test_a_utc_date_in_summer_is_stored_in_lisbon_time(): void
    {
        // Every deployed environment runs Europe/Lisbon: 15:00 UTC in July is
        // 16:00 on screen. Stored as the header's wall clock it would read
        // 15:00 — an hour early every summer.
        config(['app.timezone' => 'Europe/Lisbon']);
        date_default_timezone_set('Europe/Lisbon');
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);
        DB::table('user_mailboxes')->where('id', $mailbox->id)->update(['folders' => json_encode(['INBOX' => ['uidvalidity' => 1000, 'last_uid' => 0]])]);
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] FINE de julho', 'date' => 'Wed, 15 Jul 2026 15:00:00 +0000']));

        $this->poller()->pollMailbox($mailbox->id);

        $this->assertSame('2026-07-15 16:00', ProcessEmail::whereNotNull('proposal_id')->sole()->sent_at->format('Y-m-d H:i'));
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

        $email = ProcessEmail::whereNotNull('proposal_id')->sole();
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

        // Nada entra, nem como email da caixa sem processo (revisão A do #574).
        $this->assertSame([$live->id], ProcessEmail::pluck('proposal_id')->all());
        $this->assertSame([], Storage::disk('private')->allFiles(AttachmentStore::DIRECTORY . '/' . $proposal->id));
    }

    /**
     * LF-100454 — the same for a reply (no token) to one of our emails of a
     * withdrawn process, from either folder.
     */
    public function test_a_reply_to_our_email_of_a_withdrawn_process_is_not_kept_in_her_mailbox_either(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        // One of our ids that has a log row (the platform's send) …
        $logged = \App\Services\BankEmailCorrelation::messageId($proposal);
        ProposalEmailLog::create([
            'proposal_id' => $proposal->id, 'email_type_key' => 'documents_sent_to_bank',
            'recipient_email' => 'simulacoes@bpi.test', 'recipient_name' => 'BPI', 'subject' => '[LF-5001]',
            'message_id' => $logged, 'context' => ['bank_name' => 'BPI'], 'sent_at' => now()->subDays(2),
        ]);
        // … and one with only the shape of ours (its row anonymised or gone).
        $shapeOnly = \App\Services\BankEmailCorrelation::messageId($proposal);
        $proposal->update(['stage' => 'Recusado RGPD']);
        $mailbox = $this->connectMailbox($gc);

        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => 'Re: documentos', 'in_reply_to' => $logged, 'body' => 'NIF 245678913']));
        $this->imap->deliver($gc->email, $this->rawEmail(['from' => $gc->email, 'subject' => 'Re: Re: documentos', 'references' => '<' . $shapeOnly . '>']), 'Sent');
        // Anchor: an unrelated email still enters her mailbox.
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => 'Jantar']));

        $this->poller()->pollMailbox($mailbox->id);

        $this->assertSame(['Jantar'], ProcessEmail::pluck('subject')->all());
    }

    /**
     * LF-100454 — an erased process (deleted, its emails with it): reconnecting
     * the mailbox, or a UIDVALIDITY reset, re-reads the window. A reply to one
     * of OUR emails of that process leaves nothing, not even an index row. A
     * message whose only trace is a typed «[LF-5001]» can no longer be told
     * apart from any unknown number: it comes back as an index row — headers
     * only, no body, no file (rule of round 3: only withdrawn/erased processes
     * identified by our ids are «store nothing»).
     */
    public function test_an_erased_process_is_not_reimported_after_a_reconnect_or_a_uidvalidity_reset(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);
        $ours = \App\Services\BankEmailCorrelation::messageId($proposal);
        ProposalEmailLog::create([
            'proposal_id' => $proposal->id, 'email_type_key' => 'documents_sent_to_bank', 'recipient_email' => 'simulacoes@bpi.test',
            'recipient_name' => 'BPI', 'subject' => '[LF-5001]', 'message_id' => $ours, 'context' => ['bank_name' => 'BPI'], 'sent_at' => now()->subDays(2),
        ]);
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => 'Re: FINE', 'in_reply_to' => $ours, 'attachments' => [['a.pdf', 'application/pdf', $this->pdfBytes()]]]));
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] só o token', 'body' => 'texto do cliente']));
        $this->poller()->pollMailbox($mailbox->id);
        $this->assertSame(2, ProcessEmail::where('proposal_id', $proposal->id)->count());

        // The process is erased: rows go, files go, the proposal row goes
        // (its log rows stay — the erasure anonymises them, never deletes).
        AttachmentStore::deleteRowsFor($proposal->id);
        AttachmentStore::purgeFilesFor($proposal->id);
        DB::table('proposals')->where('id', $proposal->id)->delete();

        // UIDVALIDITY reset: the window is read again.
        $this->imap->resetUidValidity($gc->email, 'INBOX', 777);
        $this->due($mailbox);
        $this->poller()->pollMailbox($mailbox->id);
        $this->assertSame(['[LF-5001] só o token'], ProcessEmail::pluck('subject')->all());

        // Disconnect + reconnect: the first-read window again.
        ProcessEmail::query()->delete();
        DB::table('user_mailboxes')->where('id', $mailbox->id)->update(['folders' => null, 'next_poll_at' => now()->subMinute()]);
        $this->poller()->pollMailbox($mailbox->id);

        $row = ProcessEmail::sole();
        $this->assertSame('[LF-5001] só o token', $row->subject);
        $this->assertNull($row->proposal_id);
        $this->assertNull($row->body_text);
        $this->assertSame([], Storage::disk('private')->allFiles(AttachmentStore::DIRECTORY));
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
        // LF-100519: half an hour, and the second refusal is the last.
        $this->assertTrue($mailbox->next_poll_at->between(now()->addMinutes(29), now()->addMinutes(31)));
        Notification::assertNothingSent();

        // Antes da hora marcada, não tenta de novo.
        $opens = $this->imap->opens;
        $this->assertNull($this->poller()->pollMailbox($mailbox->id));
        $this->assertSame($opens, $this->imap->opens);

        $this->due($mailbox);
        $this->poller()->pollMailbox($mailbox->id);
        $mailbox->refresh();
        $this->assertSame(UserMailbox::STATUS_AUTH_FAILED, $mailbox->status);
        $this->assertSame(2, $mailbox->consecutive_failures, 'two refused logins in an hour: stop');
        $this->assertNull($mailbox->next_poll_at);
        Notification::assertSentToTimes($gc, MailboxConnectionFailedNotification::class, 1);

        // Parada: o cron já não lhe toca.
        $opens = $this->imap->opens;
        $this->poller()->pollDue();
        $this->assertSame($opens, $this->imap->opens);
    }

    /**
     * LF-100519 — the same address linked to several people (DEV's test
     * mailbox) is ONE account on the server: a refusal counts for every row,
     * the backoff is shared, and they stop (and are warned) together.
     */
    public function test_mailboxes_on_the_same_address_share_the_refusal_count(): void
    {
        Notification::fake();
        $this->imap->account('testes.site@lfimovida.pt', 'certa');
        $a = $this->staff('CreditTeamManager', 'gc.a@lfimovida.pt');
        $b = $this->staff('CreditManager', 'gc.b@lfimovida.pt');
        $c = $this->staff('CreditTeamManager', 'gc.c@lfimovida.pt');
        foreach ([$a, $b] as $user) {
            UserMailbox::create(['user_id' => $user->id, 'email' => 'TESTES.site@lfimovida.pt', 'password' => 'errada', 'status' => UserMailbox::STATUS_ACTIVE, 'connected_at' => now()->subHour(), 'next_poll_at' => now()->subMinute()]);
        }
        $own = $this->connectMailbox($c);

        // One login for the address; the sibling backs off without being tried.
        $this->assertSame(['mailboxes' => 2, 'stored' => 0, 'failed' => 1], $this->poller()->pollDue());
        $this->assertSame(2, $this->imap->opens, 'one for the shared address, one for her own mailbox');
        $shared = UserMailbox::where('user_id', '!=', $c->id)->get();
        $this->assertSame([1, 1], $shared->pluck('consecutive_failures')->all());
        $this->assertSame([MailboxException::AUTH, MailboxException::AUTH], $shared->pluck('last_error_code')->all());
        foreach ($shared as $row) {
            $this->assertTrue($row->next_poll_at->between(now()->addMinutes(29), now()->addMinutes(31)));
        }
        $this->assertSame(0, $own->fresh()->consecutive_failures, 'another address is another account');
        Notification::assertNothingSent();

        // Second refusal, through the OTHER row: both stop, both owners warned once.
        DB::table('user_mailboxes')->where('user_id', $b->id)->update(['next_poll_at' => now()->subMinute()]);
        $this->poller()->pollDue();
        $this->assertSame(3, $this->imap->opens);
        $shared = UserMailbox::where('user_id', '!=', $c->id)->get();
        $this->assertSame([UserMailbox::STATUS_AUTH_FAILED, UserMailbox::STATUS_AUTH_FAILED], $shared->pluck('status')->all());
        $this->assertSame([null, null], $shared->pluck('next_poll_at')->all());
        Notification::assertSentToTimes($a, MailboxConnectionFailedNotification::class, 1);
        Notification::assertSentToTimes($b, MailboxConnectionFailedNotification::class, 1);
        Notification::assertNotSentTo($c, MailboxConnectionFailedNotification::class);

        // Stopped: the cron no longer touches either row.
        $this->poller()->pollDue();
        $this->assertSame(3, $this->imap->opens);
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
        // Com o email desligado em Definições de Email, sai só o sininho.
        Notification::assertSentTo($gc, MailboxConnectionFailedNotification::class, fn ($n) => $n->via($gc) === ['database']);
    }

    public function test_the_poll_runs_in_the_background_of_the_scheduler(): void
    {
        // A slow read must not hold back banks:send-scheduled and the daily
        // reminders, which run in the same schedule:run every minute.
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($e) => str_contains((string) $e->command, 'process-email:poll'));

        $this->assertNotNull($event);
        $this->assertTrue($event->runInBackground);
        $this->assertTrue($event->withoutOverlapping);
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

    public function test_a_mailbox_whose_owner_left_credit_management_is_disconnected_unread(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] x']));
        $gc->syncRoles(['Consultant']);

        $this->poller()->pollMailbox($mailbox->id);

        $this->assertSame(0, $this->imap->opens);
        $this->assertSame(0, ProcessEmail::whereNotNull('proposal_id')->count());
        // A credencial de quem já não a usa não fica guardada.
        $this->assertSame(0, DB::table('user_mailboxes')->count());
    }

    /**
     * LF-100454 (revisão A do #574): losing access also forgets the index of
     * her mailbox — the unlinked rows and the bell rows —
     * while the emails of a process stay with the process.
     */
    public function test_losing_access_forgets_her_mailbox_copy_but_not_the_process_emails(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $mailbox = $this->connectMailbox($gc);
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => '[LF-5001] do processo']));
        $this->imap->deliver($gc->email, $this->rawEmail(['subject' => 'Pessoal', 'attachments' => [['p.pdf', 'application/pdf', $this->pdfBytes()]]]));
        $this->poller()->pollMailbox($mailbox->id);
        $this->assertSame(1, ProcessEmail::whereNull('proposal_id')->count());
        $this->assertNull(ProcessEmail::whereNull('proposal_id')->value('body_text'));
        $this->assertSame(1, DB::table('notifications')->where('type', \App\Notifications\MailboxNewEmailNotification::class)->where('data', 'like', '%Pessoal%')->count());

        $gc->syncRoles(['Consultant']);
        $this->due($mailbox);
        $this->poller()->pollMailbox($mailbox->id);

        $this->assertSame([$proposal->id], ProcessEmail::pluck('proposal_id')->all());
        $this->assertSame(0, DB::table('notifications')->where('type', \App\Notifications\MailboxNewEmailNotification::class)->count());
        $this->assertSame(0, DB::table('user_mailboxes')->count());
    }
}

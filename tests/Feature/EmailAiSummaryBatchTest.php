<?php

namespace Tests\Feature;

use App\Models\EmailAiSummary;
use App\Models\ProcessEmail;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaProviderException;
use App\Services\ProcessEmail\EmailAiSummarizer;
use App\Services\ProcessEmail\EmailSummaryBatcher;
use App\Services\ProcessEmail\EmailSummarySources;
use App\Services\ProcessEmail\MailboxRetention;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-1550 — resumo por lotes (map → reduce), sem o limite de 40 emails.
 * LF-1551 — resumo de qualquer período da caixa DELA e de qualquer email
 * dela, ligado ou não a um processo; nunca a caixa de outra pessoa.
 */
class EmailAiSummaryBatchTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    private User $gc;

    private BatchFakeProvider $fake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        Http::preventStrayRequests();
        Storage::fake('private');
        config(['process_email.ai_summaries' => true, 'services.mida.azure.endpoint' => 'https://synthetic.test',
            'services.mida.azure.api_key' => 'fake-key']);
        $this->gc = $this->staff('CreditTeamManager', 'batch.synthetic@lfimovida.pt');
        $this->fake = new BatchFakeProvider;
        $this->app->instance(MidaProvider::class, $this->fake);
        EmailSummaryBatcher::$sleeper = fn (int $seconds) => $this->fake->slept[] = $seconds;
        EmailSummaryBatcher::$pauser = fn (int $ms) => $this->fake->paused[] = $ms;
    }

    protected function tearDown(): void
    {
        EmailSummaryBatcher::$sleeper = null;
        EmailSummaryBatcher::$pauser = null;
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    /** $count emails ligados ao processo, um por minuto, com um marcador por email no texto. */
    private function linkedEmails($proposal, int $count, ?User $owner = null): void
    {
        $rows = [];
        for ($i = 1; $i <= $count; $i++) {
            $rows[] = ['proposal_id' => $proposal->id, 'user_id' => ($owner ?? $this->gc)->id, 'direction' => 'in',
                'matched_by' => 'token', 'message_id_hash' => sha1('batch-'.$proposal->id.'-'.$i),
                'subject' => "Assunto sintético {$i}", 'body_text' => "MARCADOR_{$i}_FIM pedido de documentação.",
                'sent_at' => now()->subMinutes($count + 1 - $i), 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('process_emails')->insert($chunk);
        }
    }

    /** Um email só do ÍNDICE da caixa (sem processo): o texto está no servidor de email. */
    private function indexEmail(User $owner, string $body, string $subject = 'Assunto sem processo', bool $refuse = false): ProcessEmail
    {
        $messageId = uniqid('idx', true).'@externo.test';
        $uid = $this->imap->deliver($owner->email, $this->rawEmail(['subject' => $subject, 'body' => $body, 'message_id' => $messageId]));
        if ($refuse) {
            $this->imap->refuseRawUids[] = $uid;
        }

        return ProcessEmail::create(['proposal_id' => null, 'user_id' => $owner->id, 'direction' => 'in',
            'folder' => 'INBOX', 'imap_uid' => $uid, 'uid_validity' => 1000, 'size' => strlen($body) + 500,
            'message_id_hash' => ProcessEmail::hashMessageId($messageId), 'from_email' => 'alguem@externo.test',
            'subject' => $subject, 'sent_at' => now()->subHour()]);
    }

    private function period(string $scope = EmailSummarySources::SCOPE_MAILBOX): array
    {
        return ['type' => 'period', 'scope' => $scope, 'from' => now()->subDay()->toIso8601String(), 'to' => now()->toIso8601String()];
    }

    private function summarise(User $user, array $criteria): EmailAiSummary
    {
        $service = app(EmailAiSummarizer::class);
        $row = $service->request($user, $criteria);
        $service->generate($row->id, $row->generation);

        return $row->fresh();
    }

    public function test_169_emails_are_all_covered_by_batches_and_one_reduce(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '1550');
        $this->linkedEmails($proposal, 169);

        $row = $this->summarise($this->gc, $this->period());

        $this->assertSame('completed', $row->status);
        $this->assertSame(169, $row->coverage['total']);
        $this->assertSame(169, $row->coverage['selected']);
        $this->assertSame(0, $row->coverage['failed']);
        $this->assertSame(5, $row->coverage['batches']); // 40 por pedido
        $this->assertFalse($row->coverage['partial']);
        // 5 lotes + 1 reduce; cada email está em exatamente um lote, por ordem.
        $this->assertCount(6, $this->fake->requests);
        $batchText = implode("\n", array_map(fn ($m) => $m[1]['content'], array_slice($this->fake->requests, 0, 5)));
        for ($i = 1; $i <= 169; $i++) {
            $this->assertSame(1, substr_count($batchText, "MARCADOR_{$i}_FIM"), "email {$i}");
        }
        $this->assertSame(EmailSummaryBatcher::REDUCE_PROMPT, $this->fake->requests[5][0]['content']);
        $this->assertCount(5, json_decode($this->fake->requests[5][1]['content'], true));
        $this->assertSame('Resumo final sintético.', $row->summary);

        $this->actingAs($this->gc)->getJson(route('process-email.ai-summary-status', $row->id))->assertOk()
            ->assertJsonPath('status', 'completed')->assertJsonPath('coverage.selected', 169)
            ->assertJsonPath('coverage.total', 169)->assertJsonPath('missing_count', 0)
            ->assertJsonPath('notice', \App\Support\EmailSummaryFidelity::METADATA['notice']);
    }

    public function test_the_lease_is_renewed_during_the_reduce_and_requests_are_paced(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '1559');
        $this->linkedEmails($proposal, 169);
        $seen = [];
        // Every model request takes 3 minutes: 6 requests outlive the 10-minute lease.
        $this->fake->during = function (array $messages) use (&$seen) {
            if ($messages[0]['content'] === EmailSummaryBatcher::REDUCE_PROMPT) {
                $row = EmailAiSummary::firstOrFail();
                $seen = ['age' => $row->updated_at->diffInSeconds(now()), 'progress' => $row->coverage['progress']];
            }
            \Illuminate\Support\Carbon::setTestNow(now()->addMinutes(3));
        };

        $row = $this->summarise($this->gc, $this->period());

        $this->assertSame('completed', $row->status);
        $this->assertLessThan(60, $seen['age']); // renewed right before the reduce call
        $this->assertSame(['done' => 5, 'batches' => 5], $seen['progress']);
        // LOW-2 — a pause before each request but the first: 4 batches + 1 reduce.
        $this->assertSame(array_fill(0, 5, 1500), $this->fake->paused);
    }

    public function test_reading_many_unlinked_emails_keeps_only_their_text_not_the_attachments(): void
    {
        $mailbox = $this->connectMailbox($this->gc);
        $pdf = $this->pdfBytes(str_repeat('ANEXO', 400000)); // ~2 MB each
        $emails = [];
        for ($i = 1; $i <= 6; $i++) {
            $messageId = "mem{$i}@externo.test";
            $raw = $this->rawEmail(['subject' => "Com anexo {$i}", 'body' => "TEXTO_{$i}", 'message_id' => $messageId, 'attachments' => [['fine.pdf', 'application/pdf', $pdf]]]);
            $uid = $this->imap->deliver($this->gc->email, $raw);
            $emails[] = ProcessEmail::create(['proposal_id' => null, 'user_id' => $this->gc->id, 'direction' => 'in', 'folder' => 'INBOX',
                'imap_uid' => $uid, 'uid_validity' => 1000, 'size' => strlen($raw), 'message_id_hash' => ProcessEmail::hashMessageId($messageId),
                'subject' => "Com anexo {$i}", 'sent_at' => now()->subHour()]);
        }
        $reader = app(\App\Services\ProcessEmail\MailboxLiveReader::class);
        gc_collect_cycles();
        $before = memory_get_usage();

        $texts = $reader->readTexts($mailbox, $emails);

        gc_collect_cycles();
        // 12 MB of attachments went through; what stays is a few short texts.
        $this->assertLessThan(1024 * 1024, memory_get_usage() - $before);
        $this->assertSame(1, $this->imap->opens);
        foreach ($emails as $i => $email) {
            $this->assertSame(['body' => 'TEXTO_'.($i + 1), 'truncated' => false], $texts[$email->id]);
        }
        $cache = (new \ReflectionProperty($reader, 'cache'))->getValue($reader);
        $this->assertSame([], $cache);
    }

    public function test_reading_many_with_a_refused_password_opens_once_fails_all_and_does_not_retry(): void
    {
        $mailbox = $this->connectMailbox($this->gc);
        $emails = [$this->indexEmail($this->gc, 'A'), $this->indexEmail($this->gc, 'B'), $this->indexEmail($this->gc, 'C')];
        $this->imap->failWith = \App\Services\ProcessEmail\MailboxException::AUTH;
        $reader = app(\App\Services\ProcessEmail\MailboxLiveReader::class);

        $texts = $reader->readTexts($mailbox, $emails);

        $this->assertSame(1, $this->imap->opens);
        foreach ($emails as $email) {
            $this->assertInstanceOf(\App\Services\ProcessEmail\MailboxReadFailed::class, $texts[$email->id]);
        }
        $this->assertSame(\App\Services\ProcessEmail\MailboxException::AUTH, $mailbox->fresh()->last_error_code);
        // The next summary within the back-off does not try the password again.
        $again = $reader->readTexts($mailbox->fresh(), $emails);
        $this->assertSame(1, $this->imap->opens);
        $this->assertInstanceOf(\App\Services\ProcessEmail\MailboxReadFailed::class, $again[$emails[0]->id]);
    }

    public function test_a_failing_batch_gives_a_partial_summary_that_says_which_emails(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '1551');
        $this->linkedEmails($proposal, 169);
        $this->fake->failOn = [2];

        $row = $this->summarise($this->gc, $this->period());

        $this->assertSame('completed', $row->status);
        $this->assertSame(129, $row->coverage['selected']);
        $this->assertSame(40, $row->coverage['failed']);
        $this->assertTrue($row->coverage['partial']);
        $this->assertCount(40, $row->coverage['missing']);
        // A falha não deixa o texto do lote em lado nenhum; os outros 4 juntam-se.
        $this->assertCount(4, json_decode(end($this->fake->requests)[1]['content'], true));

        $json = $this->actingAs($this->gc)->getJson(route('process-email.ai-summary-status', $row->id))->assertOk()
            ->assertJsonPath('missing_count', 40)->json();
        $this->assertSame('Assunto sintético 41', $json['missing'][0]['subject']);
        $this->assertArrayNotHasKey('missing', $json['coverage']);
    }

    /**
     * #787 review HIGH-1 — consent withdrawn while the first batch is with the
     * model: the purge deletes the summary row, and no further email of the
     * revoked process may reach the provider (no map call, no reduce call).
     */
    public function test_consent_withdrawn_during_the_first_batch_stops_every_further_provider_call(): void
    {
        [$proposal, , $consent] = $this->creditProcess($this->gc, '1562');
        $this->linkedEmails($proposal, 120); // 3 batches of 40 + 1 reduce without the guard
        $this->fake->during = function () use ($consent) {
            if (count($this->fake->requests) === 1) {
                \App\Services\RgpdConsentWithdrawalService::withdraw($consent, '245678913', \Illuminate\Http\Request::create('/', 'POST'));
            }
        };

        $service = app(EmailAiSummarizer::class);
        $row = $service->request($this->gc, $this->period());
        $service->generate($row->id, $row->generation);

        $this->assertSame('Recusado RGPD', $proposal->fresh()->stage);
        $this->assertCount(1, $this->fake->requests);
        $this->assertSame(0, EmailAiSummary::count()); // not recreated
        $this->assertSame(0, DB::table('email_ai_summary_sources')->count());
    }

    /**
     * #787 re-review R1 — a 429, consent withdrawn during the wait: the
     * batcher's retry does not resend the batch (one attempt in total).
     */
    public function test_consent_withdrawn_during_a_429_wait_is_not_followed_by_a_retry(): void
    {
        [$proposal, , $consent] = $this->creditProcess($this->gc, '1565');
        $this->linkedEmails($proposal, 60);
        $this->fake->rateLimitOn = [1];
        EmailSummaryBatcher::$sleeper = function () use ($consent) {
            \App\Services\RgpdConsentWithdrawalService::withdraw($consent, '245678913', \Illuminate\Http\Request::create('/', 'POST'));
        };

        $service = app(EmailAiSummarizer::class);
        $row = $service->request($this->gc, $this->period());
        $service->generate($row->id, $row->generation);

        $this->assertSame(1, $this->fake->attempts);
        $this->assertSame([], $this->fake->requests);
        $this->assertSame(0, EmailAiSummary::count());
    }

    /**
     * R1 — the same through the real Azure adapter (HTTP faked, no network):
     * its own 429 loop re-checks consent before the retry.
     */
    public function test_consent_withdrawn_after_an_azure_429_stops_the_adapter_retry(): void
    {
        [$proposal, , $consent] = $this->creditProcess($this->gc, '1566');
        $this->linkedEmails($proposal, 3);
        $this->app->instance(MidaProvider::class, new \App\Services\Mida\AzureOpenAIProvider);
        $sent = 0;
        Http::fake(function () use (&$sent, $consent) {
            if (++$sent === 1) {
                \App\Services\RgpdConsentWithdrawalService::withdraw($consent, '245678913', \Illuminate\Http\Request::create('/', 'POST'));

                return Http::response(['error' => ['message' => 'synthetic']], 429, ['Retry-After' => '1']);
            }

            return Http::response(['choices' => [['message' => ['content' => 'Resumo sintético.'], 'finish_reason' => 'stop']]], 200);
        });

        $service = app(EmailAiSummarizer::class);
        $row = $service->request($this->gc, $this->period());
        $service->generate($row->id, $row->generation);

        $this->assertSame(1, $sent);
        $this->assertSame(0, EmailAiSummary::count());
    }

    /** #787 re-review R4 — the process reassigned during a batch: no further request carries its emails. */
    public function test_losing_access_to_the_process_mid_run_stops_every_further_call(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '1567');
        $this->linkedEmails($proposal, 120);
        $other = $this->staff('CreditTeamManager', 'nova.gestora.batch@lfimovida.pt');
        $this->fake->during = function () use ($proposal, $other) {
            if (count($this->fake->requests) === 1) {
                $proposal->update(['creator_id' => $other->id, 'credit_manager_id' => $other->id, 'assigned_id' => $other->id]);
            }
        };

        $row = $this->summarise($this->gc, $this->period());

        $this->assertCount(1, $this->fake->requests);
        $this->assertSame('failed', $row->status);
        $this->assertNull($row->summary);
    }

    /** #787 re-review round 3 (R4) — the requester archived (Inactive, credit role kept) during a batch: nothing more is sent. */
    public function test_an_account_archived_mid_run_stops_every_further_call(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '1568');
        $this->linkedEmails($proposal, 120);
        $this->fake->during = function () {
            if (count($this->fake->requests) === 1) {
                $this->gc->fresh()->assignRole(\App\Http\Middleware\EnsureUserIsActive::INACTIVE_ROLE);
            }
        };

        $row = $this->summarise($this->gc, $this->period());

        $this->assertCount(1, $this->fake->requests);
        $this->assertNull($row->summary);
    }

    /** HIGH-1 — the consent check stands on its own: a withdrawal whose purge has not run yet stops the batches too. */
    public function test_a_withdrawn_process_stops_the_batches_even_before_its_summary_row_is_purged(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '1563');
        $this->linkedEmails($proposal, 120);
        $this->fake->during = function () use ($proposal) {
            if (count($this->fake->requests) === 1) {
                DB::table('proposals')->where('id', $proposal->id)->update(['stage' => 'Recusado RGPD']);
            }
        };

        $row = $this->summarise($this->gc, $this->period());

        $this->assertCount(1, $this->fake->requests);
        $this->assertSame('failed', $row->status);
        $this->assertNull($row->summary);
    }

    /**
     * #787 review MED-4 — «the whole mailbox» is the local index: the summary
     * and the inbox say since when emails are synced, so N of N is not read as
     * «everything on the mail server».
     */
    public function test_a_whole_mailbox_summary_and_the_inbox_say_since_when_emails_are_synced(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '1564');
        $this->connectMailbox($this->gc);
        $this->linkedEmails($proposal, 3);
        $oldest = ProcessEmail::orderBy('sent_at')->firstOrFail()->sent_at->toIso8601String();

        $row = $this->summarise($this->gc, $this->period());
        $this->actingAs($this->gc)->getJson(route('process-email.ai-summary-status', $row->id))->assertOk()
            ->assertJsonPath('indexed_since', $oldest);
        $linked = $this->summarise($this->gc, $this->period(EmailSummarySources::SCOPE_LINKED));
        $this->actingAs($this->gc)->getJson(route('process-email.ai-summary-status', $linked->id))->assertOk()
            ->assertJsonPath('indexed_since', null);
        $this->actingAs($this->gc)->get(route('process-email.inbox'))->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page->where('indexSince', $oldest));
    }

    public function test_every_batch_failing_fails_the_summary_without_text(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '1552');
        $this->linkedEmails($proposal, 50);
        $this->fake->failOn = [1, 2];

        $row = $this->summarise($this->gc, $this->period());

        $this->assertSame('failed', $row->status);
        $this->assertNull($row->summary);
    }

    public function test_a_rate_limited_batch_waits_and_retries_instead_of_failing(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '1553');
        $this->linkedEmails($proposal, 60);
        $this->fake->rateLimitOn = [2];

        $row = $this->summarise($this->gc, $this->period());

        $this->assertSame('completed', $row->status);
        $this->assertSame(60, $row->coverage['selected']);
        $this->assertSame(0, $row->coverage['failed']);
        $this->assertSame([EmailSummaryBatcher::RATE_LIMIT_WAITS[0]], $this->fake->slept);
    }

    public function test_repeating_the_request_without_new_emails_is_a_cache_hit(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '1554');
        $this->linkedEmails($proposal, 45);
        $criteria = $this->period();
        $row = $this->summarise($this->gc, $criteria);
        $calls = count($this->fake->requests);

        $again = app(EmailAiSummarizer::class)->request($this->gc, $criteria);
        $this->assertSame($row->id, $again->id);
        $this->assertSame('completed', $again->status);
        $this->actingAs($this->gc)->postJson(route('process-email.ai-summary'), $criteria)
            ->assertOk()->assertJsonPath('id', $row->id)->assertJsonPath('status', 'completed');
        $this->assertSame($calls, count($this->fake->requests));
    }

    public function test_more_than_the_ceiling_is_refused_with_a_clear_message(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '1555');
        $this->linkedEmails($proposal, EmailSummarySources::MAX_PER_REQUEST + 1);

        $this->actingAs($this->gc)->postJson(route('process-email.ai-summary'), $this->period())
            ->assertUnprocessable()->assertJsonPath('errors.summary.0', EmailSummarySources::CEILING_MESSAGE);
        $this->assertSame(0, EmailAiSummary::count());
        $this->assertSame([], $this->fake->requests);
    }

    public function test_period_summary_of_the_mailbox_includes_unlinked_emails_read_live_but_never_another_mailbox(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '1556');
        $this->connectMailbox($this->gc);
        $this->linkedEmails($proposal, 1);
        $unlinked = $this->indexEmail($this->gc, 'TEXTO_SEM_PROCESSO pede uma reunião na sexta. Contacto: alguem@externo.test');
        $other = $this->staff('CreditTeamManager', 'other.batch@lfimovida.pt');
        $this->connectMailbox($other);
        $this->indexEmail($other, 'TEXTO_DE_OUTRA_CAIXA');

        // The default scope of the HTTP endpoint is the whole mailbox.
        $response = $this->actingAs($this->gc)->postJson(route('process-email.ai-summary'), array_diff_key($this->period(), ['scope' => 1]));
        $this->assertSame(EmailSummarySources::SCOPE_MAILBOX, EmailAiSummary::findOrFail($response->json('id'))->criteria['scope']);
        $row = EmailAiSummary::findOrFail($response->json('id'));
        app(EmailAiSummarizer::class)->generate($row->id, $row->generation);

        $sent = $this->fake->requests[0][1]['content'];
        $this->assertStringContainsString('TEXTO_SEM_PROCESSO', $sent);
        $this->assertStringContainsString('MARCADOR_1_FIM', $sent);
        $this->assertStringNotContainsString('TEXTO_DE_OUTRA_CAIXA', $sent);
        $this->assertStringNotContainsString('alguem@externo.test', $sent); // redacted like a stored body
        $this->assertSame(2, $row->fresh()->coverage['selected']);
        $this->assertSame(1, $this->imap->opens); // one IMAP login for the whole summary
        $this->assertNull(ProcessEmail::find($unlinked->id)->body_text); // nothing stored
        $this->assertSame(1, DB::table('email_ai_summary_sources')->where('summary_id', $row->id)->whereNull('proposal_id')->count());

        // «Só emails ligados a processos» keeps the old selection.
        $this->fake->requests = [];
        $this->summarise($this->gc, $this->period(EmailSummarySources::SCOPE_LINKED));
        $this->assertStringNotContainsString('TEXTO_SEM_PROCESSO', $this->fake->requests[0][1]['content']);
        $this->assertStringContainsString('MARCADOR_1_FIM', $this->fake->requests[0][1]['content']);
    }

    public function test_mailbox_period_keeps_the_process_rule_for_linked_emails_of_her_own_mailbox(): void
    {
        [$mine] = $this->creditProcess($this->gc, '1560');
        $other = $this->staff('CreditTeamManager', 'nova.dona@lfimovida.pt');
        [$lost] = $this->creditProcess($this->gc, '1561');
        $this->linkedEmails($mine, 1);
        ProcessEmail::create(['proposal_id' => $lost->id, 'user_id' => $this->gc->id, 'direction' => 'in', 'matched_by' => 'token',
            'message_id_hash' => sha1('lost-process'), 'subject' => 'Processo reatribuído', 'body_text' => 'TEXTO_PROCESSO_PERDIDO', 'sent_at' => now()->subMinutes(5)]);
        $lost->update(['creator_id' => $other->id, 'credit_manager_id' => $other->id, 'assigned_id' => $other->id]);

        $row = $this->summarise($this->gc, $this->period());

        $this->assertSame(1, $row->coverage['total']);
        $this->assertStringNotContainsString('TEXTO_PROCESSO_PERDIDO', $this->fake->requests[0][1]['content']);
    }

    public function test_an_unreadable_unlinked_email_is_reported_as_not_covered(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '1557');
        $this->connectMailbox($this->gc);
        $this->linkedEmails($proposal, 1);
        $this->indexEmail($this->gc, 'NAO_LIDO', 'Assunto do email recusado', refuse: true);

        $row = $this->summarise($this->gc, $this->period());

        $this->assertSame('completed', $row->status);
        $this->assertSame(1, $row->coverage['selected']);
        $this->assertSame(1, $row->coverage['unavailable']);
        $this->assertTrue($row->coverage['partial']);
        $this->actingAs($this->gc)->getJson(route('process-email.ai-summary-status', $row->id))->assertOk()
            ->assertJsonPath('missing.0.subject', 'Assunto do email recusado');
    }

    public function test_single_unlinked_email_is_summarised_for_its_owner_and_refused_to_anyone_else(): void
    {
        $this->connectMailbox($this->gc);
        $email = $this->indexEmail($this->gc, 'TEXTO_INDIVIDUAL do banco sobre a avaliação.');
        $payload = ['type' => 'single_email', 'source_type' => 'process_email', 'source_id' => $email->id];

        $other = $this->staff('CreditTeamManager', 'intruso.batch@lfimovida.pt');
        $ceo = $this->staff('CEO', 'ceo.batch@lfimovida.pt');
        foreach ([$other, $ceo] as $intruder) {
            $this->actingAs($intruder)->postJson(route('process-email.ai-summary'), $payload)
                ->assertUnprocessable()->assertJsonValidationErrors('summary');
        }
        $this->assertSame(0, EmailAiSummary::count());

        $id = $this->actingAs($this->gc)->postJson(route('process-email.ai-summary'), $payload)->assertStatus(202)->json('id');
        $row = EmailAiSummary::findOrFail($id);
        app(EmailAiSummarizer::class)->generate($row->id, $row->generation);
        $this->assertSame('completed', $row->fresh()->status);
        $this->assertStringContainsString('TEXTO_INDIVIDUAL', $this->fake->requests[0][1]['content']);
        // Nobody else polls it either.
        $this->actingAs($other)->getJson(route('process-email.ai-summary-status', $id))->assertNotFound();
    }

    public function test_inbox_offers_the_summary_button_on_an_unlinked_email(): void
    {
        $this->connectMailbox($this->gc);
        $email = $this->indexEmail($this->gc, 'Texto lido do servidor.');
        $this->actingAs($this->gc)->get(route('process-email.inbox', ['email' => $email->id]))->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page->where('selected.can_summarize', true));
    }

    public function test_summaries_of_index_emails_follow_the_mailbox_retention_and_linking(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '1558');
        $this->connectMailbox($this->gc);
        $kept = $this->indexEmail($this->gc, 'Texto A');
        $row = $this->summarise($this->gc, ['type' => 'single_email', 'source_type' => 'process_email', 'source_id' => $kept->id]);
        $this->assertSame('completed', $row->status);

        // Linking the email: its text becomes process data; the index-time summary goes.
        app(\App\Services\ProcessEmail\MailboxLinker::class)->link($this->gc, $kept, $proposal);
        $this->assertNull(EmailAiSummary::find($row->id));

        // Index rows pruned by the mailbox retention take their summaries with them.
        $old = $this->indexEmail($this->gc, 'Texto B');
        $second = $this->summarise($this->gc, ['type' => 'single_email', 'source_type' => 'process_email', 'source_id' => $old->id]);
        $this->assertSame('completed', $second->status);
        ProcessEmail::whereKey($old->id)->update(['sent_at' => now()->subDays((int) config('process_email.mailbox_retention_days') + 1)]);
        MailboxRetention::prune($this->gc->id);
        $this->assertNull(EmailAiSummary::find($second->id));
        $this->assertSame(0, DB::table('email_ai_summary_sources')->where('summary_id', $second->id)->count());
    }
}

class BatchFakeProvider implements MidaProvider
{
    /** @var array<int, array> the messages of every request, in order */
    public array $requests = [];

    /** 1-based request numbers that fail (server error). */
    public array $failOn = [];

    /** 1-based request numbers answered once with a 429. */
    public array $rateLimitOn = [];

    public array $slept = [];

    public array $paused = [];

    /** Called with the messages of every request that reaches the model. */
    public ?\Closure $during = null;

    public int $attempts = 0;

    public function name(): string
    {
        return 'synthetic';
    }

    public function chat(array $messages, array $tools = []): array
    {
        $this->attempts++;
        $n = count($this->requests) + 1;
        if (in_array($n, $this->rateLimitOn, true)) {
            $this->rateLimitOn = array_values(array_diff($this->rateLimitOn, [$n]));
            throw new MidaProviderException('synthetic 429', 429);
        }
        $this->requests[] = $messages;
        if ($this->during) {
            ($this->during)($messages);
        }
        if (in_array($n, $this->failOn, true)) {
            throw new MidaProviderException('synthetic 500', 500);
        }
        $reduce = $messages[0]['content'] === EmailSummaryBatcher::REDUCE_PROMPT;

        return ['content' => $reduce ? 'Resumo final sintético.' : "Resumo parcial {$n}.", 'tool_calls' => [], 'finish_reason' => 'stop'];
    }
}

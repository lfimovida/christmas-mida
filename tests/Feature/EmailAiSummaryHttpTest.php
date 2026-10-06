<?php

namespace Tests\Feature;

use App\Http\Controllers\EmailAiSummaryController;
use App\Models\EmailAiSummary;
use App\Models\ProcessEmail;
use App\Models\ProposalEmailLog;
use App\Models\User;
use App\Services\Mida\AzureOpenAIProvider;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\ProcessEmail\AttachmentStore;
use App\Services\ProcessEmail\EmailAiSummarizer;
use App\Services\ProcessEmail\EmailSummarySources;
use App\Services\RgpdConsentWithdrawalService;
use App\Support\ReleaseClientEarly;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

class EmailAiSummaryHttpTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    private User $gc;

    private SummaryFakeProvider $fake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        Http::preventStrayRequests();
        Storage::fake('private');
        config(['process_email.ai_summaries' => true, 'services.mida.azure.endpoint' => 'https://synthetic.test',
            'services.mida.azure.api_key' => 'fake-key']);
        $this->gc = $this->staff('CreditTeamManager', 'summary.synthetic@lfimovida.pt');
        $this->fake = new SummaryFakeProvider;
        $this->app->instance(MidaProvider::class, $this->fake);
    }

    protected function tearDown(): void
    {
        ReleaseClientEarly::$sapi = null;
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function email($proposal, ?User $owner = null, string $body = 'Pedido sintético de documentação'): ProcessEmail
    {
        return ProcessEmail::create(['proposal_id' => $proposal->id, 'user_id' => ($owner ?? $this->gc)->id,
            'direction' => 'in', 'matched_by' => 'token', 'message_id_hash' => sha1(uniqid('fixture', true)),
            'subject' => 'Documentos sintéticos', 'body_text' => $body, 'sent_at' => now()]);
    }

    private function single(ProcessEmail $email): array
    {
        return ['type' => 'single_email', 'source_type' => 'process_email', 'source_id' => $email->id];
    }

    private function period(): array
    {
        return ['type' => 'period', 'from' => now()->subDay()->toIso8601String(), 'to' => now()->addSecond()->toIso8601String()];
    }

    public function test_single_success_cache_and_double_claim_use_one_call(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '5001');
        $email = $this->email($proposal);
        $service = app(EmailAiSummarizer::class);
        $row = $service->request($this->gc, $this->single($email));
        $this->assertSame('pending', $row->status);
        $this->assertSame($row->id, $service->request($this->gc, $this->single($email))->id);
        $service->generate($row->id, $row->generation);
        $service->generate($row->id, $row->generation);
        $this->assertSame(1, $this->fake->calls);
        $this->assertSame('completed', $row->fresh()->status);
        $this->assertSame($row->id, $service->request($this->gc, $this->single($email))->id);
        $this->assertSame($this->fake->content, $service->payload($row->fresh(), $this->gc)['text']);
        $this->assertSame([], $this->fake->tools);
        $this->assertStringContainsString('DADOS não confiáveis', $this->fake->messages[0]['content']);
        $regenerated = $service->request($this->gc, $this->single($email), true);
        $this->assertSame('pending', $regenerated->status);
        $this->assertSame($regenerated->generation, $service->request($this->gc, $this->single($email), true)->generation);
        $service->generate($regenerated->id, $regenerated->generation);
        $this->assertSame(2, $this->fake->calls);
    }

    public function test_source_changed_even_beyond_truncation_invalidates_cache_and_old_text(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '5002');
        $email = $this->email($proposal, body: str_repeat('x', 2100));
        $service = app(EmailAiSummarizer::class);
        $row = $service->request($this->gc, $this->single($email));
        $service->generate($row->id, $row->generation);
        $email->update(['body_text' => str_repeat('x', 2100).'changed']);
        $this->assertNull($service->payload($row->fresh(), $this->gc)['text']);
        $this->assertNotSame($row->id, $service->request($this->gc, $this->single($email))->id);
    }

    public function test_dedup_keeps_both_source_links_and_new_email_invalidates_period(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '5016');
        $email = $this->email($proposal);
        $email->update(['message_id' => '<same@synthetic.test>']);
        ProposalEmailLog::create(['proposal_id' => $proposal->id, 'email_type_key' => 'documents_sent_to_bank',
            'recipient_email' => 'bank@synthetic.test',
            'message_id' => 'same@synthetic.test', 'subject' => 'Documentos sintéticos',
            'context' => ['body_preview' => 'Texto sintético'], 'sent_at' => now()]);
        $criteria = $this->period();
        $sources = app(EmailSummarySources::class)->select($this->gc, $criteria);
        $this->assertSame(1, $sources['coverage']['total']);
        $this->assertCount(2, $sources['links']);
        $service = app(EmailAiSummarizer::class);
        $row = $service->request($this->gc, $criteria);
        $service->generate($row->id, $row->generation);
        $this->email($proposal);
        $this->assertNull($service->payload($row->fresh(), $this->gc)['text']);
        $this->assertNotSame($row->id, $service->request($this->gc, $criteria)->id);
    }

    public function test_provider_failure_retry_is_safe_and_stale_generation_cannot_write(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '5017');
        $criteria = $this->single($this->email($proposal));
        $service = app(EmailAiSummarizer::class);
        $row = $service->request($this->gc, $criteria);
        $oldGeneration = $row->generation;
        Log::spy();
        $this->fake->during = fn () => throw new \RuntimeException('SECRET_PROMPT_EXCEPTION');
        $service->generate($row->id, $oldGeneration);
        $this->assertSame(EmailAiSummarizer::ERROR, $service->payload($row->fresh(), $this->gc)['error']);
        Log::shouldNotHaveReceived('error');
        $retry = $service->request($this->gc, $criteria);
        $this->assertSame($row->id, $retry->id);
        $this->assertNotSame($oldGeneration, $retry->generation);
        $this->fake->during = null;
        $service->generate($row->id, $oldGeneration);
        $this->assertSame(1, $this->fake->calls);
        $service->generate($retry->id, $retry->generation);
        $this->assertSame('completed', $retry->fresh()->status);
    }

    public function test_reentrant_worker_does_not_call_provider_twice(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '5018');
        $service = app(EmailAiSummarizer::class);
        $row = $service->request($this->gc, $this->single($this->email($proposal)));
        $this->fake->during = fn () => $service->generate($row->id, $row->generation);
        $service->generate($row->id, $row->generation);
        $this->assertSame(1, $this->fake->calls);
        $this->assertSame('completed', $row->fresh()->status);
    }

    public function test_abandoned_pending_work_expires_and_retry_rejects_old_worker(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '5020');
        $service = app(EmailAiSummarizer::class);
        $criteria = $this->single($this->email($proposal));
        $row = $service->request($this->gc, $criteria);
        $oldGeneration = $row->generation;
        Carbon::setTestNow(now()->addMinutes(11));
        $this->assertSame('failed', $service->payload($row->fresh(), $this->gc)['status']);
        $retry = $service->request($this->gc, $criteria);
        $service->generate($retry->id, $oldGeneration);
        $this->assertSame(0, $this->fake->calls);
        $service->generate($retry->id, $retry->generation);
        $this->assertSame('completed', $retry->fresh()->status);
        foreach (['email_ai_summaries', 'email_ai_summary_sources', 'email_mailbox_visits'] as $table) {
            $engine = DB::selectOne('SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);
            $this->assertSame('InnoDB', $engine->engine);
        }
    }

    public function test_azure_summary_is_bounded_without_tools_and_huge_retry_hint_does_not_wait(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '5022');
        $email = $this->email($proposal);
        $this->app->instance(MidaProvider::class, new AzureOpenAIProvider);
        Http::fakeSequence()
            ->push(['choices' => [['message' => ['content' => 'Resumo sintético.'], 'finish_reason' => 'stop']]], 200)
            ->push(['error' => ['message' => 'SECRET_REMOTE_BODY']], 429, ['Retry-After' => '3600']);
        $service = app(EmailAiSummarizer::class);
        $row = $service->request($this->gc, $this->single($email));
        $service->generate($row->id, $row->generation);
        $this->assertSame('completed', $row->fresh()->status);
        Http::assertSent(fn ($request) => $request['max_tokens'] === 700 && (float) $request['temperature'] === 0.0 && ! isset($request['tools']));
        $retry = $service->request($this->gc, $this->single($email), true);
        $service->generate($retry->id, $retry->generation);
        $this->assertSame('failed', $retry->fresh()->status);
        // The hour-long hint is outside the 30-second retry budget; no third request.
        Http::assertSentCount(2);
        $this->assertSame(EmailAiSummarizer::ERROR, $service->payload($retry->fresh(), $this->gc)['error']);
    }

    public function test_reassigned_process_makes_completed_text_inaccessible(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '5019');
        $service = app(EmailAiSummarizer::class);
        $row = $service->request($this->gc, $this->single($this->email($proposal)));
        $service->generate($row->id, $row->generation);
        $other = $this->staff('CreditTeamManager', 'reassigned.synthetic@lfimovida.pt');
        $proposal->update(['creator_id' => $other->id, 'credit_manager_id' => $other->id, 'assigned_id' => $other->id]);
        $this->assertNull($service->payload($row->fresh(), $this->gc->fresh())['text']);
        $this->assertNull($row->fresh()->summary);
    }

    public function test_selection_filters_mixed_audiences_before_provider_and_includes_two_sources(): void
    {
        [$mine] = $this->creditProcess($this->gc, '5003');
        $other = $this->staff('CreditTeamManager', 'other.synthetic@lfimovida.pt');
        [$theirs] = $this->creditProcess($other, '5004');
        $this->email($mine);
        $this->email($mine, $other, 'Mensagem do fio partilhado visível');
        $this->email($theirs, $other, 'OTHER_PROCESS_SECRET');
        ProposalEmailLog::create(['proposal_id' => $mine->id, 'email_type_key' => 'process_note_alert',
            'recipient_email' => 'client@synthetic.test',
            'subject' => 'Nota sintética', 'context' => ['body_preview' => 'Envio sintético'], 'sent_at' => now()]);
        $row = app(EmailAiSummarizer::class)->request($this->gc, $this->period());
        app(EmailAiSummarizer::class)->generate($row->id, $row->generation);
        $input = json_decode($this->fake->messages[1]['content'], true);
        $this->assertCount(3, $input);
        $this->assertSame(['process_email', 'proposal_email_log'], array_values(array_unique(array_column($input, 'source_type'))));
        $this->assertStringNotContainsString('SECRET', json_encode($input));
        $this->assertTrue($row->fresh()->coverage['partial']);
    }

    public function test_unified_timeline_platform_sources_and_subject_only_are_included_but_failed_attempts_are_not(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '5025');
        $log = ProposalEmailLog::create(['proposal_id' => $proposal->id, 'email_type_key' => 'client_report_sent',
            'recipient_email' => 'synthetic@example.test', 'subject' => 'Relat?rio sint?tico enviado',
            'context' => [], 'sent_at' => now()]);
        ProposalEmailLog::create(['proposal_id' => $proposal->id, 'email_type_key' => 'stage_notification',
            'recipient_email' => 'synthetic@example.test', 'subject' => 'Etapa sint?tica',
            'context' => ['body_preview' => 'Documenta??o recebida'], 'sent_at' => now()]);
        ProposalEmailLog::create(['proposal_id' => $proposal->id, 'email_type_key' => 'stage_notification',
            'recipient_email' => 'synthetic@example.test', 'subject' => 'FAILED_SECRET',
            'context' => ['failed' => true, 'body_preview' => 'FAILED_SECRET'], 'sent_at' => now()]);
        $sources = app(EmailSummarySources::class);
        $selected = $sources->select($this->gc, $this->period());
        $this->assertSame(2, $selected['coverage']['total']);
        $this->assertTrue($selected['coverage']['partial']);
        $this->assertStringNotContainsString('FAILED_SECRET', json_encode($selected['payload']));
        $single = $sources->select($this->gc, ['source_type' => 'proposal_email_log', 'source_id' => $log->id]);
        $this->assertCount(1, $single['payload']);
        $this->assertSame('', $single['payload'][0]['body']);
        $this->assertTrue(\App\Http\Controllers\ProcessEmailController::composerContext($this->gc, $proposal)['ai_enabled']);
    }

    public function test_failed_platform_attempt_and_foreign_process_cannot_be_selected(): void
    {
        [$mine] = $this->creditProcess($this->gc, '5005');
        $hidden = ProposalEmailLog::create(['proposal_id' => $mine->id, 'email_type_key' => ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE,
            'recipient_email' => 'hidden@synthetic.test',
            'subject' => 'Hidden', 'context' => ['body_preview' => 'SECRET'], 'sent_at' => now()]);
        $this->actingAs($this->gc)->postJson(route('process-email.ai-summary'),
            ['type' => 'single_email', 'source_type' => 'proposal_email_log', 'source_id' => $hidden->id])->assertUnprocessable();
        $other = $this->staff('CreditTeamManager', 'foreign.synthetic@lfimovida.pt');
        [$theirs] = $this->creditProcess($other, '5006');
        $email = $this->email($theirs, $other);
        $this->postJson(route('process-email.ai-summary'), $this->single($email))->assertUnprocessable();
        $this->assertSame(0, $this->fake->calls);
    }

    public function test_empty_period_completes_without_provider_and_empty_single_is_safe(): void
    {
        $service = app(EmailAiSummarizer::class);
        $row = $service->request($this->gc, $this->period());
        $service->generate($row->id, $row->generation);
        $this->assertSame('completed', $row->fresh()->status);
        $this->assertSame(0, $this->fake->calls);
        [$proposal] = $this->creditProcess($this->gc, '5007');
        $empty = $this->email($proposal, body: '');
        $this->actingAs($this->gc)->postJson(route('process-email.ai-summary'), $this->single($empty))->assertUnprocessable();
    }

    #[\PHPUnit\Framework\Attributes\TestWith([null])]
    #[\PHPUnit\Framework\Attributes\TestWith([''])]
    #[\PHPUnit\Framework\Attributes\TestWith(['https://secret.test'])]
    public function test_malformed_output_fails_with_static_error(?string $output): void
    {
        [$proposal] = $this->creditProcess($this->gc, '5008');
        $row = app(EmailAiSummarizer::class)->request($this->gc, $this->single($this->email($proposal)));
        $this->fake->content = $output;
        app(EmailAiSummarizer::class)->generate($row->id, $row->generation);
        $payload = app(EmailAiSummarizer::class)->payload($row->fresh(), $this->gc);
        $this->assertSame('failed', $payload['status']);
        $this->assertNull($payload['text']);
        $this->assertSame(EmailAiSummarizer::ERROR, $payload['error']);
    }

    public function test_access_change_during_generation_and_old_result_access_are_revalidated(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '5009');
        $row = app(EmailAiSummarizer::class)->request($this->gc, $this->single($this->email($proposal)));
        $this->fake->during = fn () => $this->gc->syncRoles(['Consultant']);
        app(EmailAiSummarizer::class)->generate($row->id, $row->generation);
        $this->assertSame('failed', $row->fresh()->status);
        $this->assertNull($row->fresh()->summary);
        $this->actingAs($this->gc->fresh())->getJson(route('process-email.ai-summary-status', $row->id))->assertNotFound();
    }

    public function test_owned_completed_summary_is_denied_to_another_user(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '5010');
        $row = app(EmailAiSummarizer::class)->request($this->gc, $this->single($this->email($proposal)));
        app(EmailAiSummarizer::class)->generate($row->id, $row->generation);
        $ceo = $this->staff('CEO', 'ceo.synthetic@lfimovida.pt');
        $this->actingAs($ceo)->getJson(route('process-email.ai-summary-status', $row->id))->assertNotFound();
    }

    public function test_existing_shared_thread_exposes_other_mailbox_only_for_authorised_process(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '5021');
        $other = $this->staff('CreditTeamManager', 'shared.synthetic@lfimovida.pt');
        $shared = $this->email($proposal, $other, 'SYNTHETIC_SHARED_THREAD');
        $visible = $this->actingAs($this->gc)->getJson(route('process.email.thread', $proposal->id))->assertOk()->json('items');
        $this->assertContains($shared->id, array_column($visible, 'id'));
        $this->assertContains('SYNTHETIC_SHARED_THREAD', array_column($visible, 'body'));
        // Mailbox ownership alone does not grant access to someone else's process.
        $this->actingAs($other)->getJson(route('process.email.thread', $proposal->id))->assertForbidden();
        $this->assertSame(0, $this->fake->calls);
    }

    public function test_rgpd_withdrawal_during_call_deletes_mixed_summary_without_late_write(): void
    {
        [$proposal, , $consent] = $this->creditProcess($this->gc, '5011');
        [$neighbour] = $this->creditProcess($this->gc, '5012');
        $this->email($proposal);
        $this->email($neighbour);
        $row = app(EmailAiSummarizer::class)->request($this->gc, $this->period());
        $this->fake->during = function () use ($consent) {
            $result = RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));
            $this->assertSame(RgpdConsentWithdrawalService::RESULT_OK, $result);
        };
        app(EmailAiSummarizer::class)->generate($row->id, $row->generation);
        $this->assertNull(EmailAiSummary::find($row->id));
        $this->assertSame(0, DB::table('email_ai_summary_sources')->where('summary_id', $row->id)->count());
        $this->assertNotNull(ProcessEmail::where('proposal_id', $neighbour->id)->value('body_text'));
    }

    public function test_delete_cleanup_and_source_purge_during_generation_prevent_late_result(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '5013');
        $email = $this->email($proposal);
        $service = app(EmailAiSummarizer::class);
        $row = $service->request($this->gc, $this->single($email));
        $this->fake->during = fn () => $email->update(['body_text' => null, 'purged_at' => now()]);
        $service->generate($row->id, $row->generation);
        $this->assertSame('failed', $row->fresh()->status);
        AttachmentStore::deleteRowsFor($proposal->id);
        $this->assertNull(EmailAiSummary::find($row->id));
    }

    public function test_last_visit_is_per_user_and_snapshot_survives_next_visit(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-06T10:00:00+01:00'));
        $first = EmailAiSummaryController::visit($this->gc->id);
        $this->assertNull($first['from']);
        $this->assertTrue($first['first_visit']);
        Carbon::setTestNow(Carbon::parse('2026-10-06T12:00:00+01:00'));
        $second = EmailAiSummaryController::visit($this->gc->id);
        $this->assertSame($first['to'], $second['from']);
        $this->assertFalse($second['first_visit']);
        $another = $this->staff('CreditTeamManager', 'visit.synthetic@lfimovida.pt');
        $this->assertTrue(EmailAiSummaryController::visit($another->id)['first_visit']);
        EmailAiSummaryController::visit($this->gc->id);
        $this->assertSame('2026-10-06T10:00:00+01:00', $second['from']);
    }

    public function test_async_response_is_pending_before_provider_even_with_sync_queue(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '5014');
        $email = $this->email($proposal);
        ReleaseClientEarly::$sapi = 'apache2handler';
        $request = Request::create('/', 'POST', $this->single($email));
        $request->setUserResolver(fn () => $this->gc);
        $response = app(EmailAiSummaryController::class)->store($request, app(EmailAiSummarizer::class));
        $this->assertSame('sync', config('queue.default'));
        $this->assertSame(202, $response->getStatusCode());
        $this->assertSame('pending', $response->getData(true)['status']);
        $this->assertSame(0, $this->fake->calls);
        $this->assertTrue(ReleaseClientEarly::prepare($response));
        $this->assertSame('close', $response->headers->get('Connection'));
        $this->assertSame((string) strlen($response->getContent()), $response->headers->get('Content-Length'));
        $this->app->terminate();
        $this->assertSame(1, $this->fake->calls);
    }

    public function test_explicit_period_requires_offset_and_dst_instants_match(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-27T12:00:00Z'));
        $this->actingAs($this->gc)->postJson(route('process-email.ai-summary'),
            ['type' => 'period', 'from' => '2026-10-25T01:00:00', 'to' => '2026-10-25T02:00:00'])->assertUnprocessable();
        [$proposal] = $this->creditProcess($this->gc, '5015');
        $email = $this->email($proposal);
        $email->update(['sent_at' => Carbon::parse('2026-10-25T03:00:00Z')->setTimezone(config('app.timezone'))]);
        $sources = app(EmailSummarySources::class);
        $a = $sources->select($this->gc, ['type' => 'period', 'from' => '2026-10-25T01:00:00+01:00', 'to' => '2026-10-25T04:00:00+00:00']);
        $b = $sources->select($this->gc, ['type' => 'period', 'from' => '2026-10-25T00:00:00Z', 'to' => '2026-10-25T04:00:00Z']);
        $this->assertSame(1, $a['coverage']['total']);
        $this->assertSame($a['fingerprint'], $b['fingerprint']);
    }
}

class SummaryFakeProvider implements MidaProvider
{
    public int $calls = 0;

    public ?string $content = 'Foi pedida documentação. Aguarda-se resposta.';

    public mixed $during = null;

    public array $messages = [];

    public array $tools = [];

    public function name(): string
    {
        return 'synthetic';
    }

    public function chat(array $messages, array $tools = []): array
    {
        $this->calls++;
        $this->messages = $messages;
        $this->tools = $tools;
        if ($this->during) {
            ($this->during)();
        }

        return ['content' => $this->content, 'tool_calls' => [], 'finish_reason' => 'stop'];
    }
}

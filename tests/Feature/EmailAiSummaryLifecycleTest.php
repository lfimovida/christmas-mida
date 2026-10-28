<?php

namespace Tests\Feature;

use App\Http\Controllers\EmailAiSummaryController;
use App\Models\EmailAiSummary;
use App\Models\ProcessEmail;
use App\Models\ProposalEmailLog;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\ProcessClientEmailService;
use App\Services\ProcessEmail\EmailAiSummarizer;
use App\Services\ProcessEmail\EmailSummarySources;
use App\Services\ProcessEmail\MailboxRetention;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

class EmailAiSummaryLifecycleTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    private User $gc;

    private object $provider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        Http::preventStrayRequests();
        Storage::fake('private');
        Storage::fake('public');
        config(['process_email.ai_summaries' => true, 'services.mida.azure.endpoint' => 'https://synthetic.test', 'services.mida.azure.api_key' => 'fake-key']);
        $this->gc = $this->staff('CreditTeamManager', 'lifecycle.synthetic@lfimovida.pt');
        $this->provider = new class implements MidaProvider
        {
            public int $calls = 0;

            public mixed $during = null;

            public function name(): string
            {
                return 'synthetic';
            }

            public function chat(array $messages, array $tools = []): array
            {
                $this->calls++;
                if ($this->during) {
                    ($this->during)();
                }

                return ['content' => 'Resumo sintético local.', 'tool_calls' => [], 'finish_reason' => 'stop'];
            }
        };
        $this->app->instance(MidaProvider::class, $this->provider);
    }

    private function email($proposal, ?string $body = 'Texto sintético disponível'): ProcessEmail
    {
        return ProcessEmail::create(['proposal_id' => $proposal->id, 'user_id' => $this->gc->id,
            'direction' => 'in', 'matched_by' => ProcessEmail::MATCHED_BY_MANUAL,
            'message_id_hash' => sha1(uniqid('lifecycle', true)), 'subject' => 'Assunto sintético', 'body_text' => $body, 'sent_at' => now()]);
    }

    private function single(ProcessEmail $email): array
    {
        return ['type' => 'single_email', 'source_type' => 'process_email', 'source_id' => $email->id];
    }

    private function period(): array
    {
        return ['type' => 'period', 'from' => now()->subDay()->toIso8601String(), 'to' => now()->toIso8601String()];
    }

    public function test_unlink_physically_erases_mixed_derivatives_and_preserves_independent_summaries(): void
    {
        [$gone] = $this->creditProcess($this->gc, '6011');
        [$kept] = $this->creditProcess($this->gc, '6012');
        $email = $this->email($gone);
        $independent = $this->email($kept);
        $service = app(EmailAiSummarizer::class);
        $mixed = $service->request($this->gc, $this->period());
        $safe = $service->request($this->gc, $this->single($independent));
        $service->generate($mixed->id, $mixed->generation);
        $service->generate($safe->id, $safe->generation);

        $this->actingAs($this->gc)->postJson(route('process-email.unlink', $email->id))->assertRedirect();

        $this->assertNull(EmailAiSummary::find($mixed->id));
        $this->assertSame(0, DB::table('email_ai_summary_sources')->where('summary_id', $mixed->id)->count());
        $this->assertSame('completed', $safe->fresh()->status);
        $this->assertNull($email->fresh()->body_text);
        $this->assertNull($email->fresh()->proposal_id);
        $this->actingAs($this->gc)->getJson(route('process-email.ai-summary-status', $mixed->id))->assertNotFound();
        $service->generate($mixed->id, $mixed->generation);
        $this->assertNull(EmailAiSummary::find($mixed->id));
    }

    public function test_unlink_during_provider_call_cannot_leave_a_late_derived_row(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '6013');
        $email = $this->email($proposal);
        $service = app(EmailAiSummarizer::class);
        $row = $service->request($this->gc, $this->single($email));
        $this->provider->during = fn () => $this->actingAs($this->gc)->postJson(route('process-email.unlink', $email->id))->assertRedirect();
        $service->generate($row->id, $row->generation);
        $this->assertNull(EmailAiSummary::find($row->id));
        $this->assertSame(0, DB::table('email_ai_summary_sources')->where('summary_id', $row->id)->count());
    }

    public function test_missing_bodies_are_not_counted_as_analysed_and_unlinked_index_never_enters_the_payload(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '6014');
        $this->email($proposal);
        $missing = $this->email($proposal, null);
        $index = $this->email($proposal, 'INDEX_SECRET');
        $index->update(['proposal_id' => null]);
        $selection = app(EmailSummarySources::class)->select($this->gc, $this->period());
        $this->assertSame(2, $selection['coverage']['total']);
        $this->assertSame(1, $selection['coverage']['selected']);
        $this->assertSame(1, $selection['coverage']['unavailable']);
        $this->assertTrue($selection['coverage']['partial']);
        $this->assertCount(1, $selection['payload']);
        $this->assertStringNotContainsString('INDEX_SECRET', json_encode($selection['payload']));
        $this->assertContains($missing->id, array_column($selection['links'], 'source_id'));
    }

    public function test_platform_sources_follow_current_timeline_eligibility(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '6015');
        ProposalEmailLog::create(['recipient_email' => 'synthetic@bank.test', 'proposal_id' => $proposal->id, 'email_type_key' => ProcessClientEmailService::TYPE_KEY, 'subject' => 'CLIENT_LOG_SECRET', 'sent_at' => now(), 'context' => ['body_preview' => 'CLIENT_LOG_SECRET']]);
        $allowed = ProposalEmailLog::create(['recipient_email' => 'synthetic@bank.test', 'proposal_id' => $proposal->id, 'email_type_key' => 'process_note', 'subject' => 'Nota enviada', 'sent_at' => now(), 'context' => ['body_preview' => 'Conteúdo sintético']]);
        $selection = app(EmailSummarySources::class)->select($this->gc, $this->period());
        $this->assertSame(1, $selection['coverage']['total']);
        $this->assertSame([$allowed->id], array_column($selection['links'], 'source_id'));
        $this->assertStringNotContainsString('CLIENT_LOG_SECRET', json_encode($selection['payload']));
    }

    public function test_withdrawal_of_log_only_sources_erases_pending_and_completed_derivatives(): void
    {
        [$proposal, , $consent] = $this->creditProcess($this->gc, '6016');
        $log = ProposalEmailLog::create(['recipient_email' => 'synthetic@bank.test', 'proposal_id' => $proposal->id, 'email_type_key' => 'process_note', 'subject' => 'Envio sintético', 'sent_at' => now(), 'context' => ['body_preview' => 'Texto sintético']]);
        $service = app(EmailAiSummarizer::class);
        $row = $service->request($this->gc, ['type' => 'single_email', 'source_type' => 'proposal_email_log', 'source_id' => $log->id]);
        $this->provider->during = fn () => RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));
        $service->generate($row->id, $row->generation);
        $this->assertNull(EmailAiSummary::find($row->id));
        $this->assertSame(0, DB::table('email_ai_summary_sources')->where('summary_id', $row->id)->count());
    }

    #[DataProvider('deleteRoutes')]
    public function test_both_hard_delete_endpoints_erase_private_derivatives_without_affecting_other_processes(string $route): void
    {
        $this->gc->syncRoles(['CEO']);
        [$gone] = $this->creditProcess($this->gc, '6017');
        [$kept] = $this->creditProcess($this->gc, '6018');
        $service = app(EmailAiSummarizer::class);
        $row = $service->request($this->gc, $this->single($this->email($gone)));
        $safe = $service->request($this->gc, $this->single($this->email($kept)));
        $service->generate($row->id, $row->generation);
        $this->actingAs($this->gc)->delete(route($route, $gone->id))->assertSuccessful();
        $this->assertNull(EmailAiSummary::find($row->id));
        $this->assertSame(0, DB::table('email_ai_summary_sources')->where('summary_id', $row->id)->count());
        $this->assertNotNull($safe->fresh());
        $service->generate($row->id, $row->generation);
        $this->assertNull(EmailAiSummary::find($row->id));
    }

    public static function deleteRoutes(): array
    {
        return [['process.delete'], ['proposal.delete-funding']];
    }

    public function test_partial_cleanup_rolls_back_new_innodb_artifacts_and_retry_is_idempotent(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '6019');
        $service = app(EmailAiSummarizer::class);
        $row = $service->request($this->gc, $this->single($this->email($proposal)));
        $service->generate($row->id, $row->generation);
        $fail = true;
        DB::connection()->beforeExecuting(function ($sql) use (&$fail) {
            if ($fail && str_starts_with($sql, 'delete from `email_ai_summary_sources`')) {
                $fail = false;
                throw new \RuntimeException('Synthetic cleanup interruption');
            }
        });
        try {
            EmailAiSummary::purgeProposal($proposal->id);
            $this->fail('The injected interruption was not reached.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Synthetic cleanup interruption', $e->getMessage());
        }
        $this->assertNotNull(EmailAiSummary::find($row->id));
        $this->assertSame(1, DB::table('email_ai_summary_sources')->where('summary_id', $row->id)->count());
        EmailAiSummary::purgeProposal($proposal->id);
        EmailAiSummary::purgeProposal($proposal->id);
        $this->assertNull(EmailAiSummary::find($row->id));
        $this->assertSame(0, DB::table('email_ai_summary_sources')->where('summary_id', $row->id)->count());
    }

    public function test_account_retention_removes_private_summaries_links_and_visit_marker_on_loss_of_eligibility(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '6020');
        $service = app(EmailAiSummarizer::class);
        $row = $service->request($this->gc, $this->single($this->email($proposal)));
        EmailAiSummaryController::visit($this->gc->id);
        $this->gc->syncRoles(['Consultant']);
        MailboxRetention::sweep();
        $this->assertNull(EmailAiSummary::find($row->id));
        $this->assertSame(0, DB::table('email_ai_summary_sources')->where('summary_id', $row->id)->count());
        $this->assertSame(0, DB::table('email_mailbox_visits')->where('user_id', $this->gc->id)->count());
    }

    public function test_feature_disable_does_not_erase_eligible_account_visit_marker(): void
    {
        EmailAiSummaryController::visit($this->gc->id);
        config(['process_email.enabled' => false]);
        MailboxRetention::sweep();
        $this->assertSame(1, DB::table('email_mailbox_visits')->where('user_id', $this->gc->id)->count());
    }

    public function test_period_with_only_missing_local_bodies_does_not_call_provider(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '6021');
        $this->email($proposal, null);
        $service = app(EmailAiSummarizer::class);
        $row = $service->request($this->gc, $this->period());
        $service->generate($row->id, $row->generation);
        $this->assertSame(0, $this->provider->calls);
        $this->assertSame('completed', $row->fresh()->status);
        $this->assertSame(0, $row->coverage['selected']);
        $this->assertSame(1, $row->coverage['unavailable']);
        $this->assertTrue($row->coverage['partial']);
    }

    public function test_previous_summary_version_is_not_restored_by_polling_or_reused_as_cache(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '6025');
        $service = app(EmailAiSummarizer::class);
        $criteria = $this->single($this->email($proposal));
        $row = $service->request($this->gc, $criteria);
        $service->generate($row->id, $row->generation);
        $row->update(['prompt_version' => 'lf-100455-v1', 'cache_key' => hash('sha256', 'legacy cache fixture')]);
        // B2 — a remembered id from an older prompt reads as stale, never as current text nor as a 404.
        $this->actingAs($this->gc)->getJson(route('process-email.ai-summary-status', $row->id))->assertOk()
            ->assertJsonPath('stale', true)->assertJsonPath('status', 'failed')->assertJsonPath('text', null)
            ->assertJsonPath('coverage', null)->assertJsonPath('error', EmailAiSummarizer::ERROR);
        $this->assertNull($row->fresh()->summary);
        $fresh = $service->request($this->gc, $criteria);
        $this->assertNotSame($row->id, $fresh->id);
        $this->assertSame(EmailAiSummarizer::VERSION, $fresh->prompt_version);
        $this->assertSame('pending', $fresh->status);
    }

    public function test_eligible_log_preview_is_used_when_duplicate_process_source_has_no_local_body(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '6024');
        $email = $this->email($proposal, null);
        $email->update(['message_id' => '<duplicate@synthetic.test>']);
        ProposalEmailLog::create(['recipient_email' => 'synthetic@bank.test', 'proposal_id' => $proposal->id,
            'email_type_key' => 'process_note', 'message_id' => 'duplicate@synthetic.test',
            'subject' => 'Synthetic preview', 'sent_at' => now(), 'context' => ['body_preview' => 'Eligible local preview']]);
        $selection = app(EmailSummarySources::class)->select($this->gc, $this->period());
        $this->assertSame(1, $selection['coverage']['total']);
        $this->assertSame(1, $selection['coverage']['selected']);
        $this->assertSame(0, $selection['coverage']['unavailable']);
        $this->assertSame('proposal_email_log', $selection['payload'][0]['source_type']);
        $this->assertCount(2, $selection['links']);
    }

    public function test_mailbox_supplies_summary_controls_and_keeps_snapshot_through_filters_and_pagination(): void
    {
        $this->connectMailbox($this->gc);
        [$proposal] = $this->creditProcess($this->gc, '6022');
        $email = $this->email($proposal);
        $period = EmailAiSummaryController::visit($this->gc->id);
        foreach ([[], ['pasta' => 'recebidos', 'q' => 'Fonte', 'page' => 2], ['email' => $email->id]] as $filters) {
            $this->actingAs($this->gc)->get(route('process-email.inbox', $filters + ['summary_visit' => $period['snapshot']]))
                ->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('ProcessEmail/Inbox')->where('aiEnabled', true)
                ->where('summaryPeriod', $period));
        }
        $this->actingAs($this->gc)->get(route('process-email.inbox', ['email' => $email->id, 'summary_visit' => $period['snapshot']]))
            ->assertInertia(fn (Assert $page) => $page->where('selected.can_summarize', true));
        $email->update(['body_text' => null]);
        $this->get(route('process-email.inbox', ['email' => $email->id, 'summary_visit' => $period['snapshot']]))
            ->assertInertia(fn (Assert $page) => $page->where('selected.can_summarize', false));
    }

    public function test_visit_snapshot_starts_a_fresh_period_after_account_marker_cleanup(): void
    {
        $period = EmailAiSummaryController::visit($this->gc->id);
        EmailAiSummary::forgetUser($this->gc->id);
        $this->actingAs($this->gc)->get(route('process-email.inbox', ['summary_visit' => $period['snapshot']]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('summaryPeriod.first_visit', true)
            ->where('summaryPeriod.from', null)
            ->where('summaryPeriod.snapshot', fn ($snapshot) => $snapshot !== $period['snapshot']));
        $this->assertDatabaseHas('email_mailbox_visits', ['user_id' => $this->gc->id]);
    }

    public function test_deleted_account_with_no_mailbox_is_still_reached_by_retention_sweep(): void
    {
        [$proposal] = $this->creditProcess($this->gc, '6023');
        $row = app(EmailAiSummarizer::class)->request($this->gc, $this->single($this->email($proposal)));
        EmailAiSummaryController::visit($this->gc->id);
        // Model an already deleted account without violating unrelated
        // legacy user foreign keys in this fixture's proposal.
        $missing = $this->gc->id + 1000000;
        $row->update(['requested_by' => $missing]);
        DB::table('email_mailbox_visits')->where('user_id', $this->gc->id)->update(['user_id' => $missing]);
        MailboxRetention::sweep();
        $this->assertNull($row->fresh());
        $this->assertSame(0, DB::table('email_ai_summary_sources')->where('summary_id', $row->id)->count());
        $this->assertSame(0, DB::table('email_mailbox_visits')->where('user_id', $missing)->count());
    }
}

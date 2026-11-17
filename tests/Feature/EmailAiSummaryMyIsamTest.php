<?php

namespace Tests\Feature;

use App\Models\EmailAiSummary;
use App\Models\ProcessEmail;
use App\Models\ProposalRgpdConsent;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\ProcessEmail\AttachmentStore;
use App\Services\ProcessEmail\EmailAiSummarizer;
use App\Services\ProcessEmail\MailboxLinker;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/** Real independent PDO sessions and a MyISAM source, only in the guarded test DB. */
class EmailAiSummaryMyIsamTest extends TestCase
{
    use DatabaseMigrations, MakesProcessEmailFixtures;

    private User $gc;

    private ProcessEmail $email;

    private object $provider;

    public function runDatabaseMigrations()
    {
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame(DB::connection()->getConfig('database'), DB::selectOne('SELECT DATABASE() AS db')->db);
        $this->refreshTestDatabase();
        $this->beforeApplicationDestroyed(static function () {
            RefreshDatabaseState::$migrated = false;
        });
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame(DB::connection()->getConfig('database'), DB::selectOne('SELECT DATABASE() AS db')->db);
        DB::statement('ALTER TABLE process_emails ENGINE=MyISAM');
        config(['database.connections.summary_peer' => array_replace(DB::connection()->getConfig(), ['name' => 'summary_peer'])]);
        DB::purge('summary_peer');
        $this->assertSame('summary_peer', DB::connection('summary_peer')->getName());
        $this->assertNotSame(DB::connection()->getPdo(), DB::connection('summary_peer')->getPdo());
        $this->assertSame(DB::connection()->getConfig('database'), DB::connection('summary_peer')->selectOne('SELECT DATABASE() AS db')->db);
        DB::connection('summary_peer')->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $this->setUpProcessEmail();
        Http::preventStrayRequests();
        Mail::fake();
        Storage::fake('private');
        config(['process_email.ai_summaries' => true, 'services.mida.azure.endpoint' => 'https://synthetic.test', 'services.mida.azure.api_key' => 'fake-key']);
        $this->gc = $this->staff('CreditTeamManager', 'mysql.synthetic@lfimovida.pt');
        [$proposal] = $this->creditProcess($this->gc, '6111');
        $this->email = ProcessEmail::create(['proposal_id' => $proposal->id, 'user_id' => $this->gc->id,
            'direction' => 'in', 'matched_by' => ProcessEmail::MATCHED_BY_MANUAL,
            'message_id_hash' => sha1('mysql-fixture'), 'subject' => 'Fonte sintética', 'body_text' => 'Corpo sintético local', 'sent_at' => now()]);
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

                return ['content' => 'Resumo sintético.', 'tool_calls' => [], 'finish_reason' => 'stop'];
            }
        };
        $this->app->instance(MidaProvider::class, $this->provider);
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection('mysql');
        DB::disconnect('summary_peer');
        parent::tearDown();
    }

    private function criteria(): array
    {
        return ['type' => 'single_email', 'source_type' => 'process_email', 'source_id' => $this->email->id];
    }

    private function fromPeer(callable $callback): mixed
    {
        DB::setDefaultConnection('summary_peer');
        try {
            return $callback();
        } finally {
            DB::setDefaultConnection('mysql');
        }
    }

    public function test_two_connections_cannot_claim_the_same_generation_and_retry_after_rollback_works(): void
    {
        $service = app(EmailAiSummarizer::class);
        $row = $service->request($this->gc, $this->criteria());
        $primary = DB::connection();
        $primary->beginTransaction();
        try {
            $this->assertSame(1, $primary->table('email_ai_summaries')->where('id', $row->id)->whereNull('started_at')->update(['started_at' => now()]));
            try {
                DB::connection('summary_peer')->table('email_ai_summaries')->where('id', $row->id)->whereNull('started_at')->update(['started_at' => now()]);
                $this->fail('The other connection must wait for the uncommitted claim.');
            } catch (\Illuminate\Database\QueryException $e) {
                $this->assertSame(1205, (int) $e->errorInfo[1]);
            }
        } finally {
            $primary->rollBack();
        }
        $this->fromPeer(fn () => $service->generate($row->id, $row->generation));
        $service->generate($row->id, $row->generation);
        $this->assertSame(1, $this->provider->calls);
        $this->assertSame('completed', $row->fresh()->status);
    }

    public function test_peer_unlink_during_provider_erases_myisam_source_and_all_derived_innodb_rows(): void
    {
        $service = app(EmailAiSummarizer::class);
        $row = $service->request($this->gc, $this->criteria());
        $this->provider->during = fn () => $this->fromPeer(fn () => app(MailboxLinker::class)->unlink(User::findOrFail($this->gc->id), ProcessEmail::findOrFail($this->email->id)));
        $service->generate($row->id, $row->generation);
        $this->assertNull($this->email->fresh()->body_text);
        $this->assertNull(EmailAiSummary::find($row->id));
        $this->assertSame(0, DB::table('email_ai_summary_sources')->where('summary_id', $row->id)->count());
        $this->assertSame('MyISAM', DB::selectOne("SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='process_emails'")->engine);
    }

    public function test_source_removed_between_selection_and_insert_cannot_create_orphan_derivatives(): void
    {
        $interleaved = false;
        DB::connection()->beforeExecuting(function ($sql) use (&$interleaved) {
            if (! $interleaved && str_starts_with($sql, 'SELECT GET_LOCK')) {
                $interleaved = true;
                $this->fromPeer(fn () => app(MailboxLinker::class)->unlink(User::findOrFail($this->gc->id), ProcessEmail::findOrFail($this->email->id)));
            }
        });
        try {
            app(EmailAiSummarizer::class)->request($this->gc, $this->criteria());
            $this->fail('A source invalidated during request preparation must be rejected.');
        } catch (ValidationException) {
            $this->assertTrue($interleaved);
        }
        $this->assertNull($this->email->fresh()->body_text);
        $this->assertSame(0, EmailAiSummary::count());
        $this->assertSame(0, DB::table('email_ai_summary_sources')->count());
        $this->assertSame(0, $this->provider->calls);
    }

    public function test_request_blocks_peer_unlink_until_links_are_committed_and_releases_after_exception(): void
    {
        $interleaved = false;
        DB::connection()->beforeExecuting(function ($sql) use (&$interleaved) {
            if (! $interleaved && str_starts_with($sql, 'insert ignore into `email_ai_summaries`')) {
                $interleaved = true;
                try {
                    $this->fromPeer(fn () => app(MailboxLinker::class)->unlink(User::findOrFail($this->gc->id), ProcessEmail::findOrFail($this->email->id)));
                    $this->fail('The source eraser must wait for the request lifecycle lock.');
                } catch (\RuntimeException $e) {
                    $this->assertSame('Email summary lifecycle is busy. Retry later.', $e->getMessage());
                }
            }
        });
        $row = app(EmailAiSummarizer::class)->request($this->gc, $this->criteria());
        $this->assertTrue($interleaved);
        $this->assertNotNull($this->email->fresh()->body_text);
        $this->fromPeer(fn () => app(MailboxLinker::class)->unlink(User::findOrFail($this->gc->id), ProcessEmail::findOrFail($this->email->id)));
        $this->assertNull($row->fresh());
        $this->assertSame(0, DB::table('email_ai_summary_sources')->count());
        try {
            EmailAiSummary::withProcessLocks([6111, 6111], static fn () => throw new \RuntimeException('Synthetic lock interruption'));
        } catch (\RuntimeException $e) {
            $this->assertSame('Synthetic lock interruption', $e->getMessage());
        }
        $this->assertSame('released', $this->fromPeer(fn () => EmailAiSummary::withProcessLocks([6111], static fn () => 'released')));
    }

    public function test_peer_withdrawal_during_generation_cannot_recreate_myisam_data(): void
    {
        $service = app(EmailAiSummarizer::class);
        $row = $service->request($this->gc, $this->criteria());
        $this->provider->during = fn () => $this->fromPeer(function () {
            $consent = ProposalRgpdConsent::where('proposal_id', $this->email->proposal_id)->firstOrFail();
            $this->assertSame(RgpdConsentWithdrawalService::RESULT_OK,
                RgpdConsentWithdrawalService::withdraw($consent, $consent->client_nif, Request::create('/', 'POST')));
        });
        $service->generate($row->id, $row->generation);
        $this->assertNotNull($this->email->fresh()->purged_at);
        $this->assertNull(EmailAiSummary::find($row->id));
        $this->assertSame(0, DB::table('email_ai_summary_sources')->where('summary_id', $row->id)->count());
        $service->generate($row->id, $row->generation);
        $this->assertSame(1, $this->provider->calls);
    }

    public function test_cleanup_failure_does_not_delete_myisam_sources_before_derived_cleanup_and_retry_works(): void
    {
        $service = app(EmailAiSummarizer::class);
        $row = $service->request($this->gc, $this->criteria());
        $service->generate($row->id, $row->generation);
        $fail = true;
        DB::connection()->beforeExecuting(function ($sql) use (&$fail) {
            if ($fail && str_starts_with($sql, 'delete from `email_ai_summary_sources`')) {
                $fail = false;
                throw new \RuntimeException('Synthetic cleanup interruption');
            }
        });
        try {
            AttachmentStore::deleteRowsFor((int) $this->email->proposal_id);
            $this->fail('Expected the injected interruption.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Synthetic cleanup interruption', $e->getMessage());
        }
        $this->assertNotNull($this->email->fresh());
        $this->assertNotNull($row->fresh());
        AttachmentStore::deleteRowsFor((int) $this->email->proposal_id);
        AttachmentStore::deleteRowsFor((int) $this->email->proposal_id);
        $this->assertNull($this->email->fresh());
        $this->assertNull($row->fresh());
        $this->assertSame(0, DB::table('email_ai_summary_sources')->where('summary_id', $row->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['process.delete'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['proposal.delete-funding'])]
    public function test_outer_delete_rollback_does_not_restore_derivatives_after_myisam_source_erasure(string $route): void
    {
        $service = app(EmailAiSummarizer::class);
        $row = $service->request($this->gc, $this->criteria());
        $service->generate($row->id, $row->generation);
        $this->gc->syncRoles(['CEO']);
        $fail = true;
        DB::connection()->beforeExecuting(function ($sql) use (&$fail) {
            if ($fail && str_starts_with($sql, 'delete from `proposals`')) {
                $fail = false;
                throw new \RuntimeException('SYNTHETIC_SECRET_DELETE_FAILURE');
            }
        });
        $response = $this->actingAs($this->gc)->deleteJson(route($route, $this->email->proposal_id))->assertStatus(500);
        $this->assertStringNotContainsString('SYNTHETIC_SECRET_DELETE_FAILURE', $response->getContent());
        $this->assertNull($this->email->fresh());
        $this->assertNull($row->fresh());
        $this->assertSame(0, DB::table('email_ai_summary_sources')->where('summary_id', $row->id)->count());
        $this->deleteJson(route($route, $this->email->proposal_id))->assertSuccessful();
        $service->generate($row->id, $row->generation);
        $this->assertNull($row->fresh());
    }

    public function test_outer_withdrawal_rollback_does_not_restore_derivatives_after_myisam_source_erasure(): void
    {
        $service = app(EmailAiSummarizer::class);
        $row = $service->request($this->gc, $this->criteria());
        $service->generate($row->id, $row->generation);
        $consent = ProposalRgpdConsent::where('proposal_id', $this->email->proposal_id)->firstOrFail();
        $nif = $consent->client_nif;
        $fail = true;
        DB::connection()->beforeExecuting(function ($sql) use (&$fail) {
            if ($fail && str_starts_with($sql, 'update `account_holders`') && str_contains($sql, '`name`')) {
                $fail = false;
                throw new \RuntimeException('Synthetic late withdrawal interruption');
            }
        });
        $this->assertSame(RgpdConsentWithdrawalService::RESULT_PENDING_ERASURE,
            RgpdConsentWithdrawalService::withdraw($consent, $nif, Request::create('/', 'POST')));
        $this->assertFalse($fail, 'The late anonymisation interruption was reached.');
        $this->assertNotNull($consent->fresh()->rejected_at);
        $this->assertTrue(RgpdConsentWithdrawalService::hasPendingErasure($consent->proposal_id));
        $this->assertNotNull($this->email->fresh()->purged_at);
        $this->assertNull($row->fresh());
        $this->assertSame(0, DB::table('email_ai_summary_sources')->where('summary_id', $row->id)->count());
        $this->assertSame(RgpdConsentWithdrawalService::RESULT_PENDING_ERASURE,
            RgpdConsentWithdrawalService::withdraw($consent->fresh(), $nif, Request::create('/', 'POST')));
        RgpdConsentWithdrawalService::reconcileWithdrawal($consent->proposal_id);
        $this->assertFalse(RgpdConsentWithdrawalService::hasPendingErasure($consent->proposal_id));
        $this->assertSame(RgpdConsentWithdrawalService::RESULT_ALREADY_WITHDRAWN,
            RgpdConsentWithdrawalService::withdraw($consent->fresh(), $nif, Request::create('/', 'POST')));
    }
}

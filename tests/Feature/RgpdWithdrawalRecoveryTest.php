<?php

namespace Tests\Feature;

use App\Models\EmailAiSummary;
use App\Models\MidaConversation;
use App\Models\MidaMemory;
use App\Models\ProcessEmail;
use App\Models\ProposalEmailLog;
use App\Services\Mida\MidaFragmentStore;
use App\Services\ProcessEmail\EmailSummarySources;
use App\Services\RgpdConsentWithdrawalService as Withdrawal;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

class RgpdWithdrawalRecoveryTest extends TestCase
{
    use DatabaseTruncation, MakesProcessEmailFixtures;

    private bool $isolatedDatabaseConfirmed = false;

    public static function tearDownAfterClass(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDownAfterClass();
    }

    protected function beforeTruncatingDatabase(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());
        \Tests\Support\MidaTestDatabase::confirm(app());
        $this->isolatedDatabaseConfirmed = true;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        Storage::fake('private');
        Storage::fake('public');
        config(['process_email.ai_summaries' => true, 'services.mida.enabled' => false]);
        config(['database.connections.withdrawal_peer' => array_replace(DB::connection()->getConfig(), ['name' => 'withdrawal_peer'])]);
        DB::purge('withdrawal_peer');
    }

    protected function tearDown(): void
    {
        try {
            if ($this->isolatedDatabaseConfirmed) {
                DB::disconnect('withdrawal_peer');
                DB::disconnect('mida_lifecycle_gate');
                $this->truncateTablesForAllConnections();
            }
        } finally {
            parent::tearDown();
        }
    }

    private function scenario(): array
    {
        $user = $this->staff('CEO', 'withdrawal@synthetic.test');
        [$proposal, $holder, $consent] = $this->creditProcess($user, 'WITHDRAWAL-RECOVERY', 'Synthetic Holder');
        $consent->forceFill(['marketing_consent' => true])->save();
        $holder->forceFill(['whatsapp_opt_in' => true, 'whatsapp_opt_in_at' => now(), 'whatsapp_opt_in_source' => 'rgpd_page'])->save();
        $email = ProcessEmail::create([
            'proposal_id' => $proposal->id, 'user_id' => $user->id, 'direction' => 'in',
            'matched_by' => ProcessEmail::MATCHED_BY_MANUAL, 'message_id_hash' => sha1('withdrawal-recovery'),
            'subject' => 'Synthetic source', 'body_text' => 'SYNTHETIC_PRIVATE', 'sent_at' => now(),
        ]);
        $summary = EmailAiSummary::create(['requested_by' => $user->id, 'cache_key' => hash('sha256', 'withdrawal-summary'),
            'type' => 'single_email', 'fingerprint' => hash('sha256', 'synthetic'), 'prompt_version' => 'synthetic',
            'generation' => (string) \Illuminate\Support\Str::uuid(), 'status' => 'completed', 'criteria' => [], 'coverage' => [], 'summary' => 'SYNTHETIC_PRIVATE']);
        DB::table('email_ai_summary_sources')->insert(['summary_id' => $summary->id, 'proposal_id' => $proposal->id,
            'source_type' => 'process_email', 'source_id' => $email->id, 'version' => hash('sha256', 'synthetic')]);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Synthetic withdrawal']);
        $message = $chat->messages()->create(['role' => 'assistant', 'content_format' => 'fragments']);
        $store = app(MidaFragmentStore::class);
        $versions = $store->snapshot([$proposal->id], $user);
        $store->write($message, [['proposal_id' => $proposal->id, 'content' => 'SYNTHETIC_PRIVATE']], $user, $versions);
        $memory = MidaMemory::create(['user_id' => $user->id, 'key' => 'legacy_process',
            'value' => 'SYNTHETIC_PRIVATE process '.$proposal->number, 'source' => 'stated', 'last_used_at' => now()]);

        return [$user, $proposal, $holder, $consent, $email, $summary, $message, $memory];
    }

    private function assertRecorded($proposal, $consent): void
    {
        $peer = DB::connection('withdrawal_peer');
        $this->assertNotNull($peer->table('proposal_rgpd_consents')->where('id', $consent->id)->value('rejected_at'));
        $this->assertSame('Recusado RGPD', $peer->table('proposals')->where('id', $proposal->id)->value('stage'));
        $this->assertTrue($peer->table('rgpd_withdrawal_erasures')->where('proposal_id', $proposal->id)->where('consent_id', $consent->id)->exists());
        $this->assertNotNull($consent->fresh()->rejected_at);
        $this->assertFalse((bool) $consent->fresh()->marketing_consent);
        $this->assertSame('Recusado RGPD', $proposal->fresh()->stage);
        $this->assertTrue($proposal->fresh()->rgpdWithdrawn());
        $this->assertTrue(Withdrawal::hasPendingErasure($proposal->id));
        $this->assertDatabaseHas('rgpd_withdrawal_erasures', ['proposal_id' => $proposal->id, 'consent_id' => $consent->id]);
        $holder = $proposal->fresh()->proposalDetails->accountHolders->first();
        $this->assertNotNull($holder);
        $this->assertFalse((bool) $holder->whatsapp_opt_in);
    }

    private function assertUnavailable($user, $email): void
    {
        try {
            app(EmailSummarySources::class)->select($user, ['type' => 'single_email', 'source_type' => 'process_email', 'source_id' => $email->id]);
            $this->fail('A withdrawn source must never reach a new summary.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('summary', $e->errors());
        }
    }

    public static function occupiedLocks(): array
    {
        return [['summary', 'InnoDB'], ['mida', 'InnoDB'], ['summary', 'MyISAM'], ['mida', 'MyISAM']];
    }

    #[DataProvider('occupiedLocks')]
    public function test_busy_auxiliary_lock_records_withdrawal_before_cleanup_and_recovers(string $kind, string $engine): void
    {
        DB::statement('ALTER TABLE process_emails ENGINE='.$engine);
        [$user, $proposal, , $consent, $email, $summary, $message] = $this->scenario();
        $peer = DB::connection('withdrawal_peer');
        $this->assertNotSame(DB::connection()->getPdo(), $peer->getPdo());
        $hash = substr(hash('sha256', DB::connection()->getDatabaseName()), 0, 16);
        $name = $kind === 'summary' ? 'lf-email-summary:'.$hash.':'.$proposal->id : 'mida-rgpd:'.$hash.':process:'.$proposal->id;
        $this->assertSame(1, (int) $peer->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$name])->acquired);
        try {
            $this->assertSame(Withdrawal::RESULT_PENDING_ERASURE, Withdrawal::withdraw($consent, '245678913', Request::create('/', 'POST')));
            $this->assertRecorded($proposal, $consent);
            $this->assertUnavailable($user, $email);
            $this->assertSame(Withdrawal::PURGED_PLACEHOLDER, $consent->fresh()->client_name);
            $this->assertNull($consent->fresh()->client_nif);
            $this->assertSame(Withdrawal::PURGED_PLACEHOLDER, $proposal->fresh()->proposalDetails->accountHolders->first()->name);
            $this->assertNull($email->fresh()->body_text);
            $this->assertNull(EmailAiSummary::find($summary->id));
        } finally {
            $peer->selectOne('SELECT RELEASE_LOCK(?) AS released', [$name]);
        }
        Withdrawal::reconcileWithdrawal($proposal->id);
        $this->assertFalse(Withdrawal::hasPendingErasure($proposal->id));
        $this->assertNull(EmailAiSummary::find($summary->id));
        $this->assertNull($email->fresh()->body_text);
        $this->assertDatabaseMissing('mida_message_fragments', ['message_id' => $message->id, 'content' => 'SYNTHETIC_PRIVATE']);
        $this->assertSame(Withdrawal::RESULT_ALREADY_WITHDRAWN, Withdrawal::withdraw($consent->fresh(), '245678913', Request::create('/', 'POST')));
        Withdrawal::reconcileWithdrawal($proposal->id);
    }

    public function test_unavailable_gate_cannot_undo_the_primary_withdrawal(): void
    {
        [$user, $proposal, , $consent, $email, , $message, $memory] = $this->scenario();
        $fail = true;
        app(MidaFragmentStore::class)->lifecycleConnection()->beforeExecuting(function () use (&$fail) {
            if ($fail) {
                throw new \RuntimeException('Synthetic unavailable auxiliary connection');
            }
        });
        $this->assertSame(Withdrawal::RESULT_PENDING_ERASURE, Withdrawal::withdraw($consent, '245678913', Request::create('/', 'POST')));
        $this->assertRecorded($proposal, $consent);
        $this->assertUnavailable($user, $email);
        $this->assertSame(Withdrawal::PURGED_PLACEHOLDER, $consent->fresh()->client_name);
        $this->assertNull($consent->fresh()->client_nif);
        $this->assertSame(Withdrawal::PURGED_PLACEHOLDER, $proposal->fresh()->proposalDetails->accountHolders->first()->name);
        $this->assertNull($email->fresh()->body_text);
        $this->assertNotNull(MidaMemory::find($memory->id));
        $fail = false;
        $this->assertStringNotContainsString('SYNTHETIC_PRIVATE', app(MidaFragmentStore::class)->renderMessages([$message->id])[$message->id]);
        Withdrawal::reconcileWithdrawal($proposal->id);
        $this->assertFalse(Withdrawal::hasPendingErasure($proposal->id));
        $this->assertNull($email->fresh()->body_text);
    }

    public function test_failed_cleanup_is_persistent_retryable_and_does_not_rewrite_rejection(): void
    {
        [$user, $proposal, , $consent, $email, , $message, $memory] = $this->scenario();
        $fail = true;
        DB::connection()->beforeExecuting(function ($sql) use (&$fail) {
            if ($fail && str_starts_with($sql, 'delete from `email_ai_summary_sources`')) {
                throw new \RuntimeException('Synthetic interrupted cleanup');
            }
        });
        $this->assertSame(Withdrawal::RESULT_PENDING_ERASURE, Withdrawal::withdraw($consent, '245678913', Request::create('/', 'POST')));
        $this->assertRecorded($proposal, $consent);
        $this->assertUnavailable($user, $email);
        $store = app(MidaFragmentStore::class);
        $this->assertStringNotContainsString('SYNTHETIC_PRIVATE', $store->renderMessages([$message->id])[$message->id]);
        $this->assertSame(0, $store->memorySnapshot([['id' => $memory->id, 'key' => $memory->key, 'value' => $memory->value]], $user)[$memory->id]);
        $rejectedAt = $consent->fresh()->rejected_at->toDateTimeString();
        $this->artisan('mida:reconcile-erasures')->assertFailed();
        $this->assertTrue(Withdrawal::hasPendingErasure($proposal->id));
        $this->assertGreaterThan(0, DB::table('rgpd_withdrawal_erasures')->where('proposal_id', $proposal->id)->value('attempts'));
        $fail = false;
        $this->artisan('mida:reconcile-erasures')->assertSuccessful();
        $this->assertFalse(Withdrawal::hasPendingErasure($proposal->id));
        $this->assertSame($rejectedAt, $consent->fresh()->rejected_at->toDateTimeString());
        $this->assertNull($email->fresh()->body_text);
        $this->artisan('mida:reconcile-erasures')->assertSuccessful();
    }

    public function test_recovery_redacts_late_client_notification_logs_after_holders_were_anonymised(): void
    {
        [, $proposal, $holder, $consent] = $this->scenario();
        $clientEmail = $consent->client_email;
        $fail = true;
        DB::connection()->beforeExecuting(function ($sql) use (&$fail) {
            if ($fail && str_starts_with($sql, 'delete from `email_ai_summary_sources`')) {
                throw new \RuntimeException('Synthetic interrupted cleanup');
            }
        });
        $this->assertSame(Withdrawal::RESULT_PENDING_ERASURE, Withdrawal::withdraw($consent, '245678913', Request::create('/', 'POST')));
        $fail = false;
        Withdrawal::reconcileWithdrawal($proposal->id, false);
        $this->assertSame(Withdrawal::PURGED_PLACEHOLDER, $holder->fresh()->name);
        $this->assertTrue(Withdrawal::hasPendingErasure($proposal->id));
        $logIds = [];
        foreach (['rgpd_consent_rejected', 'funding_cancelled_client', ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE] as $type) {
            $logIds[] = DB::table('proposal_email_logs')->insertGetId([
                'proposal_id' => $proposal->id, 'email_type_key' => $type,
                'recipient_email' => $clientEmail, 'recipient_name' => 'Synthetic Holder',
                'subject' => 'Synthetic late notification',
                'context' => $type === ProposalEmailLog::CLIENT_EMAIL_FAILED_TYPE
                    ? json_encode(['attempted_type_key' => 'rgpd_consent_rejected', 'error' => 'SYNTHETIC_PRIVATE']) : null,
                'sent_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->artisan('mida:reconcile-erasures')->assertSuccessful();
        $this->assertFalse(Withdrawal::hasPendingErasure($proposal->id));
        foreach ($logIds as $id) {
            $this->assertDatabaseHas('proposal_email_logs', ['id' => $id,
                'recipient_email' => Withdrawal::PURGED_PLACEHOLDER,
                'recipient_name' => Withdrawal::PURGED_PLACEHOLDER,
                'subject' => Withdrawal::PURGED_PLACEHOLDER]);
        }
    }

    public function test_final_completion_failure_keeps_recoverable_intent_and_returns_pending(): void
    {
        [, $proposal, $holder, $consent] = $this->scenario();
        $fail = true;
        DB::connection()->beforeExecuting(function ($sql) use (&$fail) {
            if ($fail && str_starts_with($sql, 'delete from `rgpd_withdrawal_erasures`')) {
                throw new \RuntimeException('Synthetic final completion interruption');
            }
        });
        $this->assertSame(Withdrawal::RESULT_PENDING_ERASURE, Withdrawal::withdraw($consent, '245678913', Request::create('/', 'POST')));
        $this->assertSame(Withdrawal::PURGED_PLACEHOLDER, $holder->fresh()->name);
        $this->assertNotNull($consent->fresh()->rejected_at);
        $this->assertTrue(Withdrawal::hasPendingErasure($proposal->id));
        $fail = false;
        $this->artisan('mida:reconcile-erasures')->assertSuccessful();
        $this->assertFalse(Withdrawal::hasPendingErasure($proposal->id));
    }

    public function test_primary_intent_failure_rolls_back_withdrawal_and_does_not_report_success(): void
    {
        [, $proposal, $holder, $consent] = $this->scenario();
        $stage = $proposal->stage;
        DB::connection()->beforeExecuting(function ($sql) {
            if (str_starts_with($sql, 'insert') && str_contains($sql, '`rgpd_withdrawal_erasures`')) {
                throw new \RuntimeException('Synthetic primary intent failure');
            }
        });
        try {
            Withdrawal::withdraw($consent, '245678913', Request::create('/', 'POST'));
            $this->fail('A failed primary transaction must not report success.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Synthetic primary intent failure', $e->getMessage());
        }
        $this->assertNull($consent->fresh()->rejected_at);
        $this->assertTrue((bool) $consent->fresh()->marketing_consent);
        $this->assertSame($stage, $proposal->fresh()->stage);
        $this->assertSame('Synthetic Holder', $holder->fresh()->name);
        $this->assertFalse(Withdrawal::hasPendingErasure($proposal->id));
    }

    public function test_recovery_finishes_saved_plan_after_source_disappears(): void
    {
        [, $proposal, , $consent, , $summary, $message] = $this->scenario();
        $fail = true;
        DB::connection()->beforeExecuting(function ($sql) use (&$fail) {
            if ($fail && str_starts_with($sql, 'delete from `email_ai_summary_sources`')) {
                throw new \RuntimeException('Synthetic interrupted cleanup');
            }
        });
        $this->assertSame(Withdrawal::RESULT_PENDING_ERASURE, Withdrawal::withdraw($consent, '245678913', Request::create('/', 'POST')));
        $fail = false;
        DB::table('proposals')->where('id', $proposal->id)->delete();
        Withdrawal::reconcileWithdrawal($proposal->id);
        $this->assertFalse(Withdrawal::hasPendingErasure($proposal->id));
        $this->assertNull(EmailAiSummary::find($summary->id));
        $this->assertDatabaseMissing('mida_message_fragments', ['message_id' => $message->id, 'content' => 'SYNTHETIC_PRIVATE']);
        Withdrawal::reconcileWithdrawal($proposal->id);
    }

    public function test_withdrawal_completes_an_older_pending_plan_without_losing_its_discovery(): void
    {
        [$user, $proposal, , $consent] = $this->scenario();
        $memory = MidaMemory::create(['user_id' => $user->id, 'key' => 'old_discovery',
            'value' => 'SYNTHETIC_OLD_SOURCE', 'source' => 'stated']);
        $store = app(MidaFragmentStore::class);
        // A crashed operation kept discovery which current source rows cannot reproduce.
        $store->beginErasure($proposal, ['message_ids' => [], 'title_ids' => [], 'memory_ids' => [$memory->id]], false);
        DB::disconnect('mida_lifecycle_gate');
        $this->assertSame(Withdrawal::RESULT_OK, Withdrawal::withdraw($consent, '245678913', Request::create('/', 'POST')));
        $this->assertDatabaseMissing('mida_memories', ['id' => $memory->id]);
        $this->assertDatabaseHas('mida_process_lifecycles', ['proposal_id' => $proposal->id, 'pending_erasure' => null, 'revoked' => true]);
        $this->assertFalse(Withdrawal::hasPendingErasure($proposal->id));
    }

    public function test_retry_with_the_same_dirty_consent_object_reads_persisted_primary_state(): void
    {
        [, $proposal, , $consent] = $this->scenario();
        $stage = $proposal->stage;
        $fail = true;
        DB::connection()->beforeExecuting(function ($sql) use (&$fail) {
            if ($fail && str_starts_with($sql, 'update `proposal_rgpd_consents`') && str_contains($sql, '`rejected_at`')) {
                $fail = false;
                throw new \RuntimeException('Synthetic rejection write failure');
            }
        });
        try {
            Withdrawal::withdraw($consent, '245678913', Request::create('/', 'POST'));
            $this->fail('The primary rejection write failure must propagate.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Synthetic rejection write failure', $e->getMessage());
        }
        $this->assertNotNull($consent->rejected_at, 'The failed model write left caller memory dirty.');
        $this->assertNull(DB::table('proposal_rgpd_consents')->where('id', $consent->id)->value('rejected_at'));
        $this->assertSame($stage, $proposal->fresh()->stage);
        $this->assertFalse(Withdrawal::hasPendingErasure($proposal->id));
        $this->assertSame(Withdrawal::RESULT_OK, Withdrawal::withdraw($consent, '245678913', Request::create('/', 'POST')));
        $this->assertNotNull($consent->fresh()->rejected_at);
        $this->assertSame('Recusado RGPD', $proposal->fresh()->stage);
        $this->assertFalse(Withdrawal::hasPendingErasure($proposal->id));
    }

    public function test_http_reports_pending_erasure_and_repeat_does_not_claim_completion(): void
    {
        [, $proposal, , $consent] = $this->scenario();
        DB::connection()->beforeExecuting(function ($sql) {
            if (str_starts_with($sql, 'delete from `email_ai_summary_sources`')) {
                throw new \RuntimeException('Synthetic interrupted cleanup');
            }
        });
        foreach ([1, 2] as $attempt) {
            $this->confirmRgpdWithdrawalWithNif();
            $this->post(route('public.rgpd.reject', $consent->token), ['nif' => '245678913'])
                ->assertRedirect(route('public.rgpd.show', $consent->token));
            $this->assertRecorded($proposal, $consent);
            $this->get(route('public.rgpd.show', $consent->token))->assertOk()
                ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page->where('state', 'withdrawal_pending'));
        }
    }

    public function test_another_signed_holder_of_the_same_process_returns_pending_without_duplicate_intent(): void
    {
        [, $proposal, , $consent] = $this->scenario();
        $other = $consent->replicate();
        $other->forceFill(['token' => bin2hex(random_bytes(16)), 'client_name' => 'Synthetic Coholder',
            'client_nif' => '123456789', 'client_email' => 'coholder@synthetic.test'])->save();
        DB::connection()->beforeExecuting(function ($sql) {
            if (str_starts_with($sql, 'delete from `email_ai_summary_sources`')) {
                throw new \RuntimeException('Synthetic interrupted cleanup');
            }
        });
        $this->assertSame(Withdrawal::RESULT_PENDING_ERASURE, Withdrawal::withdraw($consent, '245678913', Request::create('/', 'POST')));
        $at = $consent->fresh()->rejected_at->toDateTimeString();
        $this->assertSame(Withdrawal::RESULT_PENDING_ERASURE, Withdrawal::withdraw($other, '123456789', Request::create('/', 'POST')));
        $this->assertSame(1, DB::table('rgpd_withdrawal_erasures')->where('proposal_id', $proposal->id)->count());
        $this->assertSame($at, $consent->fresh()->rejected_at->toDateTimeString());
        $this->assertSame('Recusado RGPD', $proposal->fresh()->stage);
    }

    public static function deletionRoutes(): array
    {
        return [['process.delete'], ['proposal.delete-funding']];
    }

    #[DataProvider('deletionRoutes')]
    public function test_real_delete_route_preserves_pending_evidence_until_auxiliary_lock_is_released(string $route): void
    {
        [$user, $proposal, , $consent, , $summary, $message] = $this->scenario();
        $peer = DB::connection('withdrawal_peer');
        $name = 'mida-rgpd:'.substr(hash('sha256', DB::connection()->getDatabaseName()), 0, 16).':process:'.$proposal->id;
        $this->assertSame(1, (int) $peer->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$name])->acquired);
        try {
            $this->assertSame(Withdrawal::RESULT_PENDING_ERASURE, Withdrawal::withdraw($consent, '245678913', Request::create('/', 'POST')));
            $this->actingAs($user)->deleteJson(route($route, $proposal->id))->assertStatus(500);
            $this->assertRecorded($proposal, $consent);
        } finally {
            $peer->selectOne('SELECT RELEASE_LOCK(?) AS released', [$name]);
        }
        $this->actingAs($user)->deleteJson(route($route, $proposal->id))->assertSuccessful();
        $this->assertDatabaseMissing('proposals', ['id' => $proposal->id]);
        $this->assertNotNull($consent->fresh()->rejected_at);
        $this->assertFalse(Withdrawal::hasPendingErasure($proposal->id));
        $this->assertNull(EmailAiSummary::find($summary->id));
        $this->assertDatabaseMissing('mida_message_fragments', ['message_id' => $message->id, 'content' => 'SYNTHETIC_PRIVATE']);
    }
}

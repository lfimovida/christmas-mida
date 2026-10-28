<?php

namespace Tests\Feature\Mida;

use App\Http\Controllers\ProcessManagementController;
use App\Models\MidaConversation;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaWriteGate;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Process\Process;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\Fixtures\MidaFakeProvider;
use Tests\TestCase;

/**
 * Consumption of a Mida write preview under real concurrency: committed rows,
 * a second process with its own connection, simultaneous transactions, a lock
 * timeout and a write that fails half-way. Also why the table must be InnoDB.
 */
class MidaWriteGateConcurrencyTest extends TestCase
{
    use DatabaseTruncation, MakesProcessEmailFixtures;

    private const NOTE = 'SYNTHETIC_CONCURRENT_NOTE';

    private bool $isolatedDatabaseConfirmed = false;

    protected function beforeTruncatingDatabase(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertFalse(app()->configurationIsCached());
        \Tests\Support\MidaTestDatabase::confirm(app());
        $this->isolatedDatabaseConfirmed = true;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        config(['process_email.enabled' => false]);
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->isolatedDatabaseConfirmed) {
                $this->truncateTablesForAllConnections();
            }
        } finally {
            RefreshDatabaseState::$migrated = false;
            parent::tearDown();
        }
    }

    public function test_a_second_connection_waits_times_out_and_then_finds_the_preview_used(): void
    {
        $id = $this->presentedAction();
        $gate = app(MidaWriteGate::class);

        DB::beginTransaction();
        try {
            $this->assertTrue($gate->consume((object) ['id' => $id]));
            // The other connection blocks on the row lock and gives up: it never
            // consumes a preview another transaction is writing with.
            $this->assertSame('LOCK_TIMEOUT', $this->otherConnectionConsumes($id));
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        $this->assertSame('ALREADY_USED', $this->otherConnectionConsumes($id));
        $this->assertFalse($gate->consume((object) ['id' => $id]));
    }

    /** Review 27/10 M2: a withdrawal purge never waits on another process's confirmed write. */
    public function test_the_withdrawal_purge_does_not_wait_on_a_write_of_another_process(): void
    {
        [, $other, $otherChat] = $this->previewed('busy');
        [, $withdrawn, $withdrawnChat] = $this->previewed('withdrawn');
        $busy = (int) DB::table('mida_write_actions')->where('conversation_id', $otherChat->id)->value('id');
        $worker = new Process([PHP_BINARY, base_path('tests/Fixtures/MidaWriteGateConsumeWorker.php'), (string) $busy, '4'], base_path(),
            \Tests\Support\MidaTestDatabase::workerEnvironment(app()), timeout: 30);
        $worker->start();
        $deadline = microtime(true) + 20;
        while (! str_contains($worker->getOutput(), 'HOLDING') && $worker->isRunning() && microtime(true) < $deadline) {
            usleep(50_000);
        }
        $this->assertStringContainsString('HOLDING', $worker->getOutput(), $worker->getErrorOutput());

        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        DB::beginTransaction();
        try {
            $started = microtime(true);
            $deleted = app(MidaWriteGate::class)->purgeProcess($withdrawn->id);
            $elapsed = microtime(true) - $started;
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        } finally {
            $worker->wait();
        }

        $this->assertSame(1, $deleted);
        $this->assertLessThan(0.9, $elapsed);
        $this->assertFalse(DB::table('mida_write_actions')->where('conversation_id', $withdrawnChat->id)->exists());
        $this->assertNotNull(DB::table('mida_write_actions')->where('id', $busy)->value('consumed_at'));
        $this->assertNotSame($other->id, $withdrawn->id);
    }

    public function test_a_rolled_back_write_releases_the_preview_to_the_next_confirm(): void
    {
        $id = $this->presentedAction();

        DB::beginTransaction();
        $this->assertTrue(app(MidaWriteGate::class)->consume((object) ['id' => $id]));
        DB::rollBack();

        $this->assertSame('CONSUMED', $this->otherConnectionConsumes($id));
        $this->assertNotNull(DB::table('mida_write_actions')->where('id', $id)->value('consumed_at'));
    }

    public function test_a_write_that_fails_half_way_rolls_back_the_write_and_the_consumption(): void
    {
        [$user, $proposal, $chat, $provider] = $this->previewed('partial');
        $this->mock(ProcessManagementController::class, function ($mock) use ($proposal, $user) {
            $mock->shouldReceive('addProcessNote')->once()->andReturnUsing(function () use ($proposal, $user) {
                DB::table('process_notes')->insert(['proposal_id' => $proposal->id, 'created_by' => $user->id, 'note' => self::NOTE, 'created_at' => now(), 'updated_at' => now()]);
                throw new \RuntimeException('Synthetic failure after a partial write.');
            });
        });
        $provider->willCallTool('add_process_note', $this->noteArgs($proposal, false), 'call_2')->willAnswer('FAILED');

        app(MidaChatService::class)->send($chat->fresh(), $user, 'sim, confirma');

        $this->assertSame(0, DB::table('process_notes')->where('proposal_id', $proposal->id)->count());
        $this->assertNull(DB::table('mida_write_actions')->where('conversation_id', $chat->id)->value('consumed_at'));

        // The user can confirm again once the platform works: by its reference,
        // since the last answer («FAILED») presented no action block.
        $this->app->forgetInstance(ProcessManagementController::class);
        $reference = DB::table('mida_write_actions')->where('conversation_id', $chat->id)->value('reference');
        $provider->willCallTool('add_process_note', $this->noteArgs($proposal, false), 'call_3')->willAnswer('WRITTEN');
        app(MidaChatService::class)->send($chat->fresh(), $user, 'confirmo '.$reference);
        $this->assertSame(1, DB::table('process_notes')->where('proposal_id', $proposal->id)->where('note', self::NOTE)->count());
    }

    /**
     * Francisco's review (27/10) HIGH: authorize() replays the preview before
     * the process lock. A platform change committed by another connection
     * between authorize and the write must refuse the write (STALE), never be
     * overwritten by the older confirmation.
     */
    public function test_a_change_committed_between_authorize_and_the_write_is_refused_as_stale(): void
    {
        [$user, $proposal, $chat] = $this->priorityPreviewed('stale');
        $action = app(MidaWriteGate::class)->authorize('update_process_priority', $this->priorityArgs($proposal), $user, $chat->id, 'sim, confirma');
        $this->assertIsObject($action, is_string($action) ? $action : '');

        $this->assertSame('UPDATED', $this->otherConnectionSetsPriority($proposal->id));
        $result = $this->confirmedWrite($action, $proposal, $user);

        $this->assertSame(MidaWriteGate::STALE, json_decode($result['content'], true)['error'] ?? null);
        $this->assertSame('baixa', DB::table('proposals')->where('id', $proposal->id)->value('priority'));
        $this->assertNull(DB::table('mida_write_actions')->where('id', $action->id)->value('consumed_at'));
    }

    /** A platform change that starts while the confirmed write runs waits for it (row lock). */
    public function test_a_change_during_the_write_waits_for_its_row_lock(): void
    {
        [$user, $proposal, $chat] = $this->priorityPreviewed('during');
        $action = app(MidaWriteGate::class)->authorize('update_process_priority', $this->priorityArgs($proposal), $user, $chat->id, 'sim, confirma');
        $this->assertIsObject($action, is_string($action) ? $action : '');
        $during = null;
        $this->mock(ProcessManagementController::class, function ($mock) use ($proposal, &$during) {
            $mock->shouldReceive('updatePriority')->once()->andReturnUsing(function () use ($proposal, &$during) {
                $during = $this->otherConnectionSetsPriority($proposal->id);
                DB::table('proposals')->where('id', $proposal->id)->update(['priority' => 'alta']);

                return response()->json(['success' => true]);
            });
        });

        $result = $this->confirmedWrite($action, $proposal, $user);

        $this->assertTrue($result['ok'], $result['content']);
        $this->assertSame('LOCK_TIMEOUT', $during);
        $this->assertSame('alta', DB::table('proposals')->where('id', $proposal->id)->value('priority'));
    }

    public static function leadWrites(): array
    {
        return [
            'status' => ['update_lead_status', ['status' => 'contactado'], fn ($lead) => $lead->status === 'contactado'],
            'contact attempt' => ['record_lead_contact_attempt', ['outcome' => 'atendeu'], fn ($lead) => $lead->last_contacted_at !== null],
            'claim' => ['claim_lead', [], fn ($lead, $user) => (int) $lead->assigned_consultant_id === (int) $user->id],
            'convert' => ['convert_lead', [], fn ($lead) => $lead->proposal_id !== null],
            'note' => ['add_lead_note', ['note' => 'SYNTHETIC_LEAD_NOTE'], fn ($lead) => DB::table('lead_activities')->where('lead_id', $lead->id)->where('note', 'SYNTHETIC_LEAD_NOTE')->exists()],
        ];
    }

    /**
     * Review r4 HIGH: committed rows, the full chat path. A confirmed lead
     * write runs in a transaction; its own source check must see that write.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('leadWrites')]
    public function test_every_confirmed_lead_write_is_written(string $tool, array $extra, \Closure $written): void
    {
        $user = $this->staff('CEO', 'lead-write-'.$tool.'@synthetic.test');
        $this->actingAs($user);
        $lead = \App\Models\Lead::create(['name' => 'Synthetic Write Lead', 'owner_id' => $user->id, 'phone' => '912345678',
            'interest' => 'financiamento', 'status' => 'novo', 'source' => 'pessoal'] + ($tool === 'claim_lead' ? ['pool_state' => 'pool'] : []));
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $args = ['lead_id' => $lead->id] + $extra;
        $provider = (new MidaFakeProvider)
            ->willCallTool($tool, $args + ['dry_run' => true])
            ->willAnswer('Vou fazer esta alteração à lead.')
            ->willCallTool($tool, $args + ['dry_run' => false], 'call_2')
            ->willAnswer('Feito.');
        $this->app->instance(MidaProvider::class, $provider);
        $service = app(MidaChatService::class);
        $service->send($chat, $user, 'Trata da lead.');
        $this->assertNotNull(DB::table('mida_write_actions')->where('conversation_id', $chat->id)->value('presented_at'));

        $service->send($chat->fresh(), $user, 'sim');

        $messages = $provider->requests[3]['messages'] ?? [];
        $this->assertTrue($written($lead->fresh(), $user), $tool.': '.(end($messages)['content'] ?? ''));
        $this->assertNotNull(DB::table('mida_write_actions')->where('conversation_id', $chat->id)->value('consumed_at'));
    }

    /**
     * Review r4 LOW: the write takes the Mida lock, then the row; a withdrawal
     * takes the row, then the Mida lock. The write yields at once instead of
     * holding the Mida lock while it waits for the row.
     */
    public function test_a_confirmed_write_yields_when_the_row_is_held(): void
    {
        [$user, $proposal, $chat] = $this->priorityPreviewed('yield');
        $action = app(MidaWriteGate::class)->authorize('update_process_priority', $this->priorityArgs($proposal), $user, $chat->id, 'sim, confirma');
        $this->assertIsObject($action, is_string($action) ? $action : '');
        $holder = new Process([PHP_BINARY, base_path('tests/Fixtures/MidaProposalPriorityWorker.php'), (string) $proposal->id, 'hold', '6'], base_path(),
            \Tests\Support\MidaTestDatabase::workerEnvironment(app()), timeout: 30);
        $holder->start();
        try {
            $holder->waitUntil(fn ($type, $output) => str_contains($output, 'HELD'));
            $started = microtime(true);
            $result = $this->confirmedWrite($action, $proposal, $user);
            $elapsed = microtime(true) - $started;
        } finally {
            $holder->wait();
        }

        $this->assertSame(MidaWriteGate::BUSY, json_decode($result['content'], true)['error'] ?? null);
        $this->assertLessThan(4, $elapsed);
        $this->assertNull(DB::table('mida_write_actions')->where('id', $action->id)->value('consumed_at'));
    }

    /** Review r4 LOW: a STALE refusal reaches the user as its own message, not «contexto indisponível». */
    public function test_a_stale_refusal_reaches_the_user_as_its_own_message(): void
    {
        [$user, $proposal, $chat] = $this->priorityPreviewed('stale-chat');
        $fired = false;
        \App\Models\Proposal::retrieved(function ($row) use (&$fired, $proposal) {
            $inAuthorize = (bool) array_filter(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 80),
                fn ($f) => ($f['function'] ?? '') === 'authorize' && str_contains($f['class'] ?? '', 'MidaWriteGate'));
            if (! $fired && $inAuthorize && (int) $row->id === (int) $proposal->id) {
                $fired = true;
                $this->assertSame('UPDATED', $this->otherConnectionSetsPriority($proposal->id));
            }
        });
        $this->app->instance(MidaProvider::class, (new MidaFakeProvider)
            ->willCallTool('update_process_priority', $this->priorityArgs($proposal), 'call_2')
            ->willAnswer('AFTER'));

        try {
            app(MidaChatService::class)->send($chat->fresh(), $user, 'sim');
            $public = null;
        } catch (\RuntimeException $e) {
            $public = \App\Services\Mida\MidaProviderException::publicFailure($e);
        }

        $this->assertTrue($fired);
        $this->assertSame('baixa', DB::table('proposals')->where('id', $proposal->id)->value('priority'));
        $this->assertSame(MidaWriteGate::STALE_PUBLIC, $public);
    }

    public function test_on_myisam_a_rollback_keeps_the_consumption_so_the_gate_refuses_every_write(): void
    {
        [$user, $proposal, $chat, $provider] = $this->previewed('myisam');
        $id = (int) DB::table('mida_write_actions')->where('conversation_id', $chat->id)->value('id');
        DB::statement('ALTER TABLE mida_write_actions ENGINE=MyISAM');
        try {
            // The conditional UPDATE stays atomic per statement (table lock),
            // but a rollback is ignored: a failed write would still burn the
            // preview, and nothing undoes it. Measured here, not assumed.
            DB::beginTransaction();
            $this->assertTrue(app(MidaWriteGate::class)->consume((object) ['id' => $id]));
            $this->assertFalse(app(MidaWriteGate::class)->consume((object) ['id' => $id]));
            DB::rollBack();
            $this->assertNotNull(DB::table('mida_write_actions')->where('id', $id)->value('consumed_at'));
            DB::table('mida_write_actions')->where('id', $id)->update(['consumed_at' => null]);

            // So the gate fails closed on a non-transactional table.
            $provider->willCallTool('add_process_note', $this->noteArgs($proposal, false), 'call_2')->willAnswer('REFUSED');
            app(MidaChatService::class)->send($chat->fresh(), $user, 'sim, confirma');
            $this->assertSame(0, DB::table('process_notes')->where('proposal_id', $proposal->id)->count());
            $messages = $provider->requests[3]['messages'];
            $this->assertSame(MidaWriteGate::UNAVAILABLE, json_decode(end($messages)['content'], true)['error'] ?? null);
            $this->assertNull(app(MidaWriteGate::class)->issue('add_process_note', $this->noteArgs($proposal, true),
                ['ok' => true, 'content' => '{"dry_run":true}'], $user, $chat->id));
        } finally {
            DB::statement('ALTER TABLE mida_write_actions ENGINE=InnoDB');
        }
    }

    private function presentedAction(): int
    {
        [, , $chat] = $this->previewed('race');

        return (int) DB::table('mida_write_actions')->where('conversation_id', $chat->id)->whereNotNull('presented_at')->value('id');
    }

    private function priorityArgs($proposal): array
    {
        return ['process_id' => $proposal->id, 'priority' => 'alta', 'dry_run' => false];
    }

    private function priorityPreviewed(string $tag): array
    {
        $user = $this->staff('CEO', $tag.'-priority-race@synthetic.test');
        [$proposal] = $this->creditProcess($user, 'LF-PRIO-'.strtoupper($tag), 'Synthetic Priority Holder');
        $this->actingAs($user);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $this->app->instance(MidaProvider::class, (new MidaFakeProvider)
            ->willCallTool('update_process_priority', ['dry_run' => true] + $this->priorityArgs($proposal))
            ->willAnswer('Vou alterar a prioridade.'));
        app(MidaChatService::class)->send($chat, $user, 'Sobe a prioridade.');
        $this->assertNotNull(DB::table('mida_write_actions')->where('conversation_id', $chat->id)->value('presented_at'));

        return [$user, $proposal, $chat];
    }

    private function confirmedWrite(object $action, $proposal, $user): array
    {
        $registry = app(\App\Services\Mida\MidaToolRegistry::class);
        $method = new \ReflectionMethod($registry, 'executeConfirmedWrite');

        return $method->invoke($registry, app(MidaWriteGate::class), $action, 'update_process_priority', $this->priorityArgs($proposal), $user);
    }

    private function otherConnectionSetsPriority(int $id): string
    {
        $worker = new Process([PHP_BINARY, base_path('tests/Fixtures/MidaProposalPriorityWorker.php'), (string) $id, 'baixa'], base_path(),
            \Tests\Support\MidaTestDatabase::workerEnvironment(app()), timeout: 30);
        $this->assertSame(0, $worker->run(), $worker->getErrorOutput().$worker->getOutput());

        return trim($worker->getOutput());
    }

    private function previewed(string $tag): array
    {
        $user = $this->staff('CEO', $tag.'-concurrency@synthetic.test');
        [$proposal] = $this->creditProcess($user, 'LF-RACE-'.strtoupper($tag), 'Synthetic Race Holder');
        $this->actingAs($user);
        $chat = MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa']);
        $provider = (new MidaFakeProvider)
            ->willCallTool('add_process_note', $this->noteArgs($proposal, true))
            ->willAnswer('PREVIEW');
        $this->app->instance(MidaProvider::class, $provider);
        app(MidaChatService::class)->send($chat, $user, 'Adiciona a nota.');
        $this->assertNotNull(DB::table('mida_write_actions')->where('conversation_id', $chat->id)->value('presented_at'));

        return [$user, $proposal, $chat, $provider];
    }

    private function noteArgs($proposal, bool $dryRun): array
    {
        return ['process_id' => $proposal->id, 'note' => self::NOTE, 'dry_run' => $dryRun];
    }

    private function otherConnectionConsumes(int $id): string
    {
        $worker = new Process([PHP_BINARY, base_path('tests/Fixtures/MidaWriteGateConsumeWorker.php'), (string) $id], base_path(),
            \Tests\Support\MidaTestDatabase::workerEnvironment(app()), timeout: 30);
        $this->assertSame(0, $worker->run(), $worker->getErrorOutput().$worker->getOutput());

        return trim($worker->getOutput());
    }
}

<?php

namespace Tests\Feature\Mida;

use App\Models\MidaMemory;
use App\Services\Mida\MidaFragmentStore;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

class MidaRetentionRecoveryTest extends TestCase
{
    use DatabaseTruncation, MakesProcessEmailFixtures;
    use \Tests\Concerns\ControlsMidaRetentionEnvironment;

    private bool $isolated = false;

    public static function tearDownAfterClass(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDownAfterClass();
    }

    protected function beforeTruncatingDatabase(): void
    {
        config(['services.mida.retention_purge_enabled' => true]);
        $this->setRetentionPurgeEnvironment('true');
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());
        \Tests\Support\MidaTestDatabase::confirm(app());
        $this->isolated = true;
    }

    protected function tearDown(): void
    {
        $this->restoreRetentionPurgeEnvironment();
        try {
            if ($this->isolated) {
                DB::disconnect('mida_lifecycle_gate');
                $this->truncateTablesForAllConnections();
                RefreshDatabaseState::$migrated = false;
            }
        } finally {
            parent::tearDown();
        }
    }

    private function engine(string $engine): void
    {
        // DatabaseTruncation also clears the deployment-state singleton. Restore
        // it through the same idempotent migration before invoking retention.
        (require database_path('migrations/2026_10_23_100000_add_retention_clock_to_mida_memories.php'))->up();
        $this->assertContains($engine, ['MyISAM', 'InnoDB']);
        foreach (['mida_messages', 'mida_conversations', 'mida_message_proposals', 'mida_message_fragments', 'mida_memories'] as $table) {
            $this->assertSame(0, DB::table($table)->count());
            if ($engine === 'MyISAM') {
                foreach (Schema::getForeignKeys($table) as $foreign) {
                    Schema::table($table, fn ($blueprint) => $blueprint->dropForeign($foreign['name']));
                }
                DB::statement('ALTER TABLE `'.$table.'` ENGINE=MyISAM');
            }
            $actual = DB::selectOne('SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);
            $this->assertSame($engine, $actual->engine);
        }
        $this->setUpProcessEmail();
    }

    private function oldMemory(string $suffix): MidaMemory
    {
        $owner = $this->staff('CEO', $suffix.'@synthetic.test');

        return MidaMemory::create(['user_id' => $owner->id, 'key' => $suffix, 'value' => 'SYNTHETIC_PRIVATE_VALUE', 'source' => 'stated', 'created_at' => now()->subDays(91), 'updated_at' => now()->subDays(91), 'retention_started_at' => now()->subDays(91)->utc()->format('Y-m-d H:i:s')]);
    }

    #[TestWith(['InnoDB'])]
    #[TestWith(['MyISAM'])]
    public function test_failed_delete_after_committed_revocation_is_retried_without_restoration(string $engine): void
    {
        $this->engine($engine);
        Log::spy();
        $memory = $this->oldMemory('retention-partial');
        $independent = $this->oldMemory('retention-independent');
        $failOnce = true;
        DB::connection()->beforeExecuting(function ($query) use (&$failOnce): void {
            if ($failOnce && str_starts_with($query, 'delete from `mida_memories`')) {
                $failOnce = false;
                throw new \RuntimeException('SYNTHETIC_PRIVATE_EXCEPTION');
            }
        });
        $this->artisan('mida:prune-private-history')->expectsOutputToContain('failures=1')->assertFailed();
        $this->assertDatabaseHas('mida_memories', ['id' => $memory->id]);
        $this->assertDatabaseMissing('mida_memories', ['id' => $independent->id]);
        $this->assertTrue((bool) DB::connection('mida_lifecycle_gate')->table('mida_memory_lifecycles')->where('memory_id', $memory->id)->value('revoked'));
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => ! str_contains(json_encode([$message, $context]), 'SYNTHETIC_PRIVATE'))->once();
        $this->artisan('mida:prune-private-history')->assertSuccessful();
        $this->assertDatabaseMissing('mida_memories', ['id' => $memory->id]);
        $version = DB::connection('mida_lifecycle_gate')->table('mida_memory_lifecycles')->where('memory_id', $memory->id)->value('version');
        $this->artisan('mida:prune-private-history')->expectsOutputToContain('quarantined_memories=0')->assertSuccessful();
        $this->assertSame($version, DB::connection('mida_lifecycle_gate')->table('mida_memory_lifecycles')->where('memory_id', $memory->id)->value('version'));
    }

    #[TestWith(['InnoDB'])]
    #[TestWith(['MyISAM'])]
    public function test_concurrent_real_process_cannot_purge_locked_owner_and_other_owner_progresses(string $engine): void
    {
        $this->engine($engine);
        $memory = $this->oldMemory('retention-concurrent');
        $other = $this->oldMemory('retention-other');
        $worker = fn () => new Process([PHP_BINARY, base_path('tests/Fixtures/MidaRetentionWorker.php')], base_path(), \Tests\Support\MidaTestDatabase::workerEnvironment(app()), timeout: 45);
        $store = app(MidaFragmentStore::class);
        $store->withOwnerLock((int) $memory->user_id, function () use ($worker, $memory, $other): void {
            $process = $worker();
            $this->assertSame(1, $process->run(), $process->getErrorOutput());
            $this->assertStringContainsString('failures=1', $process->getOutput());
            $this->assertDatabaseHas('mida_memories', ['id' => $memory->id]);
            $this->assertDatabaseMissing('mida_memories', ['id' => $other->id]);
        });
        $process = $worker();
        $this->assertSame(0, $process->run(), $process->getErrorOutput());
        $this->assertDatabaseMissing('mida_memories', ['id' => $memory->id]);
        $this->assertFalse((bool) DB::selectOne('SELECT IS_USED_LOCK(?) AS used', ['mida-rgpd:'.substr(hash('sha256', DB::connection()->getDatabaseName()), 0, 16).':user:'.$memory->user_id])->used);
    }
}

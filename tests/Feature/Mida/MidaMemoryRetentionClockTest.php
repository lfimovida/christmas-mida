<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Models\MidaMemory;
use App\Services\Mida\MidaMemoryService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

class MidaMemoryRetentionClockTest extends TestCase
{
    use DatabaseTruncation, MakesProcessEmailFixtures;
    use \Tests\Concerns\ControlsMidaRetentionEnvironment;

    private ?string $previousTimezone = null;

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
    }

    protected function tearDown(): void
    {
        $this->restoreRetentionPurgeEnvironment();
        try {
            DB::statement('SET timestamp = 0');
            DB::disconnect('mida_lifecycle_gate');
        } finally {
            if ($this->previousTimezone !== null) {
                date_default_timezone_set($this->previousTimezone);
            }
            parent::tearDown();
        }
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_10_23_100000_add_retention_clock_to_mida_memories.php');
    }

    private function engine(string $engine): void
    {
        $this->assertContains($engine, ['InnoDB', 'MyISAM']);
        if ($engine === 'MyISAM') {
            foreach (Schema::getForeignKeys('mida_memories') as $foreign) {
                Schema::table('mida_memories', fn ($table) => $table->dropForeign($foreign['name']));
            }
        }
        DB::statement('ALTER TABLE mida_memories ENGINE='.$engine);
        $this->assertSame($engine, DB::selectOne("SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mida_memories'")->engine);
        $this->migration()->up();
        $this->setUpProcessEmail();
        config(['app.timezone' => 'UTC']);
        $this->previousTimezone = date_default_timezone_get();
        date_default_timezone_set('UTC');
    }

    private function at(string $utc): void
    {
        $this->travelTo(Carbon::parse($utc, 'UTC'));
        // Database triggers use the server clock, not Carbon. Freeze the
        // synthetic connection too; never expose a test override in production.
        DB::statement('SET timestamp = '.now()->timestamp);
    }

    private function clock(MidaMemory $memory): ?string
    {
        return DB::table('mida_memories')->where('id', $memory->id)->value('retention_started_at');
    }

    #[TestWith(['InnoDB'])]
    #[TestWith(['MyISAM'])]
    public function test_june_memory_used_in_october_keeps_real_origin_and_expires(string $engine): void
    {
        $this->engine($engine);
        $this->at('2026-06-01 12:00:00');
        $owner = $this->staff('CEO', 'clock-june@synthetic.test');
        $memory = MidaMemory::create(['user_id' => $owner->id, 'key' => 'format', 'value' => 'Responde com frases curtas']);
        $this->assertSame('2026-06-01 12:00:00', $this->clock($memory));

        $this->at('2026-10-23 12:00:00');
        // Reproduce the original historic path, including Eloquent's generic
        // updated_at write. Normal recall now excludes quarantined memories.
        $service = app(MidaMemoryService::class);
        (new \ReflectionMethod($service, 'markUsed'))->invoke($service, collect([$memory]));
        $this->assertSame('2026-10-23 12:00:00', $memory->fresh()->getRawOriginal('updated_at'));
        $this->assertSame('2026-06-01 12:00:00', $this->clock($memory));
        $this->assertSame('Responde com frases curtas', $memory->fresh()->value);
        $this->assertCount(0, $service->all($owner));
        $this->assertSame('', $service->promptBlock($owner));
        $this->assertSame('2026-06-01 12:00:00', $this->clock($memory));
        $this->artisan('mida:prune-private-history', ['--dry-run' => true])->expectsOutputToContain('quarantined_memories=1')->assertSuccessful();
        $this->assertDatabaseHas('mida_memories', ['id' => $memory->id]);
        $this->assertFalse(DB::connection('mida_lifecycle_gate')->table('mida_memory_lifecycles')->where('memory_id', $memory->id)->exists());
        $this->artisan('mida:prune-private-history')->assertSuccessful();
        $this->assertDatabaseMissing('mida_memories', ['id' => $memory->id]);
    }

    #[TestWith(['InnoDB'])]
    #[TestWith(['MyISAM'])]
    public function test_content_replacement_resets_clock_but_reads_and_operational_updates_do_not(string $engine): void
    {
        $this->engine($engine);
        $this->at('2026-06-01 12:00:00');
        $owner = $this->staff('CEO', 'clock-content@synthetic.test');
        $service = app(MidaMemoryService::class);
        $memory = $service->remember($owner, 'format', 'Responde com frases curtas')['memory'];
        $this->assertSame('2026-06-01 12:00:00', $this->clock($memory));
        $this->at('2026-10-23 12:00:00');
        $this->assertTrue($service->remember($owner, 'format', 'Responde com frases curtas')['ok']);
        $this->assertNotSame('', $service->promptBlock($owner));
        $this->assertCount(1, $service->all($owner));
        $memory->fresh()->touch();
        MidaMemory::whereKey($memory->id)->update(['last_used_at' => now()]);
        DB::table('mida_memories')->where('id', $memory->id)->update(['updated_at' => now(), 'retention_started_at' => now()]);
        $this->assertSame('2026-06-01 12:00:00', $this->clock($memory));

        $this->assertTrue($service->remember($owner, 'format', 'Prefere respostas detalhadas')['ok']);
        $this->assertSame('2026-10-23 12:00:00', $this->clock($memory));
        $this->at('2026-10-24 12:00:00');
        DB::table('mida_memories')->where('id', $memory->id)->update(['value' => 'prefere respostas detalhadas ']);
        $this->assertSame('2026-10-24 12:00:00', $this->clock($memory), 'Raw/case/whitespace changes must bypass CI collation equivalence.');
        $this->at('2026-10-25 12:00:00');
        $memory->fresh()->update(['source' => 'inferred']);
        $this->assertSame('2026-10-24 12:00:00', $this->clock($memory), 'Provenance alone is not a content replacement.');
        $this->at('2026-10-26 12:00:00');
        MidaMemory::whereKey($memory->id)->update(['key' => 'presentation']);
        $this->assertSame('2026-10-26 12:00:00', $this->clock($memory));
    }

    #[TestWith(['InnoDB'])]
    #[TestWith(['MyISAM'])]
    public function test_legacy_origin_is_deploy_once_and_independent_proof_survives_reexecution(string $engine): void
    {
        $this->engine($engine);
        DB::unprepared('DROP TRIGGER mida_memory_retention_insert');
        DB::unprepared('DROP TRIGGER mida_memory_retention_update');
        Schema::drop('mida_memory_retention_state');
        Schema::table('mida_memories', fn ($table) => $table->dropColumn('retention_started_at'));
        $owner = $this->staff('CEO', 'clock-legacy@synthetic.test');
        $legacy = MidaMemory::create(['user_id' => $owner->id, 'key' => 'legacy', 'value' => 'SYNTHETIC_LEGACY', 'created_at' => '2026-06-01 12:00:00', 'updated_at' => '2026-10-22 12:00:00']);
        $this->at('2026-10-23 12:00:00');
        $this->artisan('mida:prune-private-history')->assertFailed();
        $this->migration()->up();
        $this->assertSame('2026-10-23 12:00:00', $this->clock($legacy));
        $this->assertSame('2026-06-01 12:00:00', $legacy->fresh()->getRawOriginal('created_at'));
        $this->assertSame('2026-10-22 12:00:00', $legacy->fresh()->getRawOriginal('updated_at'));
        $proof = MidaMemory::create(['user_id' => $owner->id, 'key' => 'proven', 'value' => 'SYNTHETIC_PROVEN', 'retention_started_at' => '2026-06-02 12:00:00']);
        $this->at('2026-10-24 12:00:00');
        $this->migration()->up();
        $this->assertSame('2026-10-23 12:00:00', $this->clock($legacy));
        $this->assertSame('2026-06-02 12:00:00', $this->clock($proof));
        $this->assertSame('SYNTHETIC_LEGACY', $legacy->fresh()->value);
        $this->artisan('mida:prune-private-history')->assertSuccessful();
        $this->assertDatabaseHas('mida_memories', ['id' => $legacy->id]);
        $this->assertDatabaseMissing('mida_memories', ['id' => $proof->id]);
        $this->expectException(\RuntimeException::class);
        $this->migration()->down();
    }

    #[TestWith(['InnoDB'])]
    #[TestWith(['MyISAM'])]
    public function test_partial_deploy_fails_closed_and_resumes_persisted_origin(string $engine): void
    {
        $this->engine($engine);
        $owner = $this->staff('CEO', 'clock-partial@synthetic.test');
        $chat = MidaConversation::create(['user_id' => $owner->id, 'title' => 'Nova conversa', 'created_at' => now()->subDays(100), 'updated_at' => now()->subDays(100)]);
        DB::unprepared('DROP TRIGGER mida_memory_retention_insert');
        DB::unprepared('DROP TRIGGER mida_memory_retention_update');
        DB::table('mida_memory_retention_state')->where('id', 1)->update(['ready' => false, 'deployed_at' => '2026-10-22 12:00:00']);
        $legacy = MidaMemory::create(['user_id' => $owner->id, 'key' => 'partial', 'value' => 'SYNTHETIC_PARTIAL']);
        $this->assertNull($this->clock($legacy));
        $this->artisan('mida:prune-private-history')->assertFailed();
        $this->assertDatabaseHas('mida_conversations', ['id' => $chat->id]);
        DB::table('mida_memory_retention_state')->where('id', 1)->update(['ready' => true]);
        $this->artisan('mida:prune-private-history')->assertFailed();
        $this->assertDatabaseHas('mida_conversations', ['id' => $chat->id]);
        $this->at('2026-10-24 12:00:00');
        $this->migration()->up();
        $this->assertSame('2026-10-22 12:00:00', $this->clock($legacy));
        // Old worker neither knows nor writes the new column.
        DB::table('mida_memories')->where('id', $legacy->id)->update(['value' => 'SYNTHETIC_REPLACEMENT']);
        $this->assertSame('2026-10-24 12:00:00', $this->clock($legacy));
        DB::table('mida_memories')->where('id', $legacy->id)->update(['last_used_at' => now()->addDay()]);
        $this->assertSame('2026-10-24 12:00:00', $this->clock($legacy));
    }

    #[TestWith(['InnoDB'])]
    #[TestWith(['MyISAM'])]
    public function test_raw_replacement_after_selection_is_rechecked_by_delete(string $engine): void
    {
        $this->engine($engine);
        $this->at('2026-06-01 12:00:00');
        $owner = $this->staff('CEO', 'clock-race@synthetic.test');
        $memory = MidaMemory::create(['user_id' => $owner->id, 'key' => 'race', 'value' => 'SYNTHETIC_OLD']);
        $this->at('2026-10-23 12:00:00');
        $replaceOnce = true;
        DB::connection()->beforeExecuting(function ($query) use (&$replaceOnce, $memory): void {
            if ($replaceOnce && str_starts_with($query, 'delete from `mida_memories`')) {
                $replaceOnce = false;
                DB::table('mida_memories')->where('id', $memory->id)->update(['value' => 'SYNTHETIC_NEW']);
            }
        });
        $this->artisan('mida:prune-private-history')->expectsOutputToContain('quarantined_memories=0')->assertSuccessful();
        $this->assertDatabaseHas('mida_memories', ['id' => $memory->id, 'value' => 'SYNTHETIC_NEW']);
        $this->assertSame('2026-10-23 12:00:00', $this->clock($memory));
    }

    #[TestWith(['InnoDB'])]
    #[TestWith(['MyISAM'])]
    public function test_corrupt_legacy_clocks_never_fall_back_to_old_generic_dates(string $engine): void
    {
        $this->engine($engine);
        $this->at('2026-10-23 12:00:00');
        Log::spy();
        $owner = $this->staff('CEO', 'clock-corrupt@synthetic.test');
        // Simulate corrupt legacy storage before triggers are installed. DDL
        // belongs to DatabaseTruncation, never a RefreshDatabase transaction.
        DB::unprepared('DROP TRIGGER mida_memory_retention_insert');
        DB::unprepared('DROP TRIGGER mida_memory_retention_update');
        $mode = DB::selectOne('SELECT @@SESSION.sql_mode AS mode')->mode;
        DB::statement("SET SESSION sql_mode = 'ALLOW_INVALID_DATES'");
        try {
            foreach (['0000-00-00 00:00:00', '2026-02-30 12:00:00'] as $i => $invalid) {
                DB::table('mida_memories')->insert(['user_id' => $owner->id, 'key' => 'PRIVATE_KEY_'.$i, 'value' => 'PRIVATE_VALUE', 'retention_started_at' => $invalid, 'created_at' => '2026-01-01 12:00:00', 'updated_at' => '2026-01-01 12:00:00']);
            }
        } finally {
            DB::statement('SET SESSION sql_mode = ?', [$mode]);
        }
        $this->migration()->up();
        $before = DB::table('mida_memories')->pluck('retention_started_at', 'id')->all();
        $this->assertContains('0000-00-00 00:00:00', $before);
        $this->assertContains('2026-02-30 12:00:00', $before);
        $this->artisan('mida:prune-private-history')->expectsOutputToContain('failures=2')->assertFailed();
        $this->assertSame($before, DB::table('mida_memories')->pluck('retention_started_at', 'id')->all());
        $this->assertSame(0, DB::connection('mida_lifecycle_gate')->table('mida_memory_lifecycles')->count());
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => ! str_contains(json_encode([$message, $context]), 'PRIVATE_'))->twice();
    }
}

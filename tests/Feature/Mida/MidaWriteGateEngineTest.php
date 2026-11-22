<?php

namespace Tests\Feature\Mida;

use App\Models\MidaConversation;
use App\Services\Mida\MidaWriteGate;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-100984 (audit round 15): the confirmation tables must be InnoDB, complete
 * and both present, or every Mida write is refused as UNAVAILABLE (dev and the
 * prod dump have MyISAM tables). These tests change the schema (DDL commits
 * implicitly), so they truncate instead of rolling back and force the next
 * class to migrate again, like MidaMemoryRetentionClockTest.
 */
class MidaWriteGateEngineTest extends TestCase
{
    use DatabaseTruncation, MakesProcessEmailFixtures;

    public static function tearDownAfterClass(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDownAfterClass();
    }

    /** Every test changes the schema: the next one (and the next class) migrates fresh. */
    protected function tearDown(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDown();
    }

    protected function beforeTruncatingDatabase(): void
    {
        $this->assertSame('testing', app()->environment());
        \Tests\Support\MidaTestDatabase::confirm(app());
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        config(['process_email.enabled' => false]);
    }

    /** A01/V02: a MyISAM actions table (a rollback would be ignored) refuses writes and issues no preview. */
    public function test_a_myisam_actions_table_refuses_every_write(): void
    {
        $this->dropForeignKeys();
        DB::statement('ALTER TABLE mida_write_actions ENGINE=MyISAM');

        $this->assertRefused();
    }

    /** V01: a missing targets table (a withdrawal could not find the rows) refuses writes. */
    public function test_a_missing_targets_table_refuses_every_write(): void
    {
        $this->dropForeignKeys();
        Schema::drop('mida_write_action_targets');

        $this->assertRefused();
    }

    /** V03: without record_digest a write cannot be checked against its full source: refused. */
    public function test_a_missing_record_digest_column_refuses_every_write(): void
    {
        Schema::table('mida_write_actions', fn ($table) => $table->dropColumn('record_digest'));

        $this->assertRefused();
    }

    /** Control: the migrated schema is available (a preview is issued). */
    public function test_the_migrated_schema_issues_previews(): void
    {
        [$user, $proposal, $chat] = $this->fixture('control');

        $this->assertNotNull((new MidaWriteGate)->issue('add_process_note', ['process_id' => $proposal->id, 'note' => 'A', 'dry_run' => true],
            $this->previewResult($proposal), $user, $chat->id));
    }

    private function assertRefused(): void
    {
        [$user, $proposal, $chat] = $this->fixture('refused');
        $gate = new MidaWriteGate;

        $this->assertNull($gate->issue('add_process_note', ['process_id' => $proposal->id, 'note' => 'A', 'dry_run' => true],
            $this->previewResult($proposal), $user, $chat->id));
        $this->assertSame(0, DB::table('mida_write_actions')->count());
        $this->assertSame(MidaWriteGate::UNAVAILABLE, (new MidaWriteGate)->authorize('add_process_note',
            ['process_id' => $proposal->id, 'note' => 'A', 'dry_run' => false], $user, $chat->id, 'confirmo M-AAAA'));
    }

    private function dropForeignKeys(): void
    {
        foreach (['mida_write_action_targets', 'mida_write_actions'] as $name) {
            foreach (Schema::getForeignKeys($name) as $foreign) {
                Schema::table($name, fn ($table) => $table->dropForeign($foreign['name']));
            }
        }
    }

    private function previewResult($proposal): array
    {
        return ['ok' => true, 'content' => json_encode(['dry_run' => true, 'preview' => ['note' => 'A']]), 'process_versions' => [$proposal->id => 1]];
    }

    private function fixture(string $tag): array
    {
        $user = $this->staff('CEO', $tag.'-engine@synthetic.test');
        [$proposal] = $this->creditProcess($user, 'LF-ENGINE-'.strtoupper($tag), 'Synthetic Engine Holder');
        $this->actingAs($user);

        return [$user, $proposal, MidaConversation::create(['user_id' => $user->id, 'title' => 'Nova conversa'])];
    }
}

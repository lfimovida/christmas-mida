<?php

namespace Tests\Feature;

use App\Models\WhatsAppMessage;
use App\Services\Speech\SpeechTranscriber;
use App\Services\WhatsAppMediaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\MakesWhatsAppMediaProcesses;
use Tests\Support\FakeSpeechTranscriber;
use Tests\TestCase;

/** Proves the final conditional write fences a purge on a non-transactional ledger. */
class WhatsAppTranscriptionMyIsamTest extends TestCase
{
    use MakesWhatsAppMediaProcesses;
    use RefreshDatabase;

    protected $connectionsToTransact = [];

    public function test_purge_between_final_revalidation_and_write_cannot_resurrect_text(): void
    {
        // LF-101067: any isolated test_* MySQL database (the suite runner names its
        // own), never a real one: this test switches a table to MyISAM.
        $database = (string) DB::connection()->getDatabaseName();
        if (config('app.env') !== 'testing' || config('database.default') !== 'mysql'
            || ! str_starts_with($database, 'test_')) {
            $this->fail('Requires an isolated mysql test_* database.');
        }

        $this->assertSame($database, DB::selectOne('SELECT DATABASE() AS db')->db);
        $this->setUpWhatsAppMedia();
        $speech = new FakeSpeechTranscriber;
        $this->app->instance(SpeechTranscriber::class, $speech);
        $foreignKeys = Schema::getForeignKeys('whatsapp_messages');
        $engineChanged = false;

        try {
            foreach ($foreignKeys as $foreignKey) {
                Schema::table('whatsapp_messages', fn ($table) => $table->dropForeign($foreignKey['name']));
            }
            DB::statement('ALTER TABLE whatsapp_messages ENGINE=MyISAM');
            $engineChanged = DB::table('information_schema.tables')
                ->where('table_schema', DB::connection()->getDatabaseName())
                ->where('table_name', 'whatsapp_messages')->value('ENGINE') === 'MyISAM';
            $this->assertTrue($engineChanged);

            [$proposal, $holder, $user] = $this->makeWaProcess();
            $message = $this->storedMedia($proposal, $holder, self::OGG_BYTES, 'audio/ogg', 'audio')->fresh();
            $fired = false;
            DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$fired, $message, $speech): void {
                if (! $fired && in_array($speech->text, $bindings, true) && str_contains(strtolower($query), 'transcription_status')
                    && str_contains(strtolower($query), 'update `whatsapp_messages`')) {
                    $fired = true;
                    WhatsAppMessage::whereKey($message->id)->update(WhatsAppMediaService::PURGED_COLUMNS);
                }
            });

            $this->actingAs($user)->postJson(route('process.whatsapp.transcribe', [$proposal->id, $message->id]))
                ->assertStatus(202);
            $row = $message->fresh();
            $this->assertTrue($fired);
            $this->assertSame(1, $speech->calls);
            $this->assertNull($row->transcription_attempt);
            $this->assertNull($row->transcription);
            $this->assertSame(WhatsAppMediaService::STATUS_PURGED, $row->media_status);
        } finally {
            // LF-101067: this test runs outside a transaction ($connectionsToTransact = []),
            // so its rows stay committed; make the next RefreshDatabase test migrate afresh
            // (the suite runs WhatsAppTranscriptionTest right after and its webhook found them).
            RefreshDatabaseState::$migrated = false;
            if ($engineChanged) {
                DB::statement('ALTER TABLE whatsapp_messages ENGINE=InnoDB');
                foreach ($foreignKeys as $foreignKey) {
                    Schema::table('whatsapp_messages', fn ($table) => $table->foreign($foreignKey['columns'], $foreignKey['name'])
                        ->references($foreignKey['foreign_columns'])->on($foreignKey['foreign_table'])
                        ->onDelete($foreignKey['on_delete'])->onUpdate($foreignKey['on_update']));
                }
            }
        }
    }
}

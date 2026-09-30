<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $tables = [
            'mida_visual_releases' => ['created_by'],
            'mida_visual_active' => ['release_id'],
            'mida_visual_activation_events' => ['from_release_id', 'to_release_id', 'actor_id'],
        ];

        // Remove all relationships before converting either end of an old FK.
        foreach ($tables as $table => $columns) {
            foreach (Schema::getForeignKeys($table) as $foreign) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropForeign($foreign['name']));
            }
        }

        foreach ($tables as $table => $columns) {
            foreach ($columns as $column) {
                if (! Schema::hasIndex($table, [$column])) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($column));
                }
            }

            $engine = DB::selectOne(
                'SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
                [DB::getDatabaseName(), $table],
            )->engine;

            if (strcasecmp($engine, 'InnoDB') !== 0) {
                DB::statement("ALTER TABLE `{$table}` ENGINE = InnoDB");
            }
        }
    }

    public function down(): void
    {
        // A rollback must not restore forbidden FKs or a non-transactional engine.
    }
};

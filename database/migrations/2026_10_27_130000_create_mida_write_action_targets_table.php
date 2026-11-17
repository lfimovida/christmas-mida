<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Indexed targets of Mida write actions (MidaWriteGate): which processes and
 * leads each action touches, so a withdrawal deletes its actions by key
 * instead of scanning JSON columns. A separate migration because
 * mida_write_actions may already exist where this runs: it also adds the
 * columns later versions of the gate need, and backfills the targets of the
 * existing actions from their process_ids/lead_ids.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mida_write_action_targets')) {
            Schema::create('mida_write_action_targets', function (Blueprint $table) {
                // Required: MidaWriteGate refuses every write unless InnoDB.
                $table->engine = 'InnoDB';
                $table->unsignedBigInteger('action_id');
                $table->string('kind', 16);
                $table->unsignedBigInteger('target_id');
                $table->primary(['action_id', 'kind', 'target_id']);
                $table->index(['kind', 'target_id']);
            });
        }
        if (! Schema::hasTable('mida_write_actions')) {
            return;
        }
        foreach (['reference' => fn (Blueprint $t) => $t->string('reference', 8)->nullable(),
            'block_hash' => fn (Blueprint $t) => $t->char('block_hash', 64)->nullable(),
            'superseded_at' => fn (Blueprint $t) => $t->timestamp('superseded_at')->nullable()] as $column => $add) {
            if (! Schema::hasColumn('mida_write_actions', $column)) {
                Schema::table('mida_write_actions', $add);
            }
        }
        $this->backfill();
    }

    /** Targets for actions created before this table existed (idempotent). */
    public function backfill(): void
    {
        DB::table('mida_write_actions')->whereNotIn('id', DB::table('mida_write_action_targets')->select('action_id'))
            ->orderBy('id')->chunkById(500, function ($actions): void {
                $rows = [];
                foreach ($actions as $action) {
                    foreach (['process' => $action->process_ids, 'lead' => $action->lead_ids] as $kind => $json) {
                        foreach (array_unique(array_map('intval', json_decode((string) $json, true) ?: [])) as $id) {
                            if ($id > 0) {
                                $rows[] = ['action_id' => $action->id, 'kind' => $kind, 'target_id' => $id];
                            }
                        }
                    }
                }
                if ($rows !== []) {
                    DB::table('mida_write_action_targets')->insertOrIgnore($rows);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('mida_write_action_targets');
    }
};

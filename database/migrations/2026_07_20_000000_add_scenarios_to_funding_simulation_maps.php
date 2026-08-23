<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Support multiple simulation scenarios ("multiopções") per proposal, plus
     * the editable loan amount and the monthly instalment (prestação) fields.
     */
    public function up(): void
    {
        Schema::table('funding_simulation_maps', function (Blueprint $table) {
            // Groups banks into scenarios (Cenário A/B/…) within a proposal.
            if (!Schema::hasColumn('funding_simulation_maps', 'scenario_index')) {
                $table->unsignedInteger('scenario_index')->default(0)->after('proposal_id');
            }
            if (!Schema::hasColumn('funding_simulation_maps', 'scenario_name')) {
                $table->string('scenario_name')->nullable()->after('scenario_index');
            }
            // Valor do empréstimo / em dívida — editável no topo do mapa, por cenário.
            if (!Schema::hasColumn('funding_simulation_maps', 'loan_amount')) {
                $table->string('loan_amount')->nullable()->after('scenario_name');
            }
            // Mensalidade (valor da prestação) — distinta do "Valor do crédito" (mensalidade).
            if (!Schema::hasColumn('funding_simulation_maps', 'prestacao')) {
                $table->string('prestacao')->nullable()->after('mensalidade');
            }
        });

        // One row per bank *per scenario* now, not just per bank. Custom short
        // index name — the default composite name exceeds MySQL's 64-char limit.
        $indexExists = fn (string $name) => !empty(DB::select(
            "SHOW INDEX FROM funding_simulation_maps WHERE Key_name = ?", [$name]
        ));

        // Create the NEW unique before dropping the old one: on a fresh install
        // the proposal_id FK is backed by the old composite unique, and MariaDB
        // refuses to drop an FK's only backing index (errno 1553). The new
        // unique also starts with proposal_id, so it takes over as backing index.
        if (!$indexExists('fsm_proposal_scenario_bank_unique')) {
            Schema::table('funding_simulation_maps', function (Blueprint $table) {
                $table->unique(['proposal_id', 'scenario_index', 'bank_name'], 'fsm_proposal_scenario_bank_unique');
            });
        }
        if ($indexExists('funding_simulation_maps_proposal_id_bank_name_unique')) {
            Schema::table('funding_simulation_maps', function (Blueprint $table) {
                $table->dropUnique(['proposal_id', 'bank_name']);
            });
        }
    }

    public function down(): void
    {
        // Mirror up() in reverse. The proposal_id FK is backed by whichever
        // unique index starts with proposal_id; after up() that is
        // fsm_proposal_scenario_bank_unique. MariaDB refuses to drop an FK's
        // only backing index (errno 1553 -> SQLSTATE 42000), so we must first
        // recreate the old composite unique — which also starts with
        // proposal_id and takes over as the FK's backing index — and only then
        // drop the scenario unique. Doing it the other way round breaks
        // migrate:rollback for everyone, including the DatabaseMigrations trait
        // (LF-100114).
        $indexExists = fn (string $name) => !empty(DB::select(
            "SHOW INDEX FROM funding_simulation_maps WHERE Key_name = ?", [$name]
        ));

        // NOTE: recreating the (proposal_id, bank_name) unique is destructive on
        // populated data — after up() a proposal can legitimately hold two rows
        // for the same bank across scenario_index 0/1, which now collide and
        // raise 1062. This down() is a schema reversal for empty/rollback-only
        // use; on real data, de-duplicate (e.g. keep scenario_index = 0) before
        // rolling back.
        if (!$indexExists('funding_simulation_maps_proposal_id_bank_name_unique')) {
            Schema::table('funding_simulation_maps', function (Blueprint $table) {
                $table->unique(['proposal_id', 'bank_name']);
            });
        }

        if ($indexExists('fsm_proposal_scenario_bank_unique')) {
            Schema::table('funding_simulation_maps', function (Blueprint $table) {
                $table->dropUnique('fsm_proposal_scenario_bank_unique');
            });
        }

        Schema::table('funding_simulation_maps', function (Blueprint $table) {
            foreach (['scenario_index', 'scenario_name', 'loan_amount', 'prestacao'] as $column) {
                if (Schema::hasColumn('funding_simulation_maps', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};

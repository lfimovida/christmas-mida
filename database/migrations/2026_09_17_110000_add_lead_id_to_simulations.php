<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100249 — a public insurance simulation now feeds the Lead Centre. The
 * simulation keeps a pointer to the lead it created or updated, so the lead
 * detail can list the person's simulations.
 *
 * Additive and nullable: existing simulations keep every value and simply have
 * no lead (no backfill — decision 17/09/2026). Deleting a lead leaves its
 * simulations in place, unlinked.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('simulations', 'lead_id')) {
            return;
        }

        Schema::table('simulations', function (Blueprint $table) {
            $table->foreignId('lead_id')->nullable()->after('assigned_id')
                ->constrained('leads')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('simulations', 'lead_id')) {
            return;
        }

        Schema::table('simulations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('lead_id');
        });
    }
};

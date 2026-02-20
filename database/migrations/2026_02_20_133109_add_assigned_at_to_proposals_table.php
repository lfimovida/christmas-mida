<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Adds assigned_at timestamp to track when a process was assigned/reassigned.
     * For existing rows, defaults to created_at (the person who submitted is the initial responsible).
     */
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->timestamp('assigned_at')->nullable()->after('creator_id');
        });

        // Back-fill existing rows: assigned_at = created_at
        DB::table('proposals')
            ->whereNull('assigned_at')
            ->update(['assigned_at' => DB::raw('created_at')]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->dropColumn('assigned_at');
        });
    }
};

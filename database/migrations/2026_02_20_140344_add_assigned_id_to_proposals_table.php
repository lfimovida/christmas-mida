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
     * Adds assigned_id to track who is currently responsible for a process,
     * separate from creator_id which tracks who originally submitted it.
     * For existing rows, defaults assigned_id to creator_id (the submitter is
     * the initial responsible person).
     */
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->unsignedBigInteger('assigned_id')->nullable()->after('creator_id');
            $table->foreign('assigned_id')->references('id')->on('users')->onDelete('set null');
        });

        // Back-fill: the submitter is the initial responsible person
        DB::table('proposals')
            ->whereNull('assigned_id')
            ->whereNotNull('creator_id')
            ->update(['assigned_id' => DB::raw('creator_id')]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->dropForeign(['assigned_id']);
            $table->dropColumn('assigned_id');
        });
    }
};

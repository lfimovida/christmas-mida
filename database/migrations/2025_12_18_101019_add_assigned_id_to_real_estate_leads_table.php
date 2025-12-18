<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('real_estate_leads', function (Blueprint $table) {
            $table->foreignId('assigned_id')->nullable()->after('agent_id')->constrained('users')->onDelete('set null');
            $table->index(['assigned_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('real_estate_leads', function (Blueprint $table) {
            $table->dropForeign(['assigned_id']);
            $table->dropColumn('assigned_id');
        });
    }
};

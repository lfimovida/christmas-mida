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
        if (Schema::hasColumn('performance_analyses', 'submitted_at')) {
            return;
        }
        Schema::table('performance_analyses', function (Blueprint $table) {
            $table->timestamp('submitted_at')->nullable()->after('team');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('performance_analyses', function (Blueprint $table) {
            $table->dropColumn('submitted_at');
        });
    }
};

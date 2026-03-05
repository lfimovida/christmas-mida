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
        if (Schema::hasColumn('performance_analyses', 'credits')) {
            return;
        }
        Schema::table('performance_analyses', function (Blueprint $table) {
            $table->decimal('credits', 10, 2)->default(0)->after('api');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('performance_analyses', function (Blueprint $table) {
            $table->dropColumn('credits');
        });
    }
};

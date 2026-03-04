<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('wallet_threshold_history', 'notes')) {
            Schema::table('wallet_threshold_history', function (Blueprint $table) {
                $table->string('notes')->nullable()->after('changed_by_user_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('wallet_threshold_history', 'notes')) {
            Schema::table('wallet_threshold_history', function (Blueprint $table) {
                $table->dropColumn('notes');
            });
        }
    }
};

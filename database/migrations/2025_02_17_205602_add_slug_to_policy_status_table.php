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
        Schema::table('policy_statuses', function (Blueprint $table) {
            if (!Schema::hasColumn('policy_statuses', 'slug')) {
                $table->string('slug')->nullable();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Copy-paste fix: up() adds `slug` to policy_statuses, so down() must
        // drop it from policy_statuses — not payment_options (which has no such
        // column, so the old code failed migrate:rollback with 1091). (LF-100114.)
        Schema::table('policy_statuses', function (Blueprint $table) {
            if (Schema::hasColumn('policy_statuses', 'slug')) {
                $table->dropColumn('slug');
            }
        });
    }
};

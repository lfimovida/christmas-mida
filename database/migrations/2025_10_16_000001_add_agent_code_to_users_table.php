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
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'agent_code')) {
                $table->string('agent_code', 50)->nullable()->unique()->after('email');
                $table->index('agent_code', 'idx_users_agent_code');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'agent_code')) {
                $table->dropIndex('idx_users_agent_code');
                $table->dropColumn('agent_code');
            }
        });
    }
};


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
        Schema::table('policies', function (Blueprint $table) {
            if (!Schema::hasColumn('policies', 'current_payment_status')) {
                $table->enum('current_payment_status', ['all_paid', 'some_overdue', 'in_collection', 'cancelled'])
                    ->default('all_paid')
                    ->after('cancel_date');
            }
            
            if (!Schema::hasColumn('policies', 'last_payment_update')) {
                $table->timestamp('last_payment_update')->nullable()->after('current_payment_status');
            }
            
            if (!Schema::hasColumn('policies', 'real_vida_agent_code')) {
                $table->string('real_vida_agent_code', 50)->nullable()->after('last_payment_update');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('policies', function (Blueprint $table) {
            if (Schema::hasColumn('policies', 'current_payment_status')) {
                $table->dropColumn('current_payment_status');
            }
            if (Schema::hasColumn('policies', 'last_payment_update')) {
                $table->dropColumn('last_payment_update');
            }
            if (Schema::hasColumn('policies', 'real_vida_agent_code')) {
                $table->dropColumn('real_vida_agent_code');
            }
        });
    }
};


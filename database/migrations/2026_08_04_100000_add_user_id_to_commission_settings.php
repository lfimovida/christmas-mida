<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-user commission setting exceptions.
 *
 * A row with user_id = NULL is the general setting for the role (every existing
 * row). A row with user_id set overrides it for that user only — currently used
 * by the Gestor(a) de Crédito per-process fee (credit_gc_process_fee), where the
 * 0,25% default stays global and only exceptions get their own row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commission_settings', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('role')
                ->constrained('users')->onDelete('cascade');
        });

        Schema::table('commission_settings', function (Blueprint $table) {
            $table->dropIndex('idx_commission_settings_lookup');
            $table->index(
                ['category', 'role', 'user_id', 'insurance_type_slug', 'setting_key'],
                'idx_commission_settings_lookup'
            );
        });
    }

    public function down(): void
    {
        Schema::table('commission_settings', function (Blueprint $table) {
            $table->dropIndex('idx_commission_settings_lookup');
        });

        Schema::table('commission_settings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
            $table->index(
                ['category', 'role', 'insurance_type_slug', 'setting_key'],
                'idx_commission_settings_lookup'
            );
        });
    }
};

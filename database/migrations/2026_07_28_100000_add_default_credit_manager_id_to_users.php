<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * LF-148 follow-up — per-user default Gestor(a) de Crédito.
     *
     * When set on a user (registos internos), every credit process that user
     * creates is auto-assigned to this GC at creation instead of landing in
     * the "Por Atribuir" queue. NULL keeps the previous behaviour: unassigned,
     * waiting for a deliberate decision. It is a creation-time default only —
     * changing it never touches processes that already exist.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'default_credit_manager_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->foreignId('default_credit_manager_id')
                    ->nullable()
                    ->after('can_access_insurance')
                    ->constrained('users')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'default_credit_manager_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropConstrainedForeignId('default_credit_manager_id');
            });
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Links a credit process (proposals with business_sector_id = 2) to the external
 * Parceiro(a) de Negócio (a BusinessPartner user) who referred/partners on it.
 *
 * NULL means no partner is associated — the process simply has no partner in the
 * communication channel. The link mirrors the credit_manager_id assignment shape
 * (nullable FK -> users, nullOnDelete) added in
 * 2026_07_24_100000_add_credit_manager_id_to_proposals, so the partner can be
 * resolved as a channel recipient and as an email-settings user-related field,
 * and so a Business Partner's visibility can be scoped to his own processes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('proposals', 'business_partner_id')) {
            Schema::table('proposals', function (Blueprint $table) {
                $table->foreignId('business_partner_id')
                    ->nullable()
                    ->after('credit_manager_id')
                    ->constrained('users')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('proposals', 'business_partner_id')) {
            Schema::table('proposals', function (Blueprint $table) {
                $table->dropConstrainedForeignId('business_partner_id');
            });
        }
    }
};

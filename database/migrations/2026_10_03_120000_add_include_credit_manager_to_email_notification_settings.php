<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100473 — a Gestora de Crédito atribuída ao processo (credit_manager_id)
 * passa a ser destinatária configurável das Definições de Email.
 *
 * Coluna booleana `include_credit_manager` (aditiva, como `include_assigned`):
 * não mexe em cargos, emails nem user_related_field. Ligada por omissão nos
 * quatro avisos internos do processo; o que um admin configurou fica como está.
 * Sem FK (MyISAM-safe).
 */
return new class extends Migration
{
    private const KEYS = [
        'funding_documents_submitted',
        'funding_rgpd_signed',
        'funding_bank_selected',
        'funding_stage_changed',
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('email_notification_settings', 'include_credit_manager')) {
            Schema::table('email_notification_settings', function (Blueprint $table) {
                $table->boolean('include_credit_manager')->default(false)->after('include_assigned');
            });
        }

        $typeIds = DB::table('email_notification_types')->whereIn('key', self::KEYS)->pluck('id');
        if ($typeIds->isNotEmpty()) {
            DB::table('email_notification_settings')
                ->whereIn('email_notification_type_id', $typeIds)
                ->update(['include_credit_manager' => true]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('email_notification_settings', 'include_credit_manager')) {
            Schema::table('email_notification_settings', function (Blueprint $table) {
                $table->dropColumn('include_credit_manager');
            });
        }
    }
};

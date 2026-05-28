<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Adds a second notification type that fires alongside funding_documents_rejected,
     * dedicated to letting the responsible consultor know their client's submission
     * was returned. Configurable from /admin/definicoes-email like every other type.
     */
    public function up(): void
    {
        $existing = DB::table('email_notification_types')
            ->where('key', 'funding_documents_rejected_consultant')
            ->first();

        if ($existing) {
            return; // idempotent — already added
        }

        $typeId = DB::table('email_notification_types')->insertGetId([
            'key'         => 'funding_documents_rejected_consultant',
            'name'        => 'Documentação Devolvida (Notificação ao Consultor)',
            'description' => 'Email ao consultor responsável quando a equipa de crédito devolve a documentação submetida pelo seu cliente. Cópia interna do aviso enviado ao cliente, com link para o detalhe do processo.',
            'category'    => 'proposals',
            'is_active'   => true,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        DB::table('email_notification_settings')->insert([
            'email_notification_type_id' => $typeId,
            'is_enabled'         => true,
            'recipient_type'     => 'user_related',
            'recipient_roles'    => null,
            'recipient_emails'   => json_encode([]),
            'user_related_field' => 'creator_id',
            'created_at'         => now(),
            'updated_at'         => now(),
        ]);
    }

    public function down(): void
    {
        $type = DB::table('email_notification_types')
            ->where('key', 'funding_documents_rejected_consultant')
            ->first();

        if (!$type) {
            return;
        }

        DB::table('email_notification_settings')
            ->where('email_notification_type_id', $type->id)
            ->delete();

        DB::table('email_notification_types')
            ->where('id', $type->id)
            ->delete();
    }
};

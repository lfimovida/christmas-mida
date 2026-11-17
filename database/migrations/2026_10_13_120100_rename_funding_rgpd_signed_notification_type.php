<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LF-1494 — the staff email «RGPD assinado por todos» also fires for a company
 * process, signed by managing partners rather than holders. Its type name
 * (Admin → Definições de Email, process timeline) becomes neutral.
 *
 * Only the untouched default is renamed: a name an admin already changed stays.
 */
return new class extends Migration
{
    private const OLD = 'RGPD Assinado por Todos os Titulares (Notificação ao Staff)';
    private const NEW = 'RGPD Assinado por Todos (Notificação ao Staff)';

    public function up(): void
    {
        DB::table('email_notification_types')
            ->where('key', 'funding_rgpd_signed')
            ->where('name', self::OLD)
            ->update(['name' => self::NEW]);
    }

    public function down(): void
    {
        DB::table('email_notification_types')
            ->where('key', 'funding_rgpd_signed')
            ->where('name', self::NEW)
            ->update(['name' => self::OLD]);
    }
};

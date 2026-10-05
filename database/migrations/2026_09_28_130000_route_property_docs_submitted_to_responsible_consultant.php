<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LF-100383 (Ricardo, 28/09/2026) — «o proprietário submeteu documentos» goes
 * to the consultant the card shows: assigned, else who created the process,
 * else the CEO (RealEstateProcess::responsible_consultant_id). Before, a process
 * without an assigned consultant told nobody.
 *
 * Only a setting still on the shipped default is moved, so a choice made in the
 * backoffice is never overwritten; running it again changes nothing.
 * EmailNotificationTypesSeeder carries the same default for new installs.
 */
return new class extends Migration
{
    private const KEY = 'real_estate_property_documents_submitted';

    public function up(): void
    {
        $this->move('assigned_user_id', 'responsible_consultant_id');
    }

    public function down(): void
    {
        $this->move('responsible_consultant_id', 'assigned_user_id');
    }

    private function move(string $from, string $to): void
    {
        $typeId = DB::table('email_notification_types')->where('key', self::KEY)->value('id');

        if (! $typeId) {
            return;
        }

        DB::table('email_notification_settings')
            ->where('email_notification_type_id', $typeId)
            ->where('user_related_field', $from)
            ->update(['user_related_field' => $to, 'updated_at' => now()]);
    }
};

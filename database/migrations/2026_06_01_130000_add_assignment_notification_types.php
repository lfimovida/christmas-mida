<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Adds the "process/proposal assigned" notification types, so that when a
     * responsible is assigned (or reassigned) the new responsible is notified —
     * alongside the CEO and the new responsible's direct supervisor. All three
     * recipients are configurable on /admin/definicoes-email.
     *
     * Recipients: roles [CEO] + the assigned user (user_related_field assigned_id)
     * + the supervisor of that assigned user (include_supervisor).
     */
    private const TYPES = [
        [
            'key' => 'process_assigned',
            'name' => 'Processo de Financiamento Atribuído',
            'description' => 'Quando um responsável é atribuído (ou reatribuído) a um processo de financiamento, notifica o novo responsável, o CEO e o seu superior hierárquico.',
            'category' => 'financing',
        ],
        [
            'key' => 'proposal_assigned',
            'name' => 'Proposta de Seguro Atribuída',
            'description' => 'Quando um responsável é atribuído (ou reatribuído) a uma proposta de seguro, notifica o novo responsável, o CEO e o seu superior hierárquico.',
            'category' => 'proposals',
        ],
    ];

    public function up(): void
    {
        foreach (self::TYPES as $type) {
            if (DB::table('email_notification_types')->where('key', $type['key'])->exists()) {
                continue;
            }

            $typeId = DB::table('email_notification_types')->insertGetId([
                'key' => $type['key'],
                'name' => $type['name'],
                'description' => $type['description'],
                'category' => $type['category'],
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('email_notification_settings')->insert([
                'email_notification_type_id' => $typeId,
                'is_enabled' => true,
                'recipient_type' => 'mixed',
                'recipient_roles' => json_encode(['CEO']),
                'recipient_emails' => json_encode([]),
                'user_related_field' => 'assigned_id',
                'include_supervisor' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        foreach (self::TYPES as $type) {
            $row = DB::table('email_notification_types')->where('key', $type['key'])->first();
            if ($row) {
                DB::table('email_notification_settings')->where('email_notification_type_id', $row->id)->delete();
                DB::table('email_notification_types')->where('id', $row->id)->delete();
            }
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Add pdeads_eligible notification type
        $pdeadsType = DB::table('email_notification_types')->insertGetId([
            'key' => 'pdeads_eligible',
            'name' => 'Consultor Elegível para PDEADS',
            'description' => 'Notificação enviada quando um consultor atinge 5 apólices ativas e se torna elegível para o curso PDEADS.',
            'category' => 'policy',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('email_notification_settings')->insert([
            'email_notification_type_id' => $pdeadsType,
            'is_enabled' => true,
            'recipient_type' => 'roles',
            'recipient_roles' => json_encode(['FinancialDirector']),
            'recipient_emails' => json_encode([]),
            'user_related_field' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Add trainee_reproved notification type
        $traineeType = DB::table('email_notification_types')->insertGetId([
            'key' => 'trainee_reproved',
            'name' => 'Formando Reprovado',
            'description' => 'Notificação enviada à Diretora Financeira quando um formando é reprovado num teste da academia.',
            'category' => 'academy',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('email_notification_settings')->insert([
            'email_notification_type_id' => $traineeType,
            'is_enabled' => true,
            'recipient_type' => 'roles',
            'recipient_roles' => json_encode(['FinancialDirector']),
            'recipient_emails' => json_encode([]),
            'user_related_field' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $pdeadsType = DB::table('email_notification_types')->where('key', 'pdeads_eligible')->first();
        if ($pdeadsType) {
            DB::table('email_notification_settings')->where('email_notification_type_id', $pdeadsType->id)->delete();
            DB::table('email_notification_types')->where('id', $pdeadsType->id)->delete();
        }

        $traineeType = DB::table('email_notification_types')->where('key', 'trainee_reproved')->first();
        if ($traineeType) {
            DB::table('email_notification_settings')->where('email_notification_type_id', $traineeType->id)->delete();
            DB::table('email_notification_types')->where('id', $traineeType->id)->delete();
        }
    }
};

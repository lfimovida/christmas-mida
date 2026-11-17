<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mida_finance_alert_attempts', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->string('request_id', 128);
            $table->char('event_hash', 64)->index();
            $table->string('status', 32);
            $table->json('recipients')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('attempted_at')->index();
            $table->timestamps();
            $table->unique(['event_hash', 'request_id']);
        });

        $typeId = DB::table('email_notification_types')->where('key', 'mida_finance_alert')->value('id');
        if (!$typeId) {
            $typeId = DB::table('email_notification_types')->insertGetId([
                'key' => 'mida_finance_alert', 'name' => 'Mida — Alerta Financeiro',
                'description' => 'Preparação de alertas financeiros; entrega desativada até aprovação operacional.',
                'category' => 'system', 'is_active' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('email_notification_settings')->updateOrInsert(
            ['email_notification_type_id' => $typeId],
            ['is_enabled' => false, 'channel' => 'email', 'recipient_type' => 'roles',
             'recipient_roles' => json_encode([]), 'recipient_emails' => json_encode([]),
             'user_related_field' => null, 'created_at' => now(), 'updated_at' => now()]
        );
    }

    public function down(): void
    {
        $id = DB::table('email_notification_types')->where('key', 'mida_finance_alert')->value('id');
        if ($id) {
            DB::table('email_notification_settings')->where('email_notification_type_id', $id)->delete();
            DB::table('email_notification_types')->where('id', $id)->delete();
        }
        Schema::dropIfExists('mida_finance_alert_attempts');
    }
};

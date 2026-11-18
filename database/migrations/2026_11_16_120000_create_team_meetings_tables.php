<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1772 (fatia 2) — separador «Reunião» das Comunicações: a equipa marca uma
 * reunião (Zoom / Teams / Google Meet) num registo (apólice ou processo de
 * imobiliário); o convite segue por email (Admin → Definições de Email, tipo
 * `team_meeting_invite`) e por WhatsApp (fase 1: simulação, nada sai).
 *
 * `team_recording_consents`: o consentimento do cliente para a Mida gravar e
 * fazer a ata, pedido UMA vez por registo (decisão do André, 15/11) numa
 * página pública com token; retirar é tão fácil como dar (RGPD art. 7.º, 3).
 *
 * Sem chaves estrangeiras, como em team_whatsapp_messages: assunto polimórfico
 * e `policies` é MyISAM no DEV. Limpeza: TeamMeetings::forgetSubject.
 */
return new class extends Migration
{
    private const TYPE = [
        'key' => 'team_meeting_invite',
        'name' => 'Comunicações — Convite para Reunião ao Cliente',
        'description' => 'Convite enviado ao cliente quando a equipa marca uma reunião (Zoom, Teams ou Google Meet) no separador Comunicações de uma apólice ou de um processo de imobiliário (LF-1772). Leva a ligação e, se a Mida fizer a ata, o pedido de consentimento para gravar.',
        'category' => 'system',
    ];

    public function up(): void
    {
        Schema::create('team_meetings', function (Blueprint $table) {
            $table->id();
            $table->string('team', 20);                 // seguros | imobiliario
            $table->string('subject_type', 40);         // policy | real_estate_process
            $table->unsignedBigInteger('subject_id');
            $table->string('platform', 20);             // zoom | teams | meet (MidaMeeting::PLATFORMS)
            $table->text('join_url');                   // encriptado (cast)
            $table->timestamp('starts_at');
            // «A Mida entra e faz a ata»: o pedido de quem marcou. A Mida só entra
            // com o consentimento do cliente (team_recording_consents).
            $table->boolean('with_mida')->default(false);
            // A declaração do organizador da Mida Meet (MeetingAuthority::VERSION).
            $table->string('authority_version', 40)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('invite_email', 254)->nullable();
            // sent | failed | no_address | disabled
            $table->string('invite_email_status', 20)->nullable();
            $table->unsignedBigInteger('invite_whatsapp_message_id')->nullable();
            // Fatia 3: a reunião da Mida Meet criada para esta.
            $table->unsignedBigInteger('mida_meeting_id')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['subject_type', 'subject_id', 'starts_at'], 'team_meetings_subject_idx');
        });

        Schema::create('team_recording_consents', function (Blueprint $table) {
            $table->id();
            $table->string('subject_type', 40);
            $table->unsignedBigInteger('subject_id');
            $table->char('token', 64)->unique();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->string('accepted_ip', 45)->nullable();
            $table->string('accepted_user_agent', 255)->nullable();
            // A versão do texto que o cliente aceitou (TeamRecordingConsent::TEXT_VERSION).
            $table->string('accepted_text_version', 40)->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();

            $table->unique(['subject_type', 'subject_id'], 'team_rec_consent_subject_uq');
        });

        if (! DB::table('email_notification_types')->where('key', self::TYPE['key'])->exists()) {
            $typeId = DB::table('email_notification_types')->insertGetId(self::TYPE + [
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('email_notification_settings')->insert([
                'email_notification_type_id' => $typeId,
                'is_enabled' => true,
                'recipient_type' => 'user_related',
                'recipient_roles' => null,
                'recipient_emails' => json_encode([]),
                'user_related_field' => 'form_email',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('team_meetings');
        Schema::dropIfExists('team_recording_consents');
        $ids = DB::table('email_notification_types')->where('key', self::TYPE['key'])->pluck('id');
        DB::table('email_notification_settings')->whereIn('email_notification_type_id', $ids)->delete();
        DB::table('email_notification_types')->whereIn('id', $ids)->delete();
    }
};

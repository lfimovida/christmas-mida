<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1560 (fase B, fatia 1) — os documentos que o robô obtém dos portais.
 *
 *  - `documents.origin`: de onde veio o ficheiro. NULL = como sempre (o
 *    cliente ou a equipa carregaram-no); 'portal' = obtido automaticamente do
 *    portal (AT / SS Direta) pelo robô. Código técnico, nunca texto livre.
 *  - `portal_robot_runs`: o registo de auditoria de cada import — quem, quando,
 *    para que processo e titular, que documentos e com que resultado. SEM
 *    dados de login (o robô nunca os vê) e sem texto das páginas: só os ids
 *    dos documentos, estados e os ids dos ficheiros arquivados.
 *  - `funding_portal_documents_obtained`: o aviso à gestora (sino + email),
 *    pelas Definições de Email, com os mesmos destinatários por omissão do
 *    «Cliente submeteu documentos». firstOrCreate: o que um administrador já
 *    configurou não é reescrito; o EmailNotificationTypesSeeder tem a mesma
 *    linha.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('documents', 'origin')) {
            Schema::table('documents', function (Blueprint $table) {
                $table->string('origin', 32)->nullable()->after('document_type');
            });
        }

        if (! Schema::hasTable('portal_robot_runs')) {
            Schema::create('portal_robot_runs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('proposal_id')->constrained('proposals')->cascadeOnDelete();
                $table->unsignedBigInteger('account_holder_id')->nullable()->index();
                $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
                // artisan (fatia 1) | session (fatia 2: o login transmitido)
                $table->string('source', 16);
                // ok | partial | failed | refused
                $table->string('status', 16);
                // por que razão nada foi arquivado (closed, approved, rgpd_pending, …)
                $table->string('refusal', 32)->nullable();
                // [{doc, part, robot_status, outcome, slot_id, document_id, sha256}]
                $table->json('documents');
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();
            });
        }

        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'funding_portal_documents_obtained'],
            [
                'name' => 'Documentos Obtidos Automaticamente do Portal (Notificação ao Staff)',
                'description' => 'Dispara quando o robô dos portais (AT / Segurança Social) arquiva documentos nos documentos de um titular, com a lista do que foi obtido e do que ainda falta.',
                'category' => 'financing',
                'is_active' => true,
            ]
        );
        EmailNotificationSetting::firstOrCreate(
            ['email_notification_type_id' => $type->id],
            [
                'is_enabled' => true,
                'recipient_type' => 'mixed',
                'recipient_roles' => ['CreditManager', 'CEO'],
                'recipient_emails' => [],
                'user_related_field' => 'creator_id',
                'include_supervisor' => true,
                'include_assigned' => false,
                'include_credit_manager' => true,
            ]
        );
    }

    public function down(): void
    {
        $type = EmailNotificationType::where('key', 'funding_portal_documents_obtained')->first();
        if ($type) {
            EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
            $type->delete();
        }

        Schema::dropIfExists('portal_robot_runs');

        if (Schema::hasColumn('documents', 'origin')) {
            Schema::table('documents', function (Blueprint $table) {
                $table->dropColumn('origin');
            });
        }
    }
};

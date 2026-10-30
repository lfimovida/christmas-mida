<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1560 (fatia 2) — o login transmitido: o cliente entra no portal real
 * (AT / SS Direta) a partir da página do pedido de documentos, num browser
 * isolado do nosso serviço de sessões, e o robô recolhe depois os documentos.
 *
 *  - `portal_robot_sessions`: uma linha por sessão — de que processo e
 *    titular, que portal, que documentos foram pedidos, em que estado está e
 *    porque acabou. SEM dados de login (o nosso código nunca os lê: os
 *    eventos de teclado passam do browser do cliente para o browser isolado
 *    sem ficarem em lado nenhum) e sem texto das páginas. `uuid` é o id que o
 *    serviço de sessões conhece; `reason` é um código técnico.
 *  - `funding_portal_documents_client`: o aviso ao CLIENTE (por documento:
 *    obtido / não obtido, carregue à mão), pelas Definições de Email, ao
 *    endereço do titular (form_email). O aviso à gestora é o da fatia 1
 *    (`funding_portal_documents_obtained`). firstOrCreate: o que um
 *    administrador já configurou não é reescrito; o EmailNotificationTypesSeeder
 *    tem a mesma linha.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('portal_robot_sessions')) {
            Schema::create('portal_robot_sessions', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('proposal_id')->constrained('proposals')->cascadeOnDelete();
                $table->unsignedBigInteger('account_holder_id')->nullable()->index();
                // at | ss
                $table->string('portal', 4);
                // os ids do robô pedidos nesta sessão (at_irs, ss_nao_divida, …)
                $table->json('documents');
                // starting | waiting | streaming | collecting | done | failed | expired | cancelled
                $table->string('status', 16)->index();
                // código técnico: idle_timeout, login_timeout, client_left, service_unavailable, …
                $table->string('reason', 32)->nullable();
                // MED-1: sha256 do segredo do separador que abriu a sessão (o
                // segredo fica só na memória dessa página); bilhetes novos e o
                // estado só para quem o apresenta
                $table->string('tab_key_hash', 64)->nullable();
                // o consentimento dado na página: versão do texto e quando
                $table->string('consent_version', 32)->nullable();
                $table->timestamp('consented_at')->nullable();
                $table->unsignedBigInteger('portal_robot_run_id')->nullable();
                $table->timestamp('expires_at');
                $table->timestamp('authenticated_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();
                $table->index(['proposal_id', 'status']);
            });
        }

        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'funding_portal_documents_client'],
            [
                'name' => 'Documentos Obtidos Automaticamente do Portal (Notificação ao Cliente)',
                'description' => 'Email ao titular depois de o robô dos portais (AT / Segurança Social) recolher os documentos que ele pediu na página do pedido de documentos: o que foi obtido e o que tem de carregar à mão.',
                'category' => 'financing',
                'is_active' => true,
            ]
        );
        EmailNotificationSetting::firstOrCreate(
            ['email_notification_type_id' => $type->id],
            [
                'is_enabled' => true,
                'recipient_type' => 'user_related',
                'recipient_roles' => null,
                'recipient_emails' => [],
                'user_related_field' => 'form_email',
                'include_supervisor' => false,
                'include_assigned' => false,
                'include_credit_manager' => false,
            ]
        );
    }

    public function down(): void
    {
        $type = EmailNotificationType::where('key', 'funding_portal_documents_client')->first();
        if ($type) {
            EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
            $type->delete();
        }

        Schema::dropIfExists('portal_robot_sessions');
    }
};

<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-252 — o registo das retiradas de consentimento que NÃO apagam o processo.
 *
 *  - `credit_partial`: crédito escriturado. A retenção legal (AML 7 anos,
 *    fiscal 10 anos) impede o apagamento, mas o que dependia só do
 *    consentimento para: marketing, WhatsApp e Mida (decisão do André, 26/10).
 *  - `real_estate`: proprietário de um processo imobiliário que retira depois
 *    de assinar. O marketing para logo; a eliminação do resto é feita pela
 *    equipa (o que apagar no imobiliário ainda não tem regra — LF-100135).
 *
 * Só ids, o tipo e datas: nenhum dado da pessoa. Uma linha por consentimento
 * (unique), para a retirada ser idempotente — um segundo clique não regista
 * uma segunda retirada nem volta a avisar a equipa.
 *
 * InnoDB explícito, como o rgpd_withdrawal_erasures: dev tem tabelas MyISAM e
 * esta tem de acompanhar a transação da retirada.
 *
 * Também cria o tipo de email `rgpd_withdrawal_bank_notice` (aviso aos bancos
 * que receberam o dossier de um processo retirado), DESLIGADO por omissão: o
 * texto vai a terceiros e a L&F liga-o na página Email Settings quando o
 * aprovar. A mesma entrada vive no EmailNotificationTypesSeeder — muda as duas.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('rgpd_withdrawal_requests')) {
            Schema::create('rgpd_withdrawal_requests', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->id();
                $table->string('kind', 32);
                $table->unsignedBigInteger('consent_id');
                $table->unsignedBigInteger('proposal_id')->nullable()->index();
                $table->unsignedBigInteger('real_estate_process_id')->nullable()->index();
                // Os tratamentos parados, ex. ["marketing","whatsapp","mida"].
                $table->json('stopped');
                $table->timestamp('requested_at');
                $table->timestamps();
                $table->unique(['kind', 'consent_id']);
            });
        }

        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'rgpd_withdrawal_bank_notice'],
            [
                'name' => 'RGPD — Aviso aos Bancos de Retirada de Consentimento',
                'description' => 'Quando um cliente retira o consentimento RGPD e os dados são apagados, avisa os bancos que receberam o dossier desse processo (RGPD art. 17.º, n.º 2, e art. 19.º) para pararem o tratamento e apagarem os dados, salvo obrigação legal. Os destinatários são os bancos a quem o processo foi enviado; aqui liga-se o envio e escolhe-se quem recebe cópia interna. Desligado por omissão.',
                'category' => 'financing',
                'is_active' => true,
            ]
        );

        // firstOrCreate: uma configuração já gravada na página não é reposta.
        EmailNotificationSetting::firstOrCreate(
            ['email_notification_type_id' => $type->id],
            [
                'is_enabled' => false,
                'recipient_type' => 'emails',
                'recipient_roles' => null,
                'recipient_emails' => [],
                'user_related_field' => null,
                'include_supervisor' => false,
                'include_assigned' => false,
            ]
        );
    }

    public function down(): void
    {
        $type = EmailNotificationType::where('key', 'rgpd_withdrawal_bank_notice')->first();
        if ($type) {
            EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
            $type->delete();
        }
        Schema::dropIfExists('rgpd_withdrawal_requests');
    }
};

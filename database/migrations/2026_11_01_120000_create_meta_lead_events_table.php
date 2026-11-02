<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100054 — Leads Fase 3: lead ads da Meta (Facebook/Instagram).
 *
 * `meta_lead_events` é a caixa de entrada do webhook: uma linha por lead da
 * Meta, única pelo `leadgen_id` (a Meta reenvia; a segunda entrega não faz
 * nada). Guarda SÓ ids da Meta e o estado do tratamento — nunca o nome, o
 * email ou o telefone, que a Meta não manda no webhook e que vão diretamente
 * para a lead (Centro de Leads) quando o `meta-leads:process` os vai buscar.
 *
 * O tipo de email `new_meta_lead` avisa a direção, pelas Definições de Email
 * (EmailNotificationSetting), como o pedido de financiamento do site.
 * Registado por migração E pelo seeder, como o 2026_09_17_100100.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('meta_lead_events')) {
            Schema::create('meta_lead_events', function (Blueprint $table) {
                $table->id();
                $table->string('leadgen_id', 64)->unique();
                $table->string('page_id', 64)->nullable();
                $table->string('form_id', 64)->nullable();
                $table->string('ad_id', 64)->nullable();
                // pending → processing → processed | failed | ignored
                $table->string('status', 16)->default('pending')->index();
                $table->unsignedSmallInteger('attempts')->default(0);
                // Só um código técnico (p. ex. «graph_http_400»), nunca a resposta da Meta.
                $table->string('last_error', 120)->nullable();
                $table->unsignedBigInteger('lead_id')->nullable()->index();
                // Revisão #842: espera entre tentativas (MetaLeadEvent::BACKOFF_MINUTES).
                $table->timestamp('next_attempt_at')->nullable()->index();
                // Quando a direção foi avisada de que a lead falhou de vez.
                $table->timestamp('failed_alerted_at')->nullable();
                $table->timestamp('meta_created_at')->nullable();
                $table->timestamp('processed_at')->nullable();
                $table->timestamps();
            });
        }

        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'new_meta_lead'],
            [
                'name' => 'Nova Lead da Meta (Facebook/Instagram)',
                'description' => 'Quando chega uma lead de um anúncio da Meta (lead ads). Entra como lead no Centro de Leads.',
                'category' => 'leads',
                'is_active' => true,
            ]
        );

        EmailNotificationSetting::firstOrCreate(
            ['email_notification_type_id' => $type->id],
            [
                'is_enabled' => true,
                'recipient_type' => 'roles',
                'recipient_roles' => ['CEO', 'MarketingDirector'],
                'recipient_emails' => [],
                'user_related_field' => null,
                'include_supervisor' => false,
                'include_assigned' => false,
            ]
        );

        // Revisão #842 — uma lead da Meta que falhou todas as tentativas. Só ids.
        $failed = EmailNotificationType::updateOrCreate(
            ['key' => 'meta_lead_failed'],
            [
                'name' => 'Lead da Meta por Tratar (falhou)',
                'description' => 'Quando uma lead de um anúncio da Meta falha todas as tentativas de entrar no Centro de Leads. Leva só ids; tentar de novo com php artisan meta-leads:retry.',
                'category' => 'leads',
                'is_active' => true,
            ]
        );

        EmailNotificationSetting::firstOrCreate(
            ['email_notification_type_id' => $failed->id],
            [
                'is_enabled' => true,
                'recipient_type' => 'roles',
                'recipient_roles' => ['CEO', 'MarketingDirector'],
                'recipient_emails' => [],
                'user_related_field' => null,
                'include_supervisor' => false,
                'include_assigned' => false,
            ]
        );
    }

    public function down(): void
    {
        foreach (['new_meta_lead', 'meta_lead_failed'] as $key) {
            $type = EmailNotificationType::where('key', $key)->first();
            if ($type) {
                EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
                $type->delete();
            }
        }

        Schema::dropIfExists('meta_lead_events');
    }
};

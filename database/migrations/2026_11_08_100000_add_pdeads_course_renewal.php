<?php

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1654 — renovação anual do curso PDEADS (pedido da Diretora Financeira).
 *
 * A validade NÃO é uma coluna: é `pdeads_course_on` + N meses, calculada em
 * App\Support\PdeadsRenewal. Uma coluna ficava errada no dia em que alguém
 * mudasse N nas Definições Gerais; e as pessoas com o curso feito são poucas
 * centenas, ordenar em PHP chega.
 *
 * As duas colunas novas são o registo do aviso já enviado: guardam a DATA DE
 * VALIDADE a que o aviso disse respeito (não a data do curso). Assim o aviso
 * sai uma vez por pessoa e por validade, e volta a armar-se sozinho quando a
 * validade muda — uma data de curso nova OU outro número de meses nas
 * Definições Gerais — sem ninguém ter de limpar nada.
 *
 * O tipo de notificação é registado por migração e não só pelo seeder porque
 * produção já está semeada (mesmo critério do pdeads_eligible).
 */
return new class extends Migration
{
    private const SETTINGS = [
        'pdeads_course_validity_months' => [
            'value' => '12',
            'description' => 'Curso PDEADS — validade, em meses, a contar da data do curso.',
        ],
        'pdeads_renewal_warning_days' => [
            'value' => '60',
            'description' => 'Curso PDEADS — com quantos dias de antecedência a Diretora Financeira é avisada da renovação.',
        ],
    ];

    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'pdeads_renewal_warned_expiry')) {
                $table->date('pdeads_renewal_warned_expiry')->nullable();
            }
            if (!Schema::hasColumn('users', 'pdeads_expiry_notified_on')) {
                $table->date('pdeads_expiry_notified_on')->nullable();
            }
        });

        foreach (self::SETTINGS as $key => $setting) {
            DB::table('general_settings')->insertOrIgnore([
                'key' => $key,
                'value' => $setting['value'],
                'type' => 'integer',
                'description' => $setting['description'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'pdeads_renewal'],
            [
                'name' => 'Renovação do Curso PDEADS',
                'description' => 'Aviso diário (só quando há novidades): quem entrou na janela de renovação do curso PDEADS e quem ficou com o curso expirado. Cada pessoa aparece uma vez por data de validade.',
                'category' => 'policy',
                'is_active' => true,
            ]
        );

        EmailNotificationSetting::firstOrCreate(
            ['email_notification_type_id' => $type->id],
            [
                'is_enabled' => true,
                'recipient_type' => 'roles',
                'recipient_roles' => ['FinancialDirector'],
                'recipient_emails' => [],
                'user_related_field' => null,
                'include_supervisor' => false,
                'include_assigned' => false,
            ]
        );
    }

    public function down(): void
    {
        $type = EmailNotificationType::where('key', 'pdeads_renewal')->first();
        if ($type) {
            EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();
            $type->delete();
        }

        DB::table('general_settings')->whereIn('key', array_keys(self::SETTINGS))->delete();

        Schema::table('users', function (Blueprint $table) {
            foreach (['pdeads_renewal_warned_expiry', 'pdeads_expiry_notified_on'] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};

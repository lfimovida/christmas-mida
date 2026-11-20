<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-1773 (D, 19/11) — the person says they did not authorise the CC reading
 * the consultant declared in the emission wizard: when (the consent row), and
 * the internal Email Settings type that tells the declaring consultant and the
 * assigned user. The same type lives in EmailNotificationTypesSeeder (new
 * installs and tests); here for the databases that only migrate.
 */
return new class extends Migration
{
    public const TYPE = [
        'key' => 'insurance_cc_read_contested',
        'name' => 'Seguros — Pessoa Diz que Não Autorizou a Leitura do CC (Notificação ao Consultor)',
        'description' => 'Avisa o consultor que declarou a leitura automática do Cartão de Cidadão no assistente de emissão e o responsável da proposta de seguro quando a pessoa diz, na página RGPD, que não a autorizou. A cópia do CC dessa pessoa é apagada.',
        'category' => 'proposals',
    ];

    public function up(): void
    {
        Schema::table('insurance_rgpd_consents', function (Blueprint $table) {
            $table->timestamp('emission_cc_read_contested_at')->nullable()->after('emission_cc_read_by');
        });

        if (DB::table('email_notification_types')->where('key', self::TYPE['key'])->exists()) {
            return;
        }
        $typeId = DB::table('email_notification_types')->insertGetId(self::TYPE + ['is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('email_notification_settings')->insert([
            'email_notification_type_id' => $typeId,
            'is_enabled' => true,
            'recipient_type' => 'user_related',
            'recipient_roles' => null,
            'recipient_emails' => json_encode([]),
            // Proposal accessor: the consultant who declared the contested reading.
            'user_related_field' => 'emission_cc_read_declarer_id',
            'include_assigned' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $ids = DB::table('email_notification_types')->where('key', self::TYPE['key'])->pluck('id');
        DB::table('email_notification_settings')->whereIn('email_notification_type_id', $ids)->delete();
        DB::table('email_notification_types')->whereIn('id', $ids)->delete();

        Schema::table('insurance_rgpd_consents', function (Blueprint $table) {
            $table->dropColumn('emission_cc_read_contested_at');
        });
    }
};

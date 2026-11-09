<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * LF-1647: a retirada do consentimento reutiliza os tipos de email
     * «recusado» e «expirado», por isso o nome e a descrição (histórico do
     * processo, Definições de Email) passam a cobrir recusa, expiração e
     * retirada. Só toca nas linhas que ainda têm o texto por omissão antigo.
     */
    private const UPDATES = [
        'rgpd_consent_rejected' => [
            'name' => ['old' => 'Proposta Recusada (RGPD não aceite)', 'new' => 'Consentimento RGPD Recusado ou Retirado (cliente)'],
            'description' => [
                'old' => 'Email enviado ao cliente quando 7 dias passam sem aceitação do RGPD.',
                'new' => 'Email enviado ao cliente quando o consentimento RGPD é recusado, não é aceite em 7 dias ou é retirado depois de assinado.',
            ],
        ],
        'rgpd_consent_expired' => [
            'name' => ['old' => 'Consentimento RGPD Expirado', 'new' => 'Consentimento RGPD Recusado, Expirado ou Retirado (equipa)'],
            'description' => [
                'old' => 'Dispara quando o consentimento RGPD expira sem aceitação (após 7 dias sem resposta do cliente).',
                'new' => 'Dispara quando o consentimento RGPD é recusado, expira sem aceitação (após 7 dias sem resposta do cliente) ou é retirado pelo cliente.',
            ],
        ],
    ];

    public function up(): void
    {
        foreach (self::UPDATES as $key => $cols) {
            foreach ($cols as $col => $v) {
                DB::table('email_notification_types')->where('key', $key)->where($col, $v['old'])->update([$col => $v['new']]);
            }
        }
    }

    public function down(): void
    {
        foreach (self::UPDATES as $key => $cols) {
            foreach ($cols as $col => $v) {
                DB::table('email_notification_types')->where('key', $key)->where($col, $v['new'])->update([$col => $v['old']]);
            }
        }
    }
};

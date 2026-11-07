<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// LF-1647: nomes dos tipos de email reutilizados pela retirada do RGPD.
class RgpdWithdrawalLabelsTest extends TestCase
{
    use RefreshDatabase;

    private function migration()
    {
        return require base_path('database/migrations/2026_11_07_120000_rename_rgpd_refusal_expiry_withdrawal_email_types.php');
    }

    public function test_migration_renames_old_defaults_and_keeps_custom_text(): void
    {
        $now = now();
        foreach ([
            ['rgpd_consent_rejected', 'Proposta Recusada (RGPD não aceite)', 'Email enviado ao cliente quando 7 dias passam sem aceitação do RGPD.'],
            ['rgpd_consent_expired', 'Nome editado à mão', 'Dispara quando o consentimento RGPD expira sem aceitação (após 7 dias sem resposta do cliente).'],
        ] as [$key, $name, $desc]) {
            DB::table('email_notification_types')->updateOrInsert(['key' => $key], [
                'name' => $name, 'description' => $desc, 'category' => 'financing', 'is_active' => true,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $this->migration()->up();

        $rej = DB::table('email_notification_types')->where('key', 'rgpd_consent_rejected')->first();
        $exp = DB::table('email_notification_types')->where('key', 'rgpd_consent_expired')->first();
        $this->assertSame('Consentimento RGPD Recusado ou Retirado (cliente)', $rej->name);
        $this->assertStringContainsString('retirado', $rej->description);
        $this->assertSame('Nome editado à mão', $exp->name);
        $this->assertStringContainsString('retirado pelo cliente', $exp->description);
    }
}

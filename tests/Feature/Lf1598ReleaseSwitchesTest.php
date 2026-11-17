<?php

namespace Tests\Feature;

use App\Models\CreditSimulatorSetting;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\User;
use App\Services\CreditSimulatorSettings;
use Database\Seeders\EmailNotificationTypesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * LF-1598 — a versão liga o simulador público e o aviso RGPD aos bancos, mas
 * só onde ninguém gravou a definição entretanto.
 */
class Lf1598ReleaseSwitchesTest extends TestCase
{
    use RefreshDatabase;

    private function runMigration(string $file): void
    {
        (require base_path('database/migrations/'.$file))->up();
    }

    private function noticeSetting(): EmailNotificationSetting
    {
        $type = EmailNotificationType::where('key', 'rgpd_withdrawal_bank_notice')->firstOrFail();

        return EmailNotificationSetting::where('email_notification_type_id', $type->id)->firstOrFail();
    }

    private function setNotice(bool $enabled, string $createdAt, string $updatedAt): void
    {
        $type = EmailNotificationType::where('key', 'rgpd_withdrawal_bank_notice')->firstOrFail();
        DB::table('email_notification_settings')
            ->where('email_notification_type_id', $type->id)
            ->update(['is_enabled' => $enabled, 'created_at' => $createdAt, 'updated_at' => $updatedAt]);
    }

    public function test_simulator_migration_enables_only_the_untouched_row(): void
    {
        CreditSimulatorSetting::updateOrCreate(['key' => 'simulador_publico_ativo'], ['value' => false, 'updated_by' => null]);
        $this->runMigration('2026_11_05_100000_enable_public_credit_simulator.php');
        $this->assertTrue((bool) CreditSimulatorSetting::where('key', 'simulador_publico_ativo')->value('value'));
    }

    public function test_an_unrelated_save_of_the_page_does_not_block_the_migration(): void
    {
        $user = User::factory()->create();
        CreditSimulatorSetting::updateOrCreate(['key' => 'simulador_publico_ativo'], ['value' => false, 'updated_by' => null]);

        // put() grava updated_by em TODAS as chaves, mesmo as que não mudaram.
        $values = CreditSimulatorSettings::all();
        $values['rates.euribor_6m'] += 0.5;
        CreditSimulatorSettings::put($values, $user->id);
        $this->assertNotNull(CreditSimulatorSetting::where('key', 'simulador_publico_ativo')->value('updated_by'));

        $this->runMigration('2026_11_05_100000_enable_public_credit_simulator.php');

        $this->assertTrue((bool) CreditSimulatorSetting::where('key', 'simulador_publico_ativo')->value('value'));
    }

    public function test_a_deliberate_switch_off_stays_off(): void
    {
        $user = User::factory()->create();
        CreditSimulatorSetting::updateOrCreate(['key' => 'simulador_publico_ativo'], ['value' => true, 'updated_by' => null]);
        $values = CreditSimulatorSettings::all();
        $values['simulador_publico_ativo'] = false;
        CreditSimulatorSettings::put($values, $user->id);

        $this->runMigration('2026_11_05_100000_enable_public_credit_simulator.php');

        $this->assertFalse((bool) CreditSimulatorSetting::where('key', 'simulador_publico_ativo')->value('value'));
    }

    public function test_notice_is_seeded_enabled_on_a_fresh_install(): void
    {
        // A linha já existe (migração de 01/11): apaga-se para o seeder a criar.
        $type = EmailNotificationType::where('key', 'rgpd_withdrawal_bank_notice')->firstOrFail();
        EmailNotificationSetting::where('email_notification_type_id', $type->id)->delete();

        $this->seed(EmailNotificationTypesSeeder::class);

        $this->assertTrue($this->noticeSetting()->is_enabled);
    }

    public function test_notice_migration_enables_the_setting_still_in_its_seeded_state(): void
    {
        $this->seed(EmailNotificationTypesSeeder::class);
        $this->setNotice(false, '2026-11-02 10:00:00', '2026-11-02 10:00:00');

        $this->runMigration('2026_11_05_110000_enable_rgpd_withdrawal_bank_notice.php');

        $this->assertTrue($this->noticeSetting()->is_enabled);
    }

    public function test_notice_migration_keeps_a_setting_someone_saved(): void
    {
        $this->seed(EmailNotificationTypesSeeder::class);
        // A L&F gravou depois: desligou de propósito (updated_at > created_at).
        $this->setNotice(false, '2026-11-02 10:00:00', '2026-11-03 09:00:00');

        $this->runMigration('2026_11_05_110000_enable_rgpd_withdrawal_bank_notice.php');

        $this->assertFalse($this->noticeSetting()->is_enabled);
    }

    public function test_notice_migration_is_a_noop_without_the_type(): void
    {
        EmailNotificationType::where('key', 'rgpd_withdrawal_bank_notice')->delete();
        $this->runMigration('2026_11_05_110000_enable_rgpd_withdrawal_bank_notice.php');
        $this->assertTrue(true);
    }
}

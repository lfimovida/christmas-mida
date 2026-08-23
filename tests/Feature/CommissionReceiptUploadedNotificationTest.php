<?php

namespace Tests\Feature;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\User;
use App\Notifications\CommissionReceiptUploadedNotification;
use App\Services\EmailNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-242 — when a consultant inserts (uploads) a commission receipt, the Direção
 * Financeira (Liliana, role FinancialDirector) must be emailed. FinancialDirector
 * is the role that can open the email's CTA (comissoes/financeira) without a 403.
 *
 * Validates the notification type/setting shipped by the migration, that the gated
 * recipient resolves to the FinancialDirector (and only her), and — critically —
 * that the blade template actually COMPILES (Notification::fake() never renders it,
 * which is how a prior orphaned-@endif crash slipped through).
 */
class CommissionReceiptUploadedNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['FinancialDirector', 'Consultant', 'CreditManager'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    public function test_migration_seeds_an_enabled_type_targeting_the_financial_director(): void
    {
        $type = EmailNotificationType::where('key', 'commission_receipt_uploaded')->first();

        $this->assertNotNull($type, 'Notification type should be created by the migration.');
        $this->assertTrue((bool) $type->is_active);

        $setting = EmailNotificationSetting::where('email_notification_type_id', $type->id)->first();
        $this->assertNotNull($setting);
        $this->assertTrue((bool) $setting->is_enabled);
        $this->assertSame('roles', $setting->recipient_type);
        $this->assertContains('FinancialDirector', $setting->recipient_roles);
    }

    public function test_the_financial_director_is_notified_and_others_are_not(): void
    {
        Notification::fake();

        $liliana = $this->makeUser('FinancialDirector');
        $consultant = $this->makeUser('Consultant');

        EmailNotificationService::send('commission_receipt_uploaded', [
            'consultant_name' => $consultant->name,
            'month' => 7,
            'year' => 2026,
        ]);

        Notification::assertSentTo($liliana, CommissionReceiptUploadedNotification::class);
        Notification::assertNotSentTo($consultant, CommissionReceiptUploadedNotification::class);
    }

    public function test_disabling_the_setting_stops_the_email(): void
    {
        Notification::fake();

        $liliana = $this->makeUser('FinancialDirector');

        $type = EmailNotificationType::where('key', 'commission_receipt_uploaded')->first();
        EmailNotificationSetting::where('email_notification_type_id', $type->id)
            ->update(['is_enabled' => false]);

        EmailNotificationService::send('commission_receipt_uploaded', [
            'consultant_name' => 'Someone',
            'month' => 7,
            'year' => 2026,
        ]);

        Notification::assertNothingSent();
    }

    /**
     * The blade template must actually compile and render — with full data AND with
     * only the required field present (all optionals absent). Guards against the
     * orphaned-@endif / directive-glued-to-prose class of crash.
     */
    public function test_the_email_template_renders_without_throwing(): void
    {
        $liliana = $this->makeUser('FinancialDirector');

        $full = new CommissionReceiptUploadedNotification([
            'consultant_name' => 'Arlindo Teste',
            'agent_code' => '12345',
            'month' => 7,
            'year' => 2026,
            'file_name' => 'recibo.pdf',
        ]);
        $fullHtml = $full->toMail($liliana)->render();
        $this->assertStringContainsString('Arlindo Teste', $fullHtml);
        $this->assertStringContainsString('Julho 2026', $fullHtml);
        // On the gold layout, not the legacy blue palette.
        $this->assertStringContainsString('email-header.png', $fullHtml);
        $this->assertStringNotContainsString('#00A4DF', $fullHtml);

        // Minimal data: consultant name only, every optional field absent.
        $minimal = new CommissionReceiptUploadedNotification([
            'consultant_name' => 'Arlindo',
        ]);
        $minimalHtml = $minimal->toMail($liliana)->render();
        $this->assertStringContainsString('Arlindo', $minimalHtml);
    }
}

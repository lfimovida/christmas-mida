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
 * LF-242 — when a consultant inserts (uploads) a commission receipt, the Gestora
 * de Crédito (Liliana, role CreditManager) must be emailed.
 *
 * Validates the notification type/setting shipped by the migration and that the
 * gated recipient resolves to the CreditManager, and only to her.
 */
class CommissionReceiptUploadedNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CreditManager', 'Consultant', 'FinancialDirector'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    public function test_migration_seeds_an_enabled_type_targeting_the_credit_manager(): void
    {
        $type = EmailNotificationType::where('key', 'commission_receipt_uploaded')->first();

        $this->assertNotNull($type, 'Notification type should be created by the migration.');
        $this->assertTrue((bool) $type->is_active);

        $setting = EmailNotificationSetting::where('email_notification_type_id', $type->id)->first();
        $this->assertNotNull($setting);
        $this->assertTrue((bool) $setting->is_enabled);
        $this->assertSame('roles', $setting->recipient_type);
        $this->assertContains('CreditManager', $setting->recipient_roles);
    }

    public function test_the_credit_manager_is_notified_and_others_are_not(): void
    {
        Notification::fake();

        $liliana = $this->makeUser('CreditManager');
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

        $liliana = $this->makeUser('CreditManager');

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
}

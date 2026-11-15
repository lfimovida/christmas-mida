<?php

namespace Tests\Feature\Mida;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\User;
use App\Services\EmailNotificationService;
use App\Services\MidaMeet\Finance\EmailSettingsFinancialAlertDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class MidaFinancialAlertDeliveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Notification::fake();
        Http::preventStrayRequests();
        $this->withoutVite();
        foreach (['CEO', 'SuperAdmin', 'MarketingDirector', 'Consultant'] as $role) {
            Role::findOrCreate($role);
        }
    }

    private function type(): EmailNotificationType
    {
        $type = EmailNotificationType::firstOrCreate(['key' => 'mida_finance_alert'], [
            'name' => 'Mida — Alerta Financeiro', 'category' => 'system', 'is_active' => false,
        ]);
        EmailNotificationSetting::updateOrCreate(['email_notification_type_id' => $type->id], [
            'is_enabled' => true, 'recipient_type' => 'roles', 'recipient_roles' => ['CEO', 'SuperAdmin'],
            'recipient_emails' => [], 'channel' => 'email',
        ]);
        return $type->fresh('setting');
    }

    private function alert(string $hash): void
    {
        DB::table('mida_finance_alerts')->insert([
            'event_hash' => $hash, 'input_hash' => str_repeat('b', 64), 'limit_identity' => str_repeat('c', 64),
            'limit_version' => 1, 'from' => '2026-10-01T00:00:00Z', 'until' => '2026-11-01T00:00:00Z',
            'currency' => 'EUR', 'basis' => 'estimated', 'status' => 'exceeded', 'evaluation' => '{}', 'delivery' => 'disabled',
        ]);
    }

    public function test_delivery_is_held_even_when_setting_is_forced_enabled_and_is_idempotent(): void
    {
        $reader = User::factory()->create();
        $reader->assignRole('CEO');
        $this->type()->update(['is_active' => true]);
        $this->alert(str_repeat('a', 64));
        $delivery = new EmailSettingsFinancialAlertDelivery();
        $event = ['request_id' => 'request-1', 'event_hash' => str_repeat('a', 64)];

        $delivery->deliver($event);
        $delivery = new EmailSettingsFinancialAlertDelivery();
        $delivery->deliver($event);

        $this->assertDatabaseHas('mida_finance_alert_attempts', ['request_id' => 'request-1', 'status' => 'held_disabled']);
        $this->assertSame(1, \DB::table('mida_finance_alert_attempts')->where('request_id', 'request-1')->count());
        Mail::assertNothingSent();
        Notification::assertNothingSent();
        $this->assertFalse(EmailNotificationService::send('mida_finance_alert'));
        $this->assertFalse(EmailNotificationService::isEnabled('mida_finance_alert'));
        Http::assertNothingSent();
    }

    public function test_only_ceo_and_superadmin_are_retained_as_authorised_recipients(): void
    {
        $ceo = User::factory()->create(); $ceo->assignRole('CEO');
        $marketing = User::factory()->create(); $marketing->assignRole('MarketingDirector');
        $this->type()->setting->update(['recipient_roles' => ['CEO', 'MarketingDirector']]);
        $this->alert(str_repeat('d', 64));

        (new EmailSettingsFinancialAlertDelivery())->deliver(['request_id' => 'request-2', 'event_hash' => str_repeat('d', 64)]);

        $row = \DB::table('mida_finance_alert_attempts')->where('request_id', 'request-2')->first();
        $this->assertSame('held_disabled', $row->status);
        $this->assertSame([$ceo->id], json_decode($row->recipients, true));
        $this->assertNotContains($marketing->id, json_decode($row->recipients, true));
    }

    public function test_admin_cannot_enable_or_test_financial_alert_type(): void
    {
        $type = $this->type();
        $admin = User::factory()->create(); $admin->assignRole('CEO');
        $payload = ['is_enabled' => true, 'channel' => 'email', 'recipient_type' => 'roles', 'recipient_roles' => ['CEO']];

        $this->actingAs($admin)->put(route('admin.email-settings.update', $type->id), $payload)->assertSessionHasErrors('is_enabled');
        $this->actingAs($admin)->post(route('admin.email-settings.test', $type->id))->assertSessionHasErrors('is_enabled');
        $this->actingAs($admin)->post(route('admin.email-settings.test-custom', $type->id), ['email' => 'x@example.test'])->assertSessionHasErrors('is_enabled');
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_retries_require_distinct_requests_cooldown_and_never_exceed_three(): void
    {
        $this->alert($hash = str_repeat('e', 64));
        $delivery = app(\App\Services\MidaMeet\Finance\FinancialAlertDelivery::class);
        $delivery->deliver(['event_hash' => $hash, 'request_id' => 'one']);
        $delivery->deliver(['event_hash' => $hash, 'request_id' => 'too-soon']);
        $this->assertSame(1, DB::table('mida_finance_alert_attempts')->count());
        $this->travel(15)->minutes();
        $delivery->deliver(['event_hash' => $hash, 'request_id' => 'two']);
        $this->travel(15)->minutes();
        $delivery->deliver(['event_hash' => $hash, 'request_id' => 'three']);
        $this->travel(15)->minutes();
        $delivery->deliver(['event_hash' => $hash, 'request_id' => 'four']);
        $this->assertSame(3, DB::table('mida_finance_alert_attempts')->count());
        $this->assertSame('no_recipients', DB::table('mida_finance_alert_attempts')->value('status'));
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_arbitrary_addresses_and_unauthorised_roles_cannot_receive_financial_information(): void
    {
        $marketing = User::factory()->create();
        $marketing->assignRole('MarketingDirector');
        $this->type()->setting->update(['recipient_type' => 'mixed', 'recipient_roles' => ['MarketingDirector'],
            'recipient_emails' => ['external@example.test']]);
        $this->alert($hash = str_repeat('f', 64));
        (new EmailSettingsFinancialAlertDelivery)->deliver(['event_hash' => $hash]);
        $row = DB::table('mida_finance_alert_attempts')->first();
        $this->assertSame('unauthorized', $row->status);
        $this->assertSame([], json_decode($row->recipients, true));
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_same_request_can_prepare_different_events_and_unknown_events_are_rejected(): void
    {
        $this->alert($one = str_repeat('1', 64));
        $this->alert($two = str_repeat('2', 64));
        $delivery = new EmailSettingsFinancialAlertDelivery;
        $delivery->deliver(['event_hash' => $one, 'request_id' => 'same']);
        $delivery->deliver(['event_hash' => $two, 'request_id' => 'same']);
        $this->assertSame(2, DB::table('mida_finance_alert_attempts')->count());
        try {
            $delivery->deliver(['event_hash' => str_repeat('3', 64), 'request_id' => 'unknown']);
            $this->fail('Unknown alert accepted');
        } catch (\InvalidArgumentException) {
            $this->assertSame(2, DB::table('mida_finance_alert_attempts')->count());
        }
    }

    /**
     * LF-100548: para sobreviver a uma ligação nova a tentativa tem de ficar
     * mesmo gravada, fora da transacção do RefreshDatabase. Antes fazia-se
     * DB::commit() a meio, o que gravava também tudo o que o setUp() tinha
     * criado — os quatro cargos, CEO antes de Consultant — e, como o teste
     * reabria uma transacção no fim, o Laravel não dava pela base suja nem
     * corria o migrate:fresh. Os testes seguintes herdavam os cargos com ids
     * por ordem errada (NationalCoordinatorRoleChangeTest, «o Consultor vem
     * primeiro»). Agora desfaz-se primeiro o que o setUp() criou (este teste
     * não precisa dos cargos: sem papéis configurados não há destinatários,
     * e isso fica afirmado), grava-se só o alerta e a tentativa, e o finally
     * apaga-os mesmo que uma asserção falhe.
     */
    public function test_attempts_survive_a_new_database_connection_without_duplicates(): void
    {
        DB::rollBack();
        $this->assertSame(0, DB::transactionLevel());
        try {
            $this->alert($hash = str_repeat('4', 64));
            $event = ['event_hash' => $hash, 'request_id' => 'restart'];
            (new EmailSettingsFinancialAlertDelivery)->deliver($event);
            $first = DB::table('mida_finance_alert_attempts')->value('id');
            DB::disconnect();
            (new EmailSettingsFinancialAlertDelivery)->deliver($event);
            $this->assertSame(1, DB::table('mida_finance_alert_attempts')->count());
            // A que ficou é a primeira: sem isto, uma tentativa perdida na
            // ligação velha e refeita na nova também daria uma só linha.
            $this->assertSame($first, DB::table('mida_finance_alert_attempts')->value('id'));
            $this->assertSame('no_recipients', DB::table('mida_finance_alert_attempts')->value('status'));
        } finally {
            DB::table('mida_finance_alert_attempts')->delete();
            DB::table('mida_finance_alerts')->delete();
            DB::beginTransaction();
        }
    }

    public function test_bulk_updates_with_financial_type_fail_atomically_but_other_types_can_be_saved(): void
    {
        $financial = $this->type();
        $other = EmailNotificationType::create(['key' => 'synthetic_bulk', 'name' => 'Synthetic', 'category' => 'system', 'is_active' => true]);
        $setting = EmailNotificationSetting::create(['email_notification_type_id' => $other->id, 'is_enabled' => false, 'recipient_type' => 'roles']);
        $admin = User::factory()->create(['email_verified_at' => now()]);
        $admin->assignRole('CEO');
        $payload = ['is_enabled' => true, 'channel' => 'email', 'recipient_type' => 'roles', 'recipient_roles' => ['CEO']];
        $this->actingAs($admin)->postJson(route('admin.email-settings.bulk-update'), ['settings' => [
            ['id' => $other->id, ...$payload], ['id' => $financial->id, ...$payload],
        ]])->assertUnprocessable()->assertJsonValidationErrors('settings.1.is_enabled');
        $this->assertFalse($setting->fresh()->is_enabled);
        $this->post(route('admin.email-settings.bulk-update'), ['settings' => [['id' => $other->id, ...$payload]]])->assertRedirect();
        $this->assertTrue($setting->fresh()->is_enabled);
    }

    public function test_prepared_notification_renders_only_financial_fields_and_has_no_delivery_channels(): void
    {
        $reader = User::factory()->create();
        $notification = new \App\Notifications\MidaFinanceAlertNotification([
            'status' => 'reached', 'basis' => 'invoiced', 'currency' => 'EUR', 'amount' => '0', 'threshold' => '0',
            'from' => '2026-10-01', 'until' => '2026-11-01', 'incomplete' => true,
            'minutes' => 'PRIVATE CONTENT', 'bot_id' => 'PRIVATE ID', 'title' => 'PRIVATE TITLE',
        ]);
        $this->assertSame([], $notification->via($reader));
        $this->assertFalse($notification->shouldSend($reader, 'mail'));
        $mail = $notification->toMail($reader);
        $html = view($mail->view, $mail->viewData)->render();
        $this->assertStringContainsString('Limite atingido', $html);
        $this->assertStringContainsString('Faturado', $html);
        $this->assertStringContainsString('0 / 0 EUR', $html);
        $this->assertStringNotContainsString('PRIVATE', $html);
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }
}

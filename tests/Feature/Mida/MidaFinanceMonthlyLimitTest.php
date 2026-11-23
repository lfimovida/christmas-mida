<?php

namespace Tests\Feature\Mida;

use App\Models\EmailNotificationSetting;
use App\Models\User;
use App\Services\MidaMeet\Finance\FinancialReconciliation;
use App\Services\MidaMeet\Finance\FinancialSummary;
use App\Services\MidaMeet\Finance\MonthlyLimitSettings;
use App\Services\MidaMeet\Finance\QuoteEngine;
use App\Services\MidaMeet\Finance\Tariff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** LF-1922: monthly limit and alert recipients set on /mida/financeiro; delivery stays off. */
final class MidaFinanceMonthlyLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        foreach (['CEO', 'SuperAdmin', 'Consultant', 'CreditManager'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        Carbon::setTestNow('2026-11-23 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    /** Synthetic month summary with a known estimated cost in USD (characters × 0.01). */
    private function month(string $month, string $chars): array
    {
        $quote = (new QuoteEngine)->quote([['provider' => 'fixture', 'service' => 'tts', 'model' => 'synthetic', 'unit' => 'character',
            'currency' => 'USD', 'quantity' => $chars, 'at' => $month.'-13']],
            [new Tariff('fixture', 'tts', 'synthetic', 'character', 'USD', '0.01', provenance: 'synthetic-fixture')]);
        $quote['incomplete'] = false;
        $quote['unknown'] = [];
        $from = Tariff::date($month.'-01');

        return (new FinancialSummary)->aggregate(['from' => $from->format('Y-m-d\TH:i:s\Z'), 'until' => $from->modify('+1 month')->format('Y-m-d\TH:i:s\Z'), ...$quote]);
    }

    private function setting(): EmailNotificationSetting
    {
        return EmailNotificationSetting::whereHas('notificationType', fn ($q) => $q->where('key', 'mida_finance_alert'))->firstOrFail();
    }

    public function test_ceo_saves_the_limit_and_recipient_roles_without_turning_delivery_on(): void
    {
        $ceo = $this->user('CEO');
        $this->actingAs($ceo)->post(route('mida-meetings.finance-limit'), ['threshold' => '50', 'basis' => 'estimated', 'roles' => ['CEO']])
            ->assertSessionHasNoErrors()->assertRedirect();

        $record = DB::table('mida_finance_records')->where('kind', 'limit')->sole();
        $this->assertSame('2026-11-01T00:00:00Z', $record->from);
        $this->assertSame(MonthlyLimitSettings::OPEN_UNTIL, $record->until);
        $this->assertSame('USD', $record->currency);
        $this->assertSame(['basis' => 'estimated', 'reference' => 'user:'.$ceo->id, 'threshold' => '50.00'], json_decode($record->payload, true));
        $this->assertSame('roles', $this->setting()->recipient_type);
        $this->assertSame(['CEO'], $this->setting()->recipient_roles);
        $this->assertFalse($this->setting()->is_enabled);

        $this->get(route('mida-meetings.finance'))->assertInertia(fn (Assert $page) => $page
            ->where('finance.limit_settings.current.threshold', '50.00')
            ->where('finance.limit_settings.roles', ['CEO'])
            ->where('finance.limit_settings.delivery', 'disabled')
            ->where('finance.limit_settings.history.0.by', $ceo->name)
            ->where('finance.reconciliation.limits.0.source', 'screen'));
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_a_limit_stays_in_force_until_changed_and_earlier_months_keep_theirs(): void
    {
        $ceo = $this->user('CEO');
        Carbon::setTestNow('2026-10-05 09:00:00');
        app(MonthlyLimitSettings::class)->save($ceo, '20.00', 'estimated', []);
        Carbon::setTestNow('2026-12-02 09:00:00');
        app(MonthlyLimitSettings::class)->save($ceo, '40.00', 'estimated', []);

        $finance = new FinancialReconciliation;
        $threshold = fn (string $month) => array_column($finance->preview($this->month($month, '100'))['result']['limits'], 'threshold');
        $this->assertSame([], $threshold('2026-09'));
        $this->assertSame(['20.00'], $threshold('2026-10'));
        $this->assertSame(['20.00'], $threshold('2026-11'));
        $this->assertSame(['40.00'], $threshold('2026-12'));
        $this->assertSame(['40.00'], $threshold('2027-01'));
    }

    public function test_saving_twice_in_a_month_keeps_both_versions_in_the_history(): void
    {
        $ceo = $this->user('CEO');
        $super = $this->user('SuperAdmin');
        app(MonthlyLimitSettings::class)->save($ceo, '50.00', 'estimated', ['CEO']);
        app(MonthlyLimitSettings::class)->save($super, '60.00', 'invoiced', ['CEO', 'SuperAdmin']);

        $this->assertSame([1, 2], DB::table('mida_finance_records')->where('kind', 'limit')->orderBy('version')->pluck('version')->map(fn ($v) => (int) $v)->all());
        $state = app(MonthlyLimitSettings::class)->state();
        $this->assertSame(['from' => '2026-11-01T00:00:00Z', 'threshold' => '60.00', 'basis' => 'invoiced'], $state['current']);
        $this->assertSame([$super->name, $ceo->name], array_column($state['history'], 'by'));
        $this->assertSame(['CEO', 'SuperAdmin'], $state['roles']);
        $limits = (new FinancialReconciliation)->preview($this->month('2026-11', '100'))['result']['limits'];
        $this->assertCount(1, $limits);
        $this->assertSame('invoiced', $limits[0]['basis']);
    }

    public function test_80_percent_is_near_and_each_month_gets_its_own_alert(): void
    {
        app(MonthlyLimitSettings::class)->save($this->user('CEO'), '10.00', 'estimated', ['CEO']);
        $finance = new FinancialReconciliation;

        $this->assertSame('below', $finance->preview($this->month('2026-11', '700'))['result']['limits'][0]['status']);
        $november = $finance->reconcile($this->month('2026-11', '800'));
        $this->assertSame('near', $november['limits'][0]['status']);
        $this->assertSame('exceeded', $finance->reconcile($this->month('2026-11', '1100'))['limits'][0]['status']);
        Carbon::setTestNow('2026-12-10 09:00:00');
        $this->assertSame('near', $finance->reconcile($this->month('2026-12', '900'))['limits'][0]['status']);

        $alerts = DB::table('mida_finance_alerts')->orderBy('id')->get(['from', 'status', 'delivery']);
        $this->assertSame(['2026-11-01T00:00:00Z|near', '2026-11-01T00:00:00Z|exceeded', '2026-12-01T00:00:00Z|near'],
            $alerts->map(fn ($a) => $a->from.'|'.$a->status)->all());
        $this->assertSame(['disabled'], $alerts->pluck('delivery')->unique()->values()->all());
        // The month's history lists both of its alerts, newest first.
        $this->assertSame(['exceeded', 'near'], array_column($finance->history('2026-11-01T00:00:00Z', '2026-12-01T00:00:00Z')['alerts'], 'status'));
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_only_ceo_and_superadmin_can_save_and_input_is_validated(): void
    {
        foreach (['Consultant', 'CreditManager'] as $role) {
            $this->actingAs($this->user($role))->post(route('mida-meetings.finance-limit'), ['threshold' => '50', 'basis' => 'estimated', 'roles' => []])
                ->assertForbidden();
        }
        $this->actingAs($this->user('SuperAdmin'));
        foreach ([['threshold' => '0'], ['threshold' => '-5'], ['threshold' => 'abc'], ['basis' => 'other'], ['roles' => ['Consultant']]] as $bad) {
            $this->post(route('mida-meetings.finance-limit'), [...['threshold' => '50', 'basis' => 'estimated', 'roles' => []], ...$bad])
                ->assertSessionHasErrors(array_keys($bad) === ['roles'] ? ['roles.0'] : array_keys($bad));
        }
        $this->assertSame(0, DB::table('mida_finance_records')->count());
        $this->assertSame([], $this->setting()->recipient_roles);
    }

    public function test_specific_emails_already_set_in_email_settings_are_kept(): void
    {
        $this->setting()->update(['recipient_type' => 'emails', 'recipient_emails' => ['financeiro@invalid.example']]);
        $this->actingAs($this->user('CEO'))->post(route('mida-meetings.finance-limit'), ['threshold' => '50', 'basis' => 'estimated', 'roles' => ['SuperAdmin']])
            ->assertSessionHasNoErrors();

        $setting = $this->setting()->fresh();
        $this->assertSame('mixed', $setting->recipient_type);
        $this->assertSame(['financeiro@invalid.example'], $setting->recipient_emails);
        $this->assertSame(['SuperAdmin'], $setting->recipient_roles);
        $this->assertFalse($setting->is_enabled);
        $this->assertSame(['SuperAdmin'], app(MonthlyLimitSettings::class)->state()['roles']);
    }

    public function test_the_route_declares_the_policy_guard_the_controller_calls(): void
    {
        $this->assertContains('authz:update', app('router')->getRoutes()->getByName('mida-meetings.finance-limit')->gatherMiddleware());
    }

    public function test_finance_state_does_not_leak_record_identities(): void
    {
        $this->actingAs($this->user('CEO'))->post(route('mida-meetings.finance-limit'), ['threshold' => '50', 'basis' => 'estimated', 'roles' => []]);
        $content = $this->getJson(route('mida-meetings.finance-state'))->assertOk()->getContent();
        foreach (['external_id', 'identity_hash', 'payload_hash', 'standing-', 'user:'] as $private) {
            $this->assertStringNotContainsString($private, $content);
        }
    }
}

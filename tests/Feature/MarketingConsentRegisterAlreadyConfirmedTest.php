<?php

namespace Tests\Feature;

use App\Models\MarketingConsent;
use App\Models\ProposalRgpdConsent;
use App\Models\User;
use App\Services\ProcessErasureService;
use App\Notifications\MarketingConsentConfirmationNotification;
use Database\Seeders\EmailNotificationTypesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1648 — um novo pedido de marketing de um email que já confirmou não pede
 * outra confirmação e lê-se «Confirmado» no registo (separador, filtros e CSV);
 * um email nunca confirmado continua pendente e recebe o seu email.
 */
class MarketingConsentRegisterAlreadyConfirmedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['mail.default' => 'array']);
        $this->seed(EmailNotificationTypesSeeder::class);

        foreach ([
            'CEO', 'SuperAdmin', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator',
            'OperationsDirector', 'NationalCoordinator', 'FinancialDirector',
            'AdministrativeCoordinator', 'MarketingDirector', 'AcademyDirector',
            'CreditManager', 'CreditTeamManager', 'NorthCoordinator', 'SouthCoordinator',
            'Trainer', 'Trainee', 'RealEstateManager', 'RealEstateAgent', 'Inactive',
        ] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    private function ceo(): User
    {
        $u = User::factory()->create();
        $u->assignRole('CEO');

        return $u;
    }

    /** Linha já confirmada, sem eventos (não é isso que se testa). */
    private function confirmed(string $email, $at): MarketingConsent
    {
        return MarketingConsent::createQuietly([
            'email' => $email, 'source' => MarketingConsent::SOURCE_CREDIT_PROCESS, 'consented' => true,
            'consented_at' => $at, 'confirmed_at' => $at, 'consent_text' => MarketingConsent::CONSENT_TEXT,
        ]);
    }

    /** As linhas do separador (props Inertia), com o filtro de estado opcional. */
    private function rows(User $user, ?string $state): array
    {
        $rows = [];
        $this->actingAs($user)
            ->get(route('leads.consents', $state ? ['state' => $state] : []))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$rows) {
                $page->where('consents.data', function ($data) use (&$rows) {
                    $rows = json_decode(json_encode($data), true);

                    return true;
                });
            });

        return $rows;
    }

    private function request(string $email): MarketingConsent
    {
        return MarketingConsent::record(MarketingConsent::SOURCE_CONTACT, $email, true);
    }

    public function test_new_request_for_a_confirmed_email_sends_no_confirmation_but_keeps_the_row(): void
    {
        Notification::fake();
        $this->confirmed('ja@example.test', now()->subDays(10));

        $row = $this->request('ja@example.test');

        Notification::assertSentOnDemandTimes(MarketingConsentConfirmationNotification::class, 0);
        $this->assertNotNull($row);
        $this->assertNull($row->fresh()->confirmation_sent_at);
        $this->assertNull($row->fresh()->confirmed_at, 'nunca se carimba um clique que não houve');
        $this->assertSame(2, MarketingConsent::where('email', 'ja@example.test')->count());
    }

    public function test_never_confirmed_email_stays_pending_and_gets_its_email(): void
    {
        Notification::fake();
        $row = $this->request('nunca@example.test');

        Notification::assertSentOnDemandTimes(MarketingConsentConfirmationNotification::class, 1);
        $this->assertNotNull($row->fresh()->confirmation_sent_at);
        $this->assertSame('pending', $row->fresh()->leadCentreState());
    }

    public function test_register_filters_and_export_read_the_new_request_as_confirmed(): void
    {
        $ceo = $this->ceo();
        $when = now()->subDays(10)->startOfSecond();
        $this->confirmed('ja@example.test', $when);
        $this->request('ja@example.test');
        $this->request('nunca@example.test');

        $emailsFor = fn (?string $state) => $this->rows($ceo, $state);

        $all = collect($emailsFor(null));
        $new = $all->first(fn ($r) => $r['email'] === 'ja@example.test' && $r['confirmed_at'] === null);
        $this->assertSame('confirmed', $new['state']);
        $this->assertSame('Confirmado', $new['state_label']);
        $this->assertStringContainsString($when->format('d/m/Y'), $new['state_hint']);
        $this->assertNull($new['confirmed_at']);

        $pending = collect($emailsFor('pending'))->pluck('email')->all();
        $this->assertSame(['nunca@example.test'], $pending);

        $confirmed = collect($emailsFor('confirmed'));
        $this->assertCount(2, $confirmed->where('email', 'ja@example.test'));
        $this->assertCount(0, $confirmed->where('email', 'nunca@example.test'));

        $csv = $this->actingAs($ceo)->get(route('leads.consents.export', ['state' => 'pending']))->streamedContent();
        $this->assertStringContainsString('nunca@example.test', $csv);
        $this->assertStringNotContainsString('ja@example.test', $csv);

        $csv = $this->actingAs($ceo)->get(route('leads.consents.export', ['state' => 'confirmed']))->streamedContent();
        $this->assertSame(2, substr_count($csv, 'ja@example.test'));
        $this->assertStringNotContainsString('Pendente', $csv);
    }

    public function test_a_withdrawn_address_does_not_inherit_confirmed(): void
    {
        $ceo = $this->ceo();
        $row = $this->confirmed('saiu@example.test', now()->subDays(10));
        MarketingConsent::withdrawAll('saiu@example.test');
        $this->request('saiu@example.test');

        $pending = $this->rows($ceo, 'pending');
        $this->assertSame(['saiu@example.test'], collect($pending)->pluck('email')->all());
    }

    public function test_register_csv_fills_the_confirming_date_for_the_inherited_row(): void
    {
        $when = now()->subDays(10)->startOfSecond();
        $this->confirmed('ja@example.test', $when);
        $this->request('ja@example.test');

        $csv = $this->actingAs($this->ceo())->get(route('leads.consents.export', ['state' => 'confirmed']))->streamedContent();

        $this->assertSame(3, substr_count($csv, $when->format('Y-m-d H:i:s')));
    }

    public function test_admin_page_stats_filters_and_csv_read_the_new_request_as_active(): void
    {
        $ceo = $this->ceo();
        $when = now()->subDays(10)->startOfSecond();
        $this->confirmed('ja@example.test', $when);
        $this->request('ja@example.test');
        $this->request('nunca@example.test');

        $props = [];
        $page = function (array $q) use ($ceo, &$props) {
            $this->actingAs($ceo)->get(route('admin.marketing-consents.index', $q))
                ->assertInertia(function (AssertableInertia $p) use (&$props) {
                    $p->where('stats', function ($stats) use (&$props) {
                        $props['stats'] = json_decode(json_encode($stats), true);

                        return true;
                    })->where('consents.data', function ($d) use (&$props) {
                        $props['rows'] = json_decode(json_encode($d), true);

                        return true;
                    });
                });
        };

        $page([]);
        $this->assertSame(1, $props['stats']['pending']);
        $new = collect($props['rows'])->first(fn ($r) => $r['email'] === 'ja@example.test' && $r['consented_at'] !== null && $r['status'] === 'active' && $r['confirmed_earlier']);
        $this->assertNotNull($new);
        $this->assertSame($when->format('d/m/Y H:i'), $new['confirmed_at']);

        $page(['status' => 'pending']);
        $this->assertSame(['nunca@example.test'], collect($props['rows'])->pluck('email')->all());
        $page(['status' => 'active']);
        $this->assertCount(2, $props['rows']);

        $csv = $this->actingAs($ceo)->get(route('admin.marketing-consents.export', ['status' => 'pending']))->streamedContent();
        $this->assertStringNotContainsString('ja@example.test', $csv);
        $csv = $this->actingAs($ceo)->get(route('admin.marketing-consents.export'))->streamedContent();
        $this->assertSame(3, substr_count($csv, $when->format('Y-m-d H:i:s')));
    }

    public function test_send_confirmation_email_skips_an_already_confirmed_address(): void
    {
        Notification::fake();
        $this->confirmed('ja@example.test', now()->subDays(10));
        $row = MarketingConsent::createQuietly([
            'email' => 'ja@example.test', 'source' => MarketingConsent::SOURCE_CONTACT, 'consented' => true,
            'consented_at' => now(), 'consent_text' => MarketingConsent::CONSENT_TEXT, 'token' => 'tok-direct',
        ]);

        $row->sendConfirmationEmail();

        Notification::assertSentOnDemandTimes(MarketingConsentConfirmationNotification::class, 0);
    }

    public function test_erasing_the_confirming_credit_process_row_sends_the_held_confirmation(): void
    {
        Notification::fake();
        $credit = MarketingConsent::createQuietly([
            'email' => 'ja@example.test', 'source' => MarketingConsent::SOURCE_CREDIT_PROCESS, 'consented' => true,
            'consented_at' => now()->subDays(90), 'confirmed_at' => now()->subDays(90),
            'consent_text' => MarketingConsent::CONSENT_TEXT,
            'consentable_type' => (new ProposalRgpdConsent)->getMorphClass(), 'consentable_id' => 4242,
        ]);
        $held = $this->request('ja@example.test');
        Notification::assertSentOnDemandTimes(MarketingConsentConfirmationNotification::class, 0);

        // O pedido tem mais de 30 dias: o prazo conta desde o envio, não desde o pedido.
        $held->forceFill(['consented_at' => now()->subDays(60)])->saveQuietly();

        ProcessErasureService::deleteRowsFor(['rows' => [], 'consent_ids' => [4242]]);

        $this->assertNull(MarketingConsent::find($credit->id));
        Notification::assertSentOnDemandTimes(MarketingConsentConfirmationNotification::class, 1);
        $held = $held->fresh();
        $this->assertNotNull($held->confirmation_sent_at);
        $this->assertFalse($held->confirmTokenExpired());
        $this->assertTrue($held->confirm());
    }

    public function test_a_rolled_back_erasure_sends_no_held_confirmation(): void
    {
        Notification::fake();
        MarketingConsent::createQuietly([
            'email' => 'ja@example.test', 'source' => MarketingConsent::SOURCE_CREDIT_PROCESS, 'consented' => true,
            'consented_at' => now()->subDays(5), 'confirmed_at' => now()->subDays(5),
            'consent_text' => MarketingConsent::CONSENT_TEXT,
            'consentable_type' => (new ProposalRgpdConsent)->getMorphClass(), 'consentable_id' => 4242,
        ]);
        $held = $this->request('ja@example.test');

        \Illuminate\Support\Facades\DB::beginTransaction();
        ProcessErasureService::deleteRowsFor(['rows' => [], 'consent_ids' => [4242]]);
        Notification::assertNothingSent();
        \Illuminate\Support\Facades\DB::rollBack();

        Notification::assertNothingSent();
        $this->assertNull($held->fresh()->confirmation_sent_at);
        $this->assertSame(2, MarketingConsent::count());

        // E com commit, sai uma só vez.
        \Illuminate\Support\Facades\DB::beginTransaction();
        ProcessErasureService::deleteRowsFor(['rows' => [], 'consent_ids' => [4242]]);
        Notification::assertNothingSent();
        \Illuminate\Support\Facades\DB::commit();
        Notification::assertSentOnDemandTimes(MarketingConsentConfirmationNotification::class, 1);
    }
}

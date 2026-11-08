<?php

namespace Tests\Feature;

use App\Models\MarketingConsent;
use App\Models\User;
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
}

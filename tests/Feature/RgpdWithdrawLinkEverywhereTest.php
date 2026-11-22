<?php

namespace Tests\Feature;

use App\Models\MarketingConsent;
use App\Models\RealEstateProcess;
use App\Models\RealEstateRgpdConsent;
use App\Models\User;
use App\Notifications\RealEstateOwnerReminderNotification;
use App\Notifications\RealEstateRgpdConsentConfirmedNotification;
use App\Notifications\RealEstateRgpdSignedNotification;
use App\Services\EmailNotificationService;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-252 — «o cliente deve ter acesso inequívoco à retirada do consentimento
 * em todos os emails»: o link de retirada vai na cópia do CLIENTE de cada
 * email de cliente (e nunca nas cópias internas), e o proprietário do
 * imobiliário passa a poder retirar depois de assinar.
 */
class RgpdWithdrawLinkEverywhereTest extends TestCase
{
    use MakesRealEstateProcesses;
    use RefreshDatabase;

    private User $consultant;

    private RealEstateProcess $process;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        Notification::fake();

        $this->consultant = $this->userWithRole('Consultant', $this->userWithRole('TeamDirector'));
        $this->process = $this->makeProcess($this->consultant);
    }

    public function test_the_owners_emails_carry_his_withdrawal_link_and_staff_copies_do_not(): void
    {
        $consent = $this->signedConsent();
        $url = route('public.real-estate-rgpd.show', ['token' => $consent->token]);

        Notification::assertSentOnDemand(RealEstateRgpdConsentConfirmedNotification::class, function ($n) use ($url) {
            return ($n->logData()['rgpd_withdraw_url'] ?? null) === $url;
        });

        // Um tipo que também vai à equipa: só a cópia do proprietário leva o link.
        \App\Models\EmailNotificationSetting::whereHas('notificationType', fn ($q) => $q->where('key', 'real_estate_owner_reminder'))
            ->sole()->forceFill(['recipient_type' => 'mixed', 'recipient_emails' => ['copia@lf-teste.pt']])->save();
        EmailNotificationService::send('real_estate_owner_reminder', ['kind' => 'rgpd', 'process_number' => $this->process->number], $this->process, 'maria.proprietaria@example.test');

        $seen = [];
        Notification::assertSentOnDemand(RealEstateOwnerReminderNotification::class, function ($n, $channels, AnonymousNotifiable $to) use (&$seen) {
            $seen[$to->routes['mail']] = $n->logData()['rgpd_withdraw_url'] ?? null;

            return true;
        });
        $this->assertSame($url, $seen['maria.proprietaria@example.test'] ?? null);
        $this->assertArrayHasKey('copia@lf-teste.pt', $seen, 'a cópia interna saiu');
        $this->assertNull($seen['copia@lf-teste.pt'], 'a cópia interna não leva o link do cliente');

        // E o link aparece no corpo do email.
        $html = (string) (new RealEstateOwnerReminderNotification(['kind' => 'rgpd', 'rgpd_withdraw_url' => $url], $this->process))
            ->toMail(new AnonymousNotifiable)->render();
        $this->assertStringContainsString($url, $html);
        $this->assertStringContainsString('retirar o teu consentimento RGPD', $html);
    }

    public function test_the_owner_can_withdraw_after_signing_with_his_nif_once(): void
    {
        $consent = $this->signedConsent();
        $this->confirmRgpdWithdrawalWithNif();
        $marketing = MarketingConsent::create([
            'email' => 'maria.proprietaria@example.test', 'source' => MarketingConsent::SOURCE_CONTACT,
            'consented' => true, 'consented_at' => now()->subDay(), 'confirmed_at' => now()->subDay(),
            'consent_text' => MarketingConsent::CONSENT_TEXT,
        ]);

        $this->get(route('public.real-estate-rgpd.show', ['token' => $consent->token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('state', 'accepted'));

        // NIF errado: nada.
        $this->from(route('public.real-estate-rgpd.show', ['token' => $consent->token]))
            ->post(route('public.real-estate-rgpd.withdraw', ['token' => $consent->token]), ['nif' => '999999999'])
            ->assertSessionHasErrors(['nif' => 'NIF não confere com o titular deste consentimento.']);
        $this->assertSame(0, DB::table('rgpd_withdrawal_requests')->count());

        // NIF certo, duas vezes: um registo, um aviso ao consultor.
        foreach ([1, 2] as $_) {
            $this->post(route('public.real-estate-rgpd.withdraw', ['token' => $consent->token]), ['nif' => '123 456 789'])
                ->assertRedirect(route('public.real-estate-rgpd.show', ['token' => $consent->token]));
        }

        $row = DB::table('rgpd_withdrawal_requests')->sole();
        $this->assertSame(RgpdConsentWithdrawalService::PARTIAL_KIND_REAL_ESTATE, $row->kind);
        $this->assertSame($this->process->id, (int) $row->real_estate_process_id);
        $this->assertNotNull($marketing->fresh()->withdrawn_at);
        Notification::assertSentToTimes($this->consultant, RealEstateRgpdSignedNotification::class, 2); // assinatura + retirada
        Notification::assertSentTo($this->consultant, RealEstateRgpdSignedNotification::class, fn ($n) => ! empty($n->logData()['withdrawn']));

        // Nada apagado: a eliminação é da equipa (sem regra ainda, LF-100135).
        $this->assertSame('123456789', $consent->fresh()->client_nif);
        $this->assertNull($consent->fresh()->rejected_at);

        $this->get(route('public.real-estate-rgpd.show', ['token' => $consent->token]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('state', 'withdrawn')->where('withdrawnAt', fn ($v) => $v !== null));
    }

    public function test_an_unsigned_or_unknown_link_cannot_withdraw(): void
    {
        $this->actingAs($this->consultant)->post(route('real-estate.process.send-rgpd', ['id' => $this->process->id]));
        $pending = RealEstateRgpdConsent::sole();
        auth()->logout();

        $this->post(route('public.real-estate-rgpd.withdraw', ['token' => $pending->token]), ['nif' => '123456789'])->assertNotFound();
        $this->post(route('public.real-estate-rgpd.withdraw', ['token' => str_repeat('x', 64)]), ['nif' => '123456789'])->assertNotFound();
        $this->assertSame(0, DB::table('rgpd_withdrawal_requests')->count());
    }

    private function signedConsent(): RealEstateRgpdConsent
    {
        $this->actingAs($this->consultant)->post(route('real-estate.process.send-rgpd', ['id' => $this->process->id]));
        $consent = RealEstateRgpdConsent::sole();
        auth()->logout();

        $this->post(route('public.real-estate-rgpd.accept', ['token' => $consent->token]), [
            'name' => 'Maria Proprietária',
            'email' => 'maria.proprietaria@example.test',
            'nif' => '123456789',
            'phone' => '912345678',
            'terms_accepted' => 'on',
        ])->assertRedirect();

        return $consent->fresh();
    }
}

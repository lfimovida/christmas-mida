<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\Funding;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\RealEstateProcess;
use App\Models\RealEstateRgpdConsent;
use App\Models\User;
use App\Notifications\RgpdWithdrawalCodeNotification;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-100642 — a página RGPD mostrava o NIF que também era a prova para retirar
 * o consentimento. Agora o NIF só vai completo enquanto se assina, e a retirada
 * confirma-se com um código de uso único enviado ao titular. Sem o tipo de email
 * ligado, sem endereço válido ou com o envio falhado, volta a ser o NIF: a
 * retirada é um direito e nunca fica impossível.
 */
class RgpdWithdrawalCodeTest extends TestCase
{
    use MakesRealEstateProcesses;
    use RefreshDatabase;

    private const NIF = '245678913';

    protected function setUp(): void
    {
        parent::setUp();
        // O crédito lê o sector 2 à letra; o seeder a seguir encontra estes.
        \App\Models\BusinessSector::forceCreate(['id' => 1, 'name' => 'Seguros', 'slug' => 'insurances']);
        \App\Models\BusinessSector::forceCreate(['id' => 2, 'name' => 'Financiamentos', 'slug' => 'fundings']);
        $this->seedRealEstateWorld();
        Role::findOrCreate('CreditManager', 'web');
        Notification::fake();
    }

    // -- NIF na página ------------------------------------------------------

    public function test_the_signed_page_only_carries_a_masked_nif(): void
    {
        [, $consent] = $this->creditProcess();

        $response = $this->get(route('public.rgpd.show', $consent->token));

        $this->assertStringNotContainsString(self::NIF, $response->getContent());
        $response->assertInertia(fn (Assert $page) => $page
            ->where('state', 'accepted')
            ->where('clientData.nif', '******913')
            ->where('withdrawalConfirmation.method', 'code')
            ->where('withdrawalConfirmation.codeSent', false)
            ->where('withdrawalConfirmation.emailHint', 'jo***@teste.pt'));
    }

    public function test_the_pending_page_keeps_the_full_nif_for_the_signing_form(): void
    {
        [, $consent] = $this->creditProcess(signed: false);

        $this->get(route('public.rgpd.show', $consent->token))->assertInertia(fn (Assert $page) => $page
            ->where('state', 'pending')
            ->where('clientData.nif', self::NIF)
            ->where('withdrawalConfirmation', null));
    }

    public function test_a_refused_or_funded_page_carries_no_client_data(): void
    {
        [, $refused] = $this->creditProcess(number: '9402');
        $refused->forceFill(['rejected_at' => now()])->save();
        [, $funded] = $this->creditProcess(number: '9403', funded: true);

        foreach ([[$refused, 'expired'], [$funded, 'withdrawal_blocked']] as [$consent, $state]) {
            $response = $this->get(route('public.rgpd.show', $consent->token));
            $this->assertStringNotContainsString(self::NIF, $response->getContent());
            $response->assertInertia(fn (Assert $page) => $page
                ->where('state', $state)
                ->where('clientData', null)
                ->where('clientName', null));
        }
    }

    public function test_the_real_estate_receipt_only_carries_a_masked_nif(): void
    {
        $consent = $this->realEstateConsent();

        $response = $this->get(route('public.real-estate-rgpd.show', ['token' => $consent->token]));

        $this->assertStringNotContainsString('123456789', $response->getContent());
        $response->assertInertia(fn (Assert $page) => $page
            ->where('state', 'accepted')
            ->where('clientData.nif', '******789')
            ->where('withdrawalConfirmation.method', 'code'));
    }

    // -- crédito: o código ---------------------------------------------------

    public function test_the_nif_alone_no_longer_withdraws_a_credit_process(): void
    {
        [$proposal, $consent] = $this->creditProcess();

        $this->from('/x')->post(route('public.rgpd.reject', $consent->token), ['nif' => self::NIF])
            ->assertSessionHasErrors(['code' => 'Indique o código de confirmação.']);

        $this->assertNull($consent->fresh()->rejected_at);
        $this->assertSame('Simulação banco', $proposal->fresh()->stage);
    }

    public function test_the_code_goes_only_to_the_holder_and_confirms_the_withdrawal_once(): void
    {
        [$proposal, $consent] = $this->creditProcess();

        $code = $this->requestCreditCode($consent);
        Notification::assertSentOnDemand(RgpdWithdrawalCodeNotification::class, function ($n, $channels, AnonymousNotifiable $to) {
            return $to->routes['mail'] === 'joana@teste.pt'
                && ! array_key_exists('rgpd_withdraw_url', $n->logData())
                && $n->logRelatedModel() === null;
        });
        $this->get(route('public.rgpd.show', $consent->token))->assertInertia(fn (Assert $page) => $page
            ->where('withdrawalConfirmation.codeSent', true));

        $wrong = $code === '000000' ? '000001' : '000000';
        $this->from('/x')->post(route('public.rgpd.reject', $consent->token), ['code' => $wrong])
            ->assertSessionHasErrors(['code' => 'O código não está correto. Verifique o email e tente novamente.']);
        $this->assertNull($consent->fresh()->rejected_at);

        $this->post(route('public.rgpd.reject', $consent->token), ['code' => $code])
            ->assertRedirect(route('public.rgpd.show', $consent->token));
        $this->assertNotNull($consent->fresh()->rejected_at);
        $this->assertSame('Recusado RGPD', $proposal->fresh()->stage);
    }

    public function test_the_code_is_used_only_once(): void
    {
        [, $consent] = $this->creditProcess(funded: true);
        $code = $this->requestCreditCode($consent);
        $key = 'rgpd-withdrawal-code:ProposalRgpdConsent:'.$consent->id.':'.hash('sha256', 'joana@teste.pt');
        $this->assertTrue(cache()->has($key));
        $this->assertStringNotContainsString($code, (string) cache()->get($key), 'na cache só o HMAC');

        $this->post(route('public.rgpd.reject', $consent->token), ['code' => $code])->assertRedirect();
        $this->assertSame(1, DB::table('rgpd_withdrawal_requests')->count());
        $this->assertFalse(cache()->has($key));
    }

    public function test_a_funded_process_confirms_the_partial_withdrawal_with_the_code(): void
    {
        [$proposal, $consent] = $this->creditProcess(funded: true);

        $this->post(route('public.rgpd.reject', $consent->token), ['code' => $this->requestCreditCode($consent)])->assertRedirect();

        $this->assertNull($consent->fresh()->rejected_at);
        $this->assertSame('Escriturado', $proposal->fresh()->stage);
        $this->get(route('public.rgpd.show', $consent->token))->assertInertia(fn (Assert $page) => $page
            ->where('state', 'withdrawal_partial')
            ->where('withdrawalConfirmation', null));
        $this->post(route('public.rgpd.withdrawal-code', $consent->token))->assertNotFound();
    }

    public function test_too_many_wrong_codes_kill_the_code(): void
    {
        [, $consent] = $this->creditProcess();
        $code = $this->requestCreditCode($consent);
        $wrong = $code === '000000' ? '000001' : '000000';

        foreach (range(1, 4) as $_) {
            $this->from('/x')->post(route('public.rgpd.reject', $consent->token), ['code' => $wrong])
                ->assertSessionHasErrors(['code' => 'O código não está correto. Verifique o email e tente novamente.']);
        }
        $this->from('/x')->post(route('public.rgpd.reject', $consent->token), ['code' => $wrong])
            ->assertSessionHasErrors(['code' => 'Excedeu o número de tentativas. Peça um novo código.']);

        $this->from('/x')->post(route('public.rgpd.reject', $consent->token), ['code' => $code])
            ->assertSessionHasErrors(['code' => 'O código expirou ou já foi utilizado. Peça um novo código.']);
        $this->assertNull($consent->fresh()->rejected_at);
    }

    public function test_a_second_request_within_the_minute_sends_nothing(): void
    {
        [, $consent] = $this->creditProcess();
        $this->requestCreditCode($consent);

        $this->from('/x')->post(route('public.rgpd.withdrawal-code', $consent->token))
            ->assertSessionHasErrors('code');

        Notification::assertSentOnDemandTimes(RgpdWithdrawalCodeNotification::class, 1);
    }

    public function test_a_corrected_address_gets_the_code_and_kills_the_one_sent_to_the_old_address(): void
    {
        [, $consent, $holder] = $this->creditProcess();
        $old = $this->requestCreditCode($consent);

        $holder->forceFill(['email' => 'joana.nova@teste.pt'])->save();

        $this->from('/x')->post(route('public.rgpd.reject', $consent->token), ['code' => $old])
            ->assertSessionHasErrors(['code' => 'O código expirou ou já foi utilizado. Peça um novo código.']);
        $this->assertNull($consent->fresh()->rejected_at);

        $this->travel(2)->minutes();
        $this->post(route('public.rgpd.withdrawal-code', $consent->token))->assertRedirect();
        Notification::assertSentOnDemand(RgpdWithdrawalCodeNotification::class, fn ($n, $channels, AnonymousNotifiable $to) => $to->routes['mail'] === 'joana.nova@teste.pt');
    }

    // -- a retirada nunca fica impossível ------------------------------------

    public function test_with_the_email_type_off_the_withdrawal_falls_back_to_the_nif(): void
    {
        [$proposal, $consent] = $this->creditProcess();
        $this->switchCodeEmail(false);

        $this->get(route('public.rgpd.show', $consent->token))->assertInertia(fn (Assert $page) => $page
            ->where('withdrawalConfirmation.method', 'nif')
            ->where('withdrawalConfirmation.sendFailed', false)
            ->where('withdrawalConfirmation.emailHint', null));

        $this->post(route('public.rgpd.withdrawal-code', $consent->token))->assertRedirect();
        Notification::assertSentOnDemandTimes(RgpdWithdrawalCodeNotification::class, 0);

        $this->from('/x')->post(route('public.rgpd.reject', $consent->token), ['nif' => '999999999'])
            ->assertSessionHasErrors(['nif' => 'NIF não confere com o titular deste consentimento.']);

        $this->post(route('public.rgpd.reject', $consent->token), ['nif' => self::NIF])->assertRedirect();
        $this->assertSame('Recusado RGPD', $proposal->fresh()->stage);
    }

    public function test_a_holder_without_a_usable_address_confirms_with_the_nif(): void
    {
        [$proposal, $consent, $holder] = $this->creditProcess();
        $holder->forceFill(['email' => 'sem email'])->save();

        $this->get(route('public.rgpd.show', $consent->token))->assertInertia(fn (Assert $page) => $page
            ->where('withdrawalConfirmation.method', 'nif'));

        $this->post(route('public.rgpd.reject', $consent->token), ['nif' => self::NIF])->assertRedirect();
        $this->assertSame('Recusado RGPD', $proposal->fresh()->stage);
    }

    public function test_a_failed_send_tells_the_client_and_falls_back_to_the_nif(): void
    {
        [$proposal, $consent] = $this->creditProcess();
        $this->app->instance(Dispatcher::class, new class implements Dispatcher
        {
            public function send($notifiables, $notification): void
            {
                throw new \RuntimeException('relay em baixo');
            }

            public function sendNow($notifiables, $notification, ?array $channels = null): void
            {
                throw new \RuntimeException('relay em baixo');
            }
        });

        $this->post(route('public.rgpd.withdrawal-code', $consent->token))
            ->assertRedirect(route('public.rgpd.show', $consent->token));

        $this->get(route('public.rgpd.show', $consent->token))->assertInertia(fn (Assert $page) => $page
            ->where('withdrawalConfirmation.method', 'nif')
            ->where('withdrawalConfirmation.sendFailed', true));

        $this->post(route('public.rgpd.reject', $consent->token), ['nif' => self::NIF])->assertRedirect();
        $this->assertSame('Recusado RGPD', $proposal->fresh()->stage);
    }

    public function test_an_already_withdrawn_co_holder_is_told_so_without_a_code(): void
    {
        [, $consent] = $this->creditProcess();
        $consent->forceFill(['client_name' => 'Removido', 'client_email' => 'removido@invalid.example', 'client_nif' => null])->save();

        $this->from('/x')->post(route('public.rgpd.reject', $consent->token))
            ->assertSessionHasErrors('rgpd_withdraw');
    }

    // -- imobiliário ----------------------------------------------------------

    public function test_the_owner_withdraws_with_the_code_and_the_nif_alone_does_nothing(): void
    {
        $consent = $this->realEstateConsent();
        $token = ['token' => $consent->token];

        $this->from('/x')->post(route('public.real-estate-rgpd.withdraw', $token), ['nif' => '123456789'])
            ->assertSessionHasErrors(['code' => 'Indique o código de confirmação.']);
        $this->assertSame(0, DB::table('rgpd_withdrawal_requests')->count());

        $this->post(route('public.real-estate-rgpd.withdrawal-code', $token))->assertRedirect();
        $code = $this->sentCode();
        $this->post(route('public.real-estate-rgpd.withdraw', $token), ['code' => $code])
            ->assertRedirect(route('public.real-estate-rgpd.show', $token));
        $this->assertSame(1, DB::table('rgpd_withdrawal_requests')->count());

        // Repetir não faz nada, com ou sem código.
        $this->post(route('public.real-estate-rgpd.withdraw', $token))
            ->assertRedirect(route('public.real-estate-rgpd.show', $token));
        $this->assertSame(1, DB::table('rgpd_withdrawal_requests')->count());
        $this->post(route('public.real-estate-rgpd.withdrawal-code', $token))->assertNotFound();
    }

    public function test_with_the_email_type_off_the_owner_withdraws_with_the_nif(): void
    {
        $consent = $this->realEstateConsent();
        $this->switchCodeEmail(false);

        $this->post(route('public.real-estate-rgpd.withdraw', ['token' => $consent->token]), ['nif' => '123 456 789'])->assertRedirect();

        $this->assertSame(1, DB::table('rgpd_withdrawal_requests')->count());
    }

    public function test_the_code_for_the_owner_uses_the_current_owner_address(): void
    {
        $consent = $this->realEstateConsent();
        RealEstateProcess::whereKey($consent->real_estate_process_id)->update(['owner_email' => 'maria.nova@example.test']);

        $this->post(route('public.real-estate-rgpd.withdrawal-code', ['token' => $consent->token]))->assertRedirect();

        Notification::assertSentOnDemand(RgpdWithdrawalCodeNotification::class, fn ($n, $channels, AnonymousNotifiable $to) => $to->routes['mail'] === 'maria.nova@example.test');
    }

    // -- Definições de Email ----------------------------------------------------

    public function test_the_type_is_on_client_facing_and_takes_no_copies(): void
    {
        $type = EmailNotificationType::where('key', 'rgpd_withdrawal_code')->sole();

        $this->assertTrue((bool) $type->setting->is_enabled);
        $this->assertTrue($type->isClientFacing());
        $this->assertFalse($type->allowsCopies());
        $this->assertTrue($type->setting->includesFormEmail());
    }

    public function test_the_email_shows_the_code_and_no_link_to_the_page(): void
    {
        [$proposal] = $this->creditProcess();

        $html = (string) (new RgpdWithdrawalCodeNotification(['client_name' => 'Joana', 'code' => '042137', 'ttl_minutes' => 15], $proposal))
            ->toMail(new AnonymousNotifiable)->render();

        $this->assertStringContainsString('042137', $html);
        $this->assertStringContainsString('válido durante 15 minutos', $html);
        $this->assertStringNotContainsString('/publico/rgpd/', $html);
    }

    // -- apoio ------------------------------------------------------------------

    private function requestCreditCode(ProposalRgpdConsent $consent): string
    {
        $this->post(route('public.rgpd.withdrawal-code', $consent->token))
            ->assertRedirect(route('public.rgpd.show', $consent->token));

        return $this->sentCode();
    }

    private function sentCode(): string
    {
        $code = null;
        Notification::assertSentOnDemand(RgpdWithdrawalCodeNotification::class, function ($n) use (&$code) {
            $code = $n->logData()['code'];

            return true;
        });
        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $code);

        return $code;
    }

    private function switchCodeEmail(bool $on): void
    {
        EmailNotificationSetting::whereHas('notificationType', fn ($q) => $q->where('key', 'rgpd_withdrawal_code'))
            ->update(['is_enabled' => $on]);
    }

    /** @return array{0: Proposal, 1: ProposalRgpdConsent, 2: AccountHolder} */
    private function creditProcess(bool $signed = true, bool $funded = false, string $number = '9401'): array
    {
        $sector = \App\Models\BusinessSector::where('slug', 'fundings')->value('id');
        foreach ([['funding-pending-validation', 'Pendente de Validação'], ['funding-rgpd-rejected', 'Recusado RGPD']] as [$slug, $name]) {
            if (! ProposalStatus::where('slug', $slug)->exists()) {
                (new ProposalStatus())->forceFill(['slug' => $slug, 'name' => $name, 'business_sector_id' => $sector])->save();
            }
        }
        $creator = User::factory()->create();
        $creator->assignRole('CreditManager');
        $proposal = Proposal::create([
            'business_sector_id' => $sector,
            'proposal_status_id' => ProposalStatus::where('slug', 'funding-pending-validation')->value('id'),
            'creator_id' => $creator->id,
            'stage' => $funded ? 'Escriturado' : 'Simulação banco',
            'priority' => 'media',
            'number' => $number,
        ]);
        $details = FundingProposal::create(['proposal_id' => $proposal->id, 'financing_type' => 'Crédito Pessoal', 'requested_capital' => 100000]);

        $holder = new AccountHolder();
        $holder->forceFill([
            'funding_proposal_id' => $details->id,
            'name' => 'Joana Martins',
            'email' => 'joana@teste.pt',
            'phone_number' => '912 345 678',
            'first_holder' => true,
        ])->save();

        $consent = new ProposalRgpdConsent();
        $consent->forceFill([
            'proposal_id' => $proposal->id,
            'account_holder_id' => $holder->id,
            'consultant_id' => $creator->id,
            'client_name' => 'Joana Martins',
            'client_email' => 'joana@teste.pt',
            'client_nif' => self::NIF,
            'token' => bin2hex(random_bytes(32)),
            'sent_at' => now()->subDays(3),
            'signed_at' => $signed ? now()->subDays(2) : null,
        ])->save();

        if ($funded) {
            Funding::create(['number' => 'F-'.$number, 'deed_date' => now()->subDay()->toDateString(), 'deed_amount' => 100000, 'proposal_id' => $proposal->id]);
        }

        return [$proposal->fresh(), $consent->fresh(), $holder->fresh()];
    }

    private function realEstateConsent(): RealEstateRgpdConsent
    {
        $consultant = $this->userWithRole('Consultant', $this->userWithRole('TeamDirector'));
        $process = $this->makeProcess($consultant);

        $this->actingAs($consultant)->post(route('real-estate.process.send-rgpd', ['id' => $process->id]));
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

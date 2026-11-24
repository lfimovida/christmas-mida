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
use App\Services\RgpdWithdrawalCode;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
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
        // LF-1731: assinado e depois recusado é uma retirada (`withdrawn`); a
        // recusa antes de assinar continua em `expired`. Os dois sem dados.
        [, $withdrawn] = $this->creditProcess(number: '9402');
        $withdrawn->forceFill(['rejected_at' => now()])->save();
        [, $refused] = $this->creditProcess(signed: false, number: '9404');
        $refused->forceFill(['rejected_at' => now()])->save();
        [, $funded] = $this->creditProcess(number: '9403', funded: true);

        foreach ([[$withdrawn, 'withdrawn'], [$refused, 'expired'], [$funded, 'withdrawal_blocked']] as [$consent, $state]) {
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

    // -- LF-100646 × LF-100642: o token do link chega aos dois caminhos -------

    /**
     * Juntar os dois PRs deixava `$expectedToken` (LF-100646) dentro de
     * withdrawConfirmed() (LF-100642) sem o receber: variável indefinida, 500
     * em toda a retirada. E uma correção de email que rodasse o token a meio do
     * pedido tem de travar a retirada pelo código como trava a do NIF.
     */
    public function test_the_code_withdrawal_goes_through_after_both_changes(): void
    {
        [$proposal, $consent] = $this->creditProcess();
        $code = $this->requestCreditCode($consent);

        $this->post(route('public.rgpd.reject', $consent->token), ['code' => $code])
            ->assertRedirect(route('public.rgpd.show', $consent->token));

        $this->assertNotNull($consent->fresh()->rejected_at);
        $this->assertSame('Recusado RGPD', $proposal->fresh()->stage);
    }

    public function test_the_nif_withdrawal_goes_through_after_both_changes(): void
    {
        $this->switchCodeEmail(false);
        [$proposal, $consent] = $this->creditProcess();

        $this->post(route('public.rgpd.reject', $consent->token), ['nif' => self::NIF])
            ->assertRedirect(route('public.rgpd.show', $consent->token));

        $this->assertNotNull($consent->fresh()->rejected_at);
        $this->assertSame('Recusado RGPD', $proposal->fresh()->stage);
    }

    /** @return array<string, array{bool}> */
    public static function fundedOrNot(): array
    {
        return ['full withdrawal' => [false], 'partial (funded)' => [true]];
    }

    #[DataProvider('fundedOrNot')]
    public function test_a_rotated_token_stops_the_confirmed_withdrawal(bool $funded): void
    {
        [$proposal, $consent] = $this->creditProcess(funded: $funded);

        try {
            \App\Services\RgpdConsentWithdrawalService::withdrawConfirmed($consent, \Illuminate\Http\Request::create('/', 'POST'), 'token-antes-da-correcao');
            $this->fail('A stale link token must not withdraw.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
        }

        $this->assertNull($consent->fresh()->rejected_at);
        $this->assertSame(0, DB::table('rgpd_withdrawal_erasures')->where('proposal_id', $proposal->id)->count());
        $this->assertSame(0, DB::table('rgpd_withdrawal_requests')->where('consent_id', $consent->id)->count());
    }

    #[DataProvider('fundedOrNot')]
    public function test_a_rotated_token_stops_the_nif_withdrawal(bool $funded): void
    {
        [$proposal, $consent] = $this->creditProcess(funded: $funded);

        try {
            \App\Services\RgpdConsentWithdrawalService::withdraw($consent, self::NIF, \Illuminate\Http\Request::create('/', 'POST'), 'token-antes-da-correcao');
            $this->fail('A stale link token must not withdraw.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
        }

        $this->assertNull($consent->fresh()->rejected_at);
        $this->assertSame(0, DB::table('rgpd_withdrawal_requests')->where('consent_id', $consent->id)->count());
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
        $this->assertStringNotContainsString($code, json_encode(cache()->get($key)), 'na cache só cifrado');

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

    public function test_a_failed_send_is_a_clean_refusal_and_never_opens_the_nif(): void
    {
        [$proposal, $consent] = $this->creditProcess();
        $this->app->instance(Dispatcher::class, new class implements Dispatcher
        {
            public function send($notifiables, $notification): void
            {
                throw new \App\Mail\Transport\MailServerUnavailable('disjuntor armado');
            }

            public function sendNow($notifiables, $notification, ?array $channels = null): void
            {
                throw new \App\Mail\Transport\MailServerUnavailable('disjuntor armado');
            }
        });

        $this->from('/x')->post(route('public.rgpd.withdrawal-code', $consent->token))
            ->assertSessionHasErrors(['code' => 'Não foi possível enviar o código neste momento. Tente novamente mais tarde. Se precisar de ajuda, escreva para financiamento@lfimovida.pt.']);

        $this->get(route('public.rgpd.show', $consent->token))->assertInertia(fn (Assert $page) => $page
            ->where('withdrawalConfirmation.method', 'code'));

        $this->from('/x')->post(route('public.rgpd.reject', $consent->token), ['nif' => self::NIF])
            ->assertSessionHasErrors(['code' => 'Indique o código de confirmação.']);
        $this->assertSame('Simulação banco', $proposal->fresh()->stage);
    }

    public function test_a_resend_sends_the_same_live_code_so_a_third_party_cannot_invalidate_it(): void
    {
        [$proposal, $consent] = $this->creditProcess();
        $first = $this->requestCreditCode($consent);

        $this->travel(2)->minutes();
        $this->post(route('public.rgpd.withdrawal-code', $consent->token))->assertRedirect();
        $codes = [];
        Notification::assertSentOnDemand(RgpdWithdrawalCodeNotification::class, function ($n) use (&$codes) {
            $codes[] = $n->logData()['code'];

            return true;
        });
        $this->assertSame([$first, $first], $codes);

        $this->post(route('public.rgpd.reject', $consent->token), ['code' => $first])->assertRedirect();
        $this->assertSame('Recusado RGPD', $proposal->fresh()->stage);
    }

    public function test_attempts_are_counted_before_comparing_so_a_burst_gets_at_most_five_guesses(): void
    {
        [, $consent] = $this->creditProcess();
        $code = $this->requestCreditCode($consent);
        $key = 'rgpd-withdrawal-code:ProposalRgpdConsent:'.$consent->id.':'.hash('sha256', 'joana@teste.pt');

        // Cinco pedidos em paralelo já contaram a sua tentativa e ainda não
        // compararam: o sexto, mesmo com o código certo, não chega a comparar.
        cache()->put($key.':attempts', RgpdWithdrawalCode::MAX_ATTEMPTS, now()->addMinutes(15));

        $this->assertSame('Excedeu o número de tentativas. Peça um novo código.', RgpdWithdrawalCode::verify($consent, 'joana@teste.pt', $code, ''));
        $this->assertSame('O código expirou ou já foi utilizado. Peça um novo código.', RgpdWithdrawalCode::verify($consent, 'joana@teste.pt', $code, ''));
    }

    public function test_two_requests_with_the_right_code_confirm_only_once(): void
    {
        [, $consent] = $this->creditProcess();
        $code = $this->requestCreditCode($consent);
        $key = 'rgpd-withdrawal-code:ProposalRgpdConsent:'.$consent->id.':'.hash('sha256', 'joana@teste.pt');
        $live = cache()->get($key);

        // O primeiro gastou o código entre a leitura e a escrita do segundo:
        // o segundo vê o código ainda na cache, mas a marca de uso já existe.
        cache()->add($key.':used:'.hash('sha256', $live['code']), 1, now()->addMinutes(15));

        $this->assertSame('O código expirou ou já foi utilizado. Peça um novo código.', RgpdWithdrawalCode::verify($consent, 'joana@teste.pt', $code, ''));
    }

    public function test_the_daily_caps_refuse_with_the_team_contact_and_never_the_nif(): void
    {
        [$proposal, $consent] = $this->creditProcess();

        foreach (range(1, RgpdWithdrawalCode::MAX_SENDS_PER_DAY) as $i) {
            $this->travel(13)->minutes();
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.'.$i])->post(route('public.rgpd.withdrawal-code', $consent->token))
                ->assertSessionHasNoErrors();
        }
        $this->travel(13)->minutes();
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.1'])->from('/x')->post(route('public.rgpd.withdrawal-code', $consent->token))
            ->assertSessionHasErrors(['code' => 'Atingiu o limite diário de códigos de confirmação. Para concluir a retirada, contacte a equipa. Se precisar de ajuda, escreva para financiamento@lfimovida.pt.']);

        foreach (range(1, RgpdWithdrawalCode::MAX_GUESSES_PER_DAY) as $_) {
            RgpdWithdrawalCode::verify($consent, 'joana@teste.pt', 'x', '');
        }
        $this->from('/x')->post(route('public.rgpd.reject', $consent->token), ['code' => '123456'])
            ->assertSessionHasErrors(['code' => 'Atingiu o limite diário de tentativas. Para concluir a retirada, contacte a equipa. Se precisar de ajuda, escreva para financiamento@lfimovida.pt.']);

        $this->get(route('public.rgpd.show', $consent->token))->assertInertia(fn (Assert $page) => $page
            ->where('withdrawalConfirmation.method', 'code'));
        $this->from('/x')->post(route('public.rgpd.reject', $consent->token), ['nif' => self::NIF])->assertSessionHasErrors('code');
        $this->assertSame('Simulação banco', $proposal->fresh()->stage);
    }

    public function test_one_address_cannot_send_codes_without_limit(): void
    {
        foreach (range(1, RgpdWithdrawalCode::MAX_SENDS_PER_IP_HOUR) as $i) {
            [, $consent] = $this->creditProcess(number: (string) (9500 + $i));
            $this->travel(61)->seconds();
            $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])->post(route('public.rgpd.withdrawal-code', $consent->token))->assertSessionHasNoErrors();
        }
        [, $consent] = $this->creditProcess(number: '9600');

        $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])->from('/x')->post(route('public.rgpd.withdrawal-code', $consent->token))
            ->assertSessionHasErrors(['code' => 'Foram pedidos demasiados códigos a partir desta ligação. Tente novamente mais tarde. Se precisar de ajuda, escreva para financiamento@lfimovida.pt.']);
    }

    public function test_the_code_email_is_sent_now_and_never_queued(): void
    {
        [, $consent] = $this->creditProcess();
        Notification::fake();
        \Illuminate\Support\Facades\Queue::fake();

        $this->requestCreditCode($consent);

        \Illuminate\Support\Facades\Queue::assertNothingPushed();
    }

    public function test_the_real_estate_confirmation_email_masks_the_nif(): void
    {
        $consent = $this->realEstateConsent();

        Notification::assertSentOnDemand(\App\Notifications\RealEstateRgpdConsentConfirmedNotification::class, function ($n) {
            $html = (string) $n->toMail(new AnonymousNotifiable)->render();

            return str_contains($html, '******789') && ! str_contains($html, '123456789');
        });
    }

    public function test_an_already_withdrawn_co_holder_is_told_so_without_a_code(): void
    {
        [, $consent] = $this->creditProcess();
        $consent->forceFill(['client_name' => 'Removido', 'client_email' => 'removido@invalid.example', 'client_nif' => null])->save();

        $this->from('/x')->post(route('public.rgpd.reject', $consent->token))
            ->assertSessionHasErrors('rgpd_withdraw');
    }

    /**
     * Revisão F1: num processo financiado com um apagamento pendente, a retirada
     * já registada não pede confirmação — e por isso também não pode registar
     * nada (a retirada parcial cortava marketing, WhatsApp e escrevia histórico).
     */
    public function test_a_funded_process_with_a_pending_erasure_records_nothing_without_confirmation(): void
    {
        [$proposal, $consent, $holder] = $this->creditProcess(funded: true);
        $holder->forceFill(['whatsapp_opt_in' => true])->save();
        DB::table('rgpd_withdrawal_erasures')->insert([
            'proposal_id' => $proposal->id, 'consent_id' => $consent->id, 'mida_plan' => '[]',
            'attempts' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $history = DB::table('proposal_status_histories')->where('proposal_id', $proposal->id)->count();

        foreach ([[], ['code' => '123456'], ['nif' => self::NIF]] as $payload) {
            $this->post(route('public.rgpd.reject', $consent->token), $payload)
                ->assertRedirect(route('public.rgpd.show', $consent->token));
        }

        $this->assertSame(0, DB::table('rgpd_withdrawal_requests')->count());
        $this->assertTrue((bool) $holder->fresh()->whatsapp_opt_in);
        $this->assertSame($history, DB::table('proposal_status_histories')->where('proposal_id', $proposal->id)->count());
        $this->assertNull($consent->fresh()->rejected_at);
        $this->assertSame(1, DB::table('rgpd_withdrawal_erasures')->count(), 'o apagamento pendente fica como estava');
    }

    /** Revisão F2: um código novo que não saiu não chegou a ninguém. */
    public function test_a_failed_send_does_not_tell_the_client_a_code_was_sent(): void
    {
        [$proposal, $consent] = $this->creditProcess();
        $this->failCodeEmails();

        $this->from('/x')->post(route('public.rgpd.withdrawal-code', $consent->token))
            ->assertSessionHasErrors(['code' => 'Não foi possível enviar o código neste momento. Tente novamente mais tarde. Se precisar de ajuda, escreva para financiamento@lfimovida.pt.']);

        $this->get(route('public.rgpd.show', $consent->token))->assertInertia(fn (Assert $page) => $page
            ->where('withdrawalConfirmation.method', 'code')
            ->where('withdrawalConfirmation.codeSent', false)
            ->where('withdrawalConfirmation.expiresInMinutes', null));
        $key = 'rgpd-withdrawal-code:ProposalRgpdConsent:'.$consent->id.':'.hash('sha256', 'joana@teste.pt');
        $this->assertFalse(cache()->has($key), 'o código que não saiu não fica guardado');

        // Nem o NIF nem um palpite retiram; o limite de um minuto continua.
        $this->from('/x')->post(route('public.rgpd.reject', $consent->token), ['nif' => self::NIF])
            ->assertSessionHasErrors(['code' => 'Indique o código de confirmação.']);
        $this->from('/x')->post(route('public.rgpd.reject', $consent->token), ['code' => '123456'])
            ->assertSessionHasErrors(['code' => 'O código expirou ou já foi utilizado. Peça um novo código.']);
        $this->from('/x')->post(route('public.rgpd.withdrawal-code', $consent->token))
            ->assertSessionHasErrors(['code' => 'Já enviámos um código há instantes. Aguarde um minuto antes de pedir outro.']);

        // Com o envio de volta, um código novo sai e retira.
        $this->app->forgetInstance(Dispatcher::class);
        $this->app->alias(\Illuminate\Notifications\ChannelManager::class, Dispatcher::class);
        Notification::fake();
        $this->travel(61)->seconds();
        $code = $this->requestCreditCode($consent);
        $this->post(route('public.rgpd.reject', $consent->token), ['code' => $code])
            ->assertRedirect(route('public.rgpd.show', $consent->token));
        $this->assertSame('Recusado RGPD', $proposal->fresh()->stage);
    }

    /** Revisão F2: o reenvio falhado de um código já entregue não o mata. */
    public function test_a_failed_resend_keeps_the_code_already_delivered(): void
    {
        [$proposal, $consent] = $this->creditProcess();
        $code = $this->requestCreditCode($consent);
        $this->travel(61)->seconds();
        $this->failCodeEmails();

        $this->from('/x')->post(route('public.rgpd.withdrawal-code', $consent->token))
            ->assertSessionHasErrors('code');
        $this->get(route('public.rgpd.show', $consent->token))->assertInertia(fn (Assert $page) => $page
            ->where('withdrawalConfirmation.codeSent', true));

        $this->post(route('public.rgpd.reject', $consent->token), ['code' => $code])
            ->assertRedirect(route('public.rgpd.show', $consent->token));
        $this->assertSame('Recusado RGPD', $proposal->fresh()->stage);
    }

    private function failCodeEmails(): void
    {
        $this->app->instance(Dispatcher::class, new class implements Dispatcher
        {
            public function send($notifiables, $notification): void
            {
                throw new \App\Mail\Transport\MailServerUnavailable('disjuntor armado');
            }

            public function sendNow($notifiables, $notification, ?array $channels = null): void
            {
                throw new \App\Mail\Transport\MailServerUnavailable('disjuntor armado');
            }
        });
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

<?php

namespace Tests\Feature\Auth;

use App\Http\Controllers\StaffController;
use App\Models\AcademyCandidate;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\User;
use App\Notifications\EmailVerificationNotification;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100154 — o middleware `verified` passou a valer: o User implementa
 * MustVerifyEmail. Aqui mede-se que:
 *  - um utilizador por verificar é mandado para /verificar-email, e um
 *    verificado passa;
 *  - a migração marca como verificadas as contas que já existiam (sem ela o
 *    deploy trancava quase toda a gente: 405 de 416 no DEV);
 *  - as contas criadas pela casa (equipa, Academia, User::create) nascem
 *    verificadas;
 *  - o email de verificação obedece ao interruptor das Definições de Email e
 *    nunca sai pelo VerifyEmail do Laravel;
 *  - mudar o próprio email guarda o endereço novo em pending_email até ao
 *    clique: a conta nunca fica trancada, nem quando o SMTP falha;
 *  - enquanto o email não pode sair, a verificação não é exigida; o CEO ou o
 *    SuperAdmin marcam-na à mão; /tickets fica aberto para pedir ajuda.
 */
class EmailVerificationEnforcementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Notification::fake();
    }

    private function setting(): EmailNotificationSetting
    {
        $type = EmailNotificationType::where('key', EmailVerificationNotification::TYPE)->firstOrFail();

        return EmailNotificationSetting::where('email_notification_type_id', $type->id)->firstOrFail();
    }

    private function turnGateOff(): void
    {
        $this->setting()->update(['is_enabled' => false]);
    }

    // ── O middleware ───────────────────────────────────────────────────

    public function test_user_model_implements_must_verify_email(): void
    {
        $this->assertInstanceOf(MustVerifyEmail::class, new User);
    }

    public function test_unverified_user_is_redirected_by_verified_routes(): void
    {
        $user = User::factory()->unverified()->create();

        foreach (['homepage', 'leads.index'] as $name) {
            $this->actingAs($user)->get(route($name))
                ->assertRedirect(route('verification.notice'));
        }
    }

    public function test_verified_user_passes_verified_routes(): void
    {
        $user = User::factory()->create();

        foreach (['homepage', 'leads.index'] as $name) {
            $response = $this->actingAs($user)->get(route($name));
            $this->assertNotSame(
                route('verification.notice'),
                $response->headers->get('Location'),
                "{$name}: um utilizador verificado não pode ser mandado para a verificação"
            );
        }

        $this->actingAs($user)->get(route('homepage'))->assertOk();
    }

    public function test_unverified_user_can_still_reach_profile_and_notice(): void
    {
        // Quem escreveu mal o email novo tem de o poder corrigir.
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->get(route('profile.edit'))->assertOk();
        $this->actingAs($user)->get(route('verification.notice'))->assertOk();
    }

    // ── A migração ─────────────────────────────────────────────────────

    public function test_migration_marks_existing_users_verified(): void
    {
        $verifiedAt = now()->subYear()->startOfSecond();
        $old = User::factory()->unverified()->create();
        $alreadyVerified = User::factory()->create(['email_verified_at' => $verifiedAt]);
        $this->assertNull($old->fresh()->email_verified_at);

        $migration = require database_path('migrations/2026_10_31_100100_mark_existing_users_email_verified.php');
        $migration->up();

        $this->assertTrue($old->fresh()->hasVerifiedEmail());
        $this->assertSame(0, DB::table('users')->whereNull('email_verified_at')->count());
        // Quem já estava verificado mantém a data.
        $this->assertTrue($verifiedAt->equalTo($alreadyVerified->fresh()->email_verified_at));
    }

    // ── Contas criadas pela casa nascem verificadas ─────────────────────

    public function test_user_create_without_the_column_is_pre_verified(): void
    {
        $user = User::create([
            'name' => 'Criado Pela Casa',
            'email' => 'criado-pela-casa@invalid.example',
            'password' => 'irrelevante-LF-100154',
        ]);

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_explicit_null_keeps_the_account_unverified(): void
    {
        // O caminho de um futuro auto-registo: tem de pedir null explicitamente.
        $user = User::create([
            'name' => 'Auto Registo',
            'email' => 'auto-registo@invalid.example',
            'password' => 'irrelevante-LF-100154',
            'email_verified_at' => null,
        ]);

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_staff_created_by_ceo_is_pre_verified_and_gets_no_verification_email(): void
    {
        foreach (array_keys(StaffController::ROLE_RANKS) as $role) {
            Role::findOrCreate($role, 'web');
        }
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');
        $email = 'criado-pelo-ceo-lf100154@invalid.example';

        $this->actingAs($ceo)->post(route('staff.store'), [
            'name' => 'Registo Teste LF-100154',
            'email' => $email,
            'role' => (string) Role::where('name', 'Consultant')->value('id'),
            'birth_date' => '1990-01-01',
            'iban' => 'PT50000201231234567890154',
            'taxpayer_number' => '123456789',
            'phone_number' => '912345678',
            'register_date' => now()->toDateString(),
        ])->assertSessionHasNoErrors()->assertRedirect(route('staff'));

        $created = User::where('email', $email)->firstOrFail();
        $this->assertTrue($created->hasVerifiedEmail());
        // O StaffController dispara Registered: com a conta já verificada o
        // listener do Laravel não manda nada.
        Notification::assertNotSentTo($created, EmailVerificationNotification::class);
        Notification::assertNotSentTo($created, VerifyEmail::class);
    }

    public function test_trainee_registered_by_academy_is_pre_verified(): void
    {
        Role::findOrCreate('Trainee', 'web');
        $hr = User::factory()->create();
        $this->actingAs($hr);

        $candidate = AcademyCandidate::create([
            'nome_completo' => 'Formando Teste LF-100154',
            'email' => 'formando-lf100154@invalid.example',
            'contacto' => '+351912345679',
            'status' => 'pending',
            'recruitment_stage' => 'novo',
        ]);
        $candidate->register();

        $user = User::where('email', 'formando-lf100154@invalid.example')->firstOrFail();
        $this->assertTrue($user->hasVerifiedEmail());
    }

    // ── O email passa pelas Definições de Email ────────────────────────

    private function assertLinkSentTo(string $address): void
    {
        Notification::assertSentOnDemand(
            EmailVerificationNotification::class,
            fn ($notification, $channels, $notifiable) => ($notifiable->routes['mail'] ?? null) === $address && $channels === ['mail']
        );
    }

    public function test_verification_email_is_sent_through_the_settings_gate_when_on(): void
    {
        $user = User::factory()->unverified()->create();

        $this->assertTrue($user->sendEmailVerificationNotification());

        $this->assertLinkSentTo($user->email);
        Notification::assertNotSentTo($user, VerifyEmail::class);
    }

    public function test_verification_email_is_not_sent_when_the_setting_is_off(): void
    {
        $this->turnGateOff();
        $user = User::factory()->unverified()->create();

        $this->assertFalse($user->sendEmailVerificationNotification());

        $this->actingAs($user)->post(route('verification.send'))->assertRedirect();

        // Nem pelo evento Registered (o listener do Laravel chama o mesmo método).
        event(new Registered($user));

        Notification::assertNothingSent();
    }

    public function test_verification_email_is_not_sent_when_the_mail_channel_is_off(): void
    {
        $this->setting()->update(['mail_enabled' => false]);
        $user = User::factory()->unverified()->create();

        $this->assertFalse($user->sendEmailVerificationNotification());
        Notification::assertNothingSent();
    }

    public function test_resend_route_reports_sent_when_on(): void
    {
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->post(route('verification.send'))
            ->assertSessionHas('status', 'verification-link-sent');

        $this->assertLinkSentTo($user->email);
    }

    // ── Mudar o próprio email (pending_email) ──────────────────────────

    private function changeOwnEmail(User $user, string $email)
    {
        return $this->actingAs($user)->patch(route('profile.update'), [
            'name' => $user->name,
            'email' => $email,
        ]);
    }

    public function test_changing_own_email_keeps_the_account_verified_until_the_link_is_clicked(): void
    {
        $user = User::factory()->create(['email' => 'antes-lf100154@invalid.example']);

        $this->changeOwnEmail($user, 'depois-lf100154@invalid.example')
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHas('status', 'pending-email-sent');

        $user->refresh();
        // A conta continua no endereço antigo, verificado, e não é travada.
        $this->assertSame('antes-lf100154@invalid.example', $user->email);
        $this->assertSame('depois-lf100154@invalid.example', $user->pending_email);
        $this->assertNotNull($user->email_verified_at);
        $this->actingAs($user)->get(route('homepage'))->assertOk();

        // O endereço novo só recebe o link.
        $this->assertLinkSentTo('depois-lf100154@invalid.example');
        Notification::assertSentOnDemandTimes(EmailVerificationNotification::class, 1);

        // Clicar no link troca o email.
        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $user->id, 'hash' => sha1('depois-lf100154@invalid.example'),
        ]);
        $this->actingAs($user)->get($url)
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHas('status', 'email-changed');

        $user->refresh();
        $this->assertSame('depois-lf100154@invalid.example', $user->email);
        $this->assertNull($user->pending_email);
        $this->assertTrue($user->hasVerifiedEmail());
    }

    public function test_a_link_for_another_address_does_not_confirm_the_pending_email(): void
    {
        $user = User::factory()->create(['email' => 'conta-lf100154@invalid.example']);
        $user->forceFill(['pending_email' => 'segundo-lf100154@invalid.example'])->save();

        // Link de um pedido anterior (outro endereço): o hash não bate.
        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $user->id, 'hash' => sha1('primeiro-lf100154@invalid.example'),
        ]);
        $this->actingAs($user)->get($url)->assertForbidden();

        $this->assertSame('conta-lf100154@invalid.example', $user->fresh()->email);
    }

    public function test_a_pending_email_taken_meanwhile_is_dropped_and_the_account_is_unchanged(): void
    {
        $user = User::factory()->create(['email' => 'minha-lf100154@invalid.example']);
        $user->forceFill(['pending_email' => 'disputado-lf100154@invalid.example'])->save();
        User::factory()->create(['email' => 'disputado-lf100154@invalid.example']);

        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $user->id, 'hash' => sha1('disputado-lf100154@invalid.example'),
        ]);
        $this->actingAs($user)->get($url)->assertSessionHas('status', 'pending-email-taken');

        $user->refresh();
        $this->assertSame('minha-lf100154@invalid.example', $user->email);
        $this->assertNull($user->pending_email);
        $this->assertTrue($user->hasVerifiedEmail());
    }

    /** MED-1 da revisão: o SMTP falha — a pessoa não pode ficar trancada. */
    public function test_a_failed_send_on_email_change_never_locks_the_user_out(): void
    {
        $this->app->instance(\Illuminate\Contracts\Notifications\Dispatcher::class, new class implements \Illuminate\Contracts\Notifications\Dispatcher {
            public function send($notifiables, $notification)
            {
                throw new \RuntimeException('SMTP em baixo');
            }

            public function sendNow($notifiables, $notification, ?array $channels = null)
            {
                throw new \RuntimeException('SMTP em baixo');
            }
        });
        $user = User::factory()->create(['email' => 'smtp-antes-lf100154@invalid.example']);

        $this->changeOwnEmail($user, 'smtp-depois-lf100154@invalid.example')
            ->assertSessionHas('status', 'verification-link-failed');

        $user->refresh();
        $this->assertNotNull($user->email_verified_at, 'um envio falhado não pode tirar a verificação');
        $this->assertSame('smtp-antes-lf100154@invalid.example', $user->email);
        $this->assertNull($user->pending_email);
        $this->actingAs($user)->get(route('homepage'))->assertOk();
    }

    public function test_changing_own_email_with_the_gate_off_changes_it_directly_and_keeps_the_account_verified(): void
    {
        $this->turnGateOff();
        $user = User::factory()->create(['email' => 'antes2-lf100154@invalid.example']);

        $this->changeOwnEmail($user, 'depois2-lf100154@invalid.example')
            ->assertRedirect(route('profile.edit'));

        $user->refresh();
        $this->assertSame('depois2-lf100154@invalid.example', $user->email);
        $this->assertNotNull($user->email_verified_at);
        $this->assertNull($user->pending_email);
        Notification::assertNothingSent();
    }

    public function test_saving_profile_without_changing_email_keeps_verification(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->patch(route('profile.update'), [
            'name' => 'Outro Nome',
            'email' => $user->email,
        ])->assertRedirect(route('profile.edit'));

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        Notification::assertNothingSent();
    }

    // ── MED-2 da revisão: há sempre caminho de volta ───────────────────

    public function test_turning_the_key_off_releases_a_stranded_user(): void
    {
        $user = User::factory()->unverified()->create();
        $this->actingAs($user)->get(route('homepage'))->assertRedirect(route('verification.notice'));

        // Enquanto o email de verificação não pode sair, não pode ser exigido.
        $this->turnGateOff();

        $this->actingAs($user)->get(route('homepage'))->assertOk();
        $this->actingAs($user)->get(route('verification.notice'))->assertRedirect();
    }

    public function test_tickets_stay_open_to_an_unverified_user(): void
    {
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->get(route('tickets.index'))->assertOk();
    }

    public function test_ceo_marks_a_user_email_as_verified_from_the_staff_page(): void
    {
        foreach (array_keys(StaffController::ROLE_RANKS) as $role) {
            Role::findOrCreate($role, 'web');
        }
        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');
        $stuck = User::factory()->unverified()->create();
        $stuck->forceFill(['pending_email' => 'por-confirmar-lf100154@invalid.example'])->save();
        $stuck->assignRole('Consultant');

        $this->actingAs($ceo)->get(route('staff.edit', $stuck->id))
            ->assertInertia(fn ($page) => $page
                ->where('emailVerification.verified_at', null)
                ->where('emailVerification.pending_email', 'por-confirmar-lf100154@invalid.example'));

        $this->actingAs($ceo)->post(route('staff.email-verified', $stuck->id))->assertRedirect();

        $stuck->refresh();
        $this->assertNotNull($stuck->email_verified_at);
        $this->assertNull($stuck->pending_email);
        $this->actingAs($stuck)->get(route('homepage'))->assertOk();
    }

    public function test_only_ceo_or_superadmin_can_mark_an_email_verified(): void
    {
        foreach (array_keys(StaffController::ROLE_RANKS) as $role) {
            Role::findOrCreate($role, 'web');
        }
        $director = User::factory()->create();
        $director->assignRole('OperationsDirector');
        $stuck = User::factory()->unverified()->create();
        $stuck->assignRole('Consultant');

        $this->actingAs($director)->post(route('staff.email-verified', $stuck->id))->assertForbidden();
        $this->assertNull($stuck->fresh()->email_verified_at);

        // E a ficha não lhe leva o estado (nem o endereço por confirmar).
        $this->actingAs($director)->get(route('staff.edit', $stuck->id))
            ->assertInertia(fn ($page) => $page->where('emailVerification', null));
    }

    // ── Revisão 2: o perfil não é um remetente de emails ───────────────

    public function test_verification_emails_are_capped_per_user_per_hour(): void
    {
        $user = User::factory()->create(['email' => 'limite-lf100154@invalid.example', 'name' => 'Nome Guardado']);

        foreach ([1, 2, 3] as $i) {
            $this->changeOwnEmail($user->fresh(), "destino{$i}-lf100154@invalid.example")
                ->assertSessionHas('status', 'pending-email-sent');
        }

        $this->actingAs($user->fresh())->patch(route('profile.update'), [
            'name' => 'Outro Nome',
            'email' => 'destino4-lf100154@invalid.example',
        ])->assertSessionHas('status', 'verification-link-throttled');

        // O reenvio conta no mesmo limite.
        $this->actingAs($user->fresh())->post(route('verification.send'))
            ->assertSessionHas('status', 'verification-link-throttled');

        Notification::assertSentOnDemandTimes(EmailVerificationNotification::class, 3);
        $user->refresh();
        $this->assertSame('destino3-lf100154@invalid.example', $user->pending_email);
        $this->assertSame('Nome Guardado', $user->name, 'o pedido recusado não grava nada');
    }

    public function test_profile_update_route_is_throttled(): void
    {
        $this->assertContains(
            'throttle:profile-update',
            \Illuminate\Support\Facades\Route::getRoutes()->getByName('profile.update')->gatherMiddleware()
        );
    }

    public function test_the_verification_email_carries_no_text_written_by_the_user(): void
    {
        $user = User::factory()->create(['email' => 'phish-antes-lf100154@invalid.example', 'name' => 'Nome Guardado']);
        $injected = 'A sua conta LF foi suspensa. Ligue 912345678';

        $this->actingAs($user)->patch(route('profile.update'), [
            'name' => $injected,
            'email' => 'phish-depois-lf100154@invalid.example',
        ])->assertSessionHas('status', 'pending-email-sent');

        Notification::assertSentOnDemand(EmailVerificationNotification::class, function ($notification, $channels, $notifiable) use ($injected) {
            $html = (string) $notification->toMail($notifiable)->render();

            return str_contains($html, 'Confirmar email')
                && ! str_contains($html, $injected)
                && ! str_contains($html, 'Nome Guardado');
        });
    }

    public function test_a_direct_change_with_the_key_off_cancels_an_older_pending_email(): void
    {
        $user = User::factory()->create(['email' => 'conta-low-lf100154@invalid.example']);
        $user->forceFill(['pending_email' => 'antigo-pedido-lf100154@invalid.example'])->save();
        $staleLink = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $user->id, 'hash' => sha1('antigo-pedido-lf100154@invalid.example'),
        ]);

        $this->turnGateOff();
        $this->changeOwnEmail($user, 'directo-lf100154@invalid.example')->assertRedirect(route('profile.edit'));
        $this->assertNull($user->fresh()->pending_email);

        // O tipo volta a ser ligado e o link antigo é aberto: não leva a conta para lá.
        $this->setting()->update(['is_enabled' => true]);
        $this->actingAs($user->fresh())->get($staleLink)->assertForbidden();
        $this->assertSame('directo-lf100154@invalid.example', $user->fresh()->email);
    }
}

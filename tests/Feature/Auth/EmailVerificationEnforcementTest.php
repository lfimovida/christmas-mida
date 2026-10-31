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
 *  - mudar o próprio email só exige verificação quando o email pode sair.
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

    public function test_verification_email_is_sent_through_the_settings_gate_when_on(): void
    {
        $user = User::factory()->unverified()->create();

        $this->assertTrue($user->sendEmailVerificationNotification());

        Notification::assertSentTo($user, EmailVerificationNotification::class, function ($notification, $channels) {
            return $channels === ['mail'];
        });
        Notification::assertNotSentTo($user, VerifyEmail::class);
    }

    public function test_verification_email_is_not_sent_when_the_setting_is_off(): void
    {
        $this->turnGateOff();
        $user = User::factory()->unverified()->create();

        $this->assertFalse($user->sendEmailVerificationNotification());

        $this->actingAs($user)->post(route('verification.send'))
            ->assertSessionHas('status', 'verification-link-failed');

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

        Notification::assertSentTo($user, EmailVerificationNotification::class);
    }

    // ── Mudar o próprio email ──────────────────────────────────────────

    public function test_changing_own_email_requires_verification_and_sends_the_link(): void
    {
        $user = User::factory()->create(['email' => 'antes-lf100154@invalid.example']);

        $this->actingAs($user)->patch(route('profile.update'), [
            'name' => $user->name,
            'email' => 'depois-lf100154@invalid.example',
        ])->assertRedirect(route('verification.notice'));

        $user->refresh();
        $this->assertSame('depois-lf100154@invalid.example', $user->email);
        $this->assertFalse($user->hasVerifiedEmail());
        Notification::assertSentTo($user, EmailVerificationNotification::class);

        $this->actingAs($user)->get(route('homepage'))
            ->assertRedirect(route('verification.notice'));
    }

    public function test_changing_own_email_with_the_gate_off_keeps_the_account_verified(): void
    {
        $this->turnGateOff();
        $user = User::factory()->create(['email' => 'antes2-lf100154@invalid.example']);

        $this->actingAs($user)->patch(route('profile.update'), [
            'name' => $user->name,
            'email' => 'depois2-lf100154@invalid.example',
        ])->assertRedirect(route('profile.edit'));

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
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
}

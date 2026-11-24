<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\ClientContactConsent;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\InsuranceClientEmailLog;
use App\Models\Policy;
use App\Models\Policyholder;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Notifications\PolicyCreatedClientNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1773 — the insurance client's authorisation to be contacted by email and
 * WhatsApp: the email rule, the client's page and the history.
 */
class InsuranceContactConsentTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_EMAIL = 'tomador.lf1773@example.invalid';

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('Consultant', 'web');
        Role::findOrCreate('CEO', 'web');
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'seguros']);
        $this->seedClientEmailType();
        config(['services.insurance_contact_consent.enabled' => true]);
    }

    // ---- the email rule, on the production call site ---------------------

    public function test_email_no_holds_back_the_policy_created_email_and_records_it(): void
    {
        Notification::fake();
        $this->flushMailTransport();
        [$proposal, $approved, $holder] = $this->insuranceProposalReadyForApproval();
        $this->answer($holder, email: false, whatsapp: true);

        $this->approve($proposal, $approved, '700001');

        $policy = Policy::where('proposal_id', $proposal->id)->firstOrFail();
        Notification::assertNothingSentTo(Notification::route('mail', self::CLIENT_EMAIL));
        $this->assertCount(0, Mail::mailer()->getSymfonyTransport()->messages(), 'an email reached the mail transport');
        $this->assertDatabaseHas('insurance_client_email_logs', [
            'policy_id' => $policy->id,
            'policyholder_id' => $holder->id,
            'email_type_key' => 'policy_created_client',
            'recipient_email' => self::CLIENT_EMAIL,
            'status' => InsuranceClientEmailLog::STATUS_BLOCKED,
            'reason' => InsuranceClientEmailLog::REASON_NO_EMAIL_CONSENT,
        ]);
    }

    public function test_email_yes_sends_with_the_link_to_the_client_page_and_records_it(): void
    {
        Notification::fake();
        [$proposal, $approved, $holder] = $this->insuranceProposalReadyForApproval();
        $this->answer($holder, email: true, whatsapp: false);

        $this->approve($proposal, $approved, '700002');

        $token = $holder->fresh()->contact_preferences_token;
        $this->assertSame(64, strlen((string) $token));
        Notification::assertSentOnDemand(
            PolicyCreatedClientNotification::class,
            fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === self::CLIENT_EMAIL
                && $notification->logData()['contact_preferences_url'] === route('public.contact-preferences.show', ['token' => $token])
        );
        $this->assertDatabaseHas('insurance_client_email_logs', [
            'policyholder_id' => $holder->id,
            'email_type_key' => 'policy_created_client',
            'status' => InsuranceClientEmailLog::STATUS_SENT,
        ]);
    }

    /**
     * 19/11: a client who never answered on email (old proposals, and new
     * ones where only WhatsApp was declared) also gets the link — email is
     * authorised by default, and the email is a second chance to choose.
     */
    public function test_a_client_who_never_answered_email_gets_the_email_with_the_link(): void
    {
        Notification::fake();
        [$proposal, $approved, $holder] = $this->insuranceProposalReadyForApproval();
        ClientContactConsent::record($holder, ['whatsapp' => false], ClientContactConsent::SOURCE_CONSULTANT_DECLARED, ClientContactConsent::WIZARD_QUESTIONS);

        $this->approve($proposal, $approved, '700003');

        $token = $holder->fresh()->contact_preferences_token;
        $this->assertSame(64, strlen((string) $token));
        Notification::assertSentOnDemand(
            PolicyCreatedClientNotification::class,
            fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === self::CLIENT_EMAIL
                && $notification->logData()['contact_preferences_url'] === route('public.contact-preferences.show', ['token' => $token])
        );
        $this->assertDatabaseHas('insurance_client_email_logs', ['policyholder_id' => $holder->id, 'status' => InsuranceClientEmailLog::STATUS_SENT]);
    }

    /** Flag off = main: the email goes out as before, no link, nothing held back, nothing logged. */
    public function test_with_the_flag_off_the_policy_email_is_as_before(): void
    {
        config(['services.insurance_contact_consent.enabled' => false]);
        Notification::fake();
        [$proposal, $approved, $holder] = $this->insuranceProposalReadyForApproval();
        $this->answer($holder, email: false, whatsapp: false);

        $this->approve($proposal, $approved, '700009');

        Notification::assertSentOnDemand(
            PolicyCreatedClientNotification::class,
            fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === self::CLIENT_EMAIL
                && ! array_key_exists('contact_preferences_url', $notification->logData())
        );
        $this->assertNull($holder->fresh()->contact_preferences_token);
        $this->assertSame(0, InsuranceClientEmailLog::count());
        $this->get(route('public.contact-preferences.show', ['token' => $holder->contactPreferencesToken()]))->assertNotFound();
    }

    /** The newest answer wins: «Sim» from the consultant, then «Não» from the client. */
    public function test_the_latest_answer_is_the_one_in_force(): void
    {
        Notification::fake();
        [$proposal, $approved, $holder] = $this->insuranceProposalReadyForApproval();
        $this->answer($holder, email: true, whatsapp: true);
        ClientContactConsent::record($holder, ['email' => false, 'whatsapp' => true], ClientContactConsent::SOURCE_CLIENT_PAGE, ClientContactConsent::CLIENT_QUESTIONS);

        $this->approve($proposal, $approved, '700004');

        Notification::assertNothingSentTo(Notification::route('mail', self::CLIENT_EMAIL));
        $this->assertSame(['email' => false, 'whatsapp' => true], ClientContactConsent::currentFor($holder));
    }

    public function test_the_email_block_renders_only_with_the_link(): void
    {
        $with = view('emails.notifications.policy-created-client', [
            'data' => ['policy_number' => 'RV01/1', 'contact_preferences_url' => 'https://lf.test/publico/contacto/abc'],
            'relatedModel' => null,
            'notifiable' => null,
        ])->render();
        $without = view('emails.notifications.policy-created-client', [
            'data' => ['policy_number' => 'RV01/1'],
            'relatedModel' => null,
            'notifiable' => null,
        ])->render();

        $this->assertStringContainsString('Confirmar ou alterar as minhas preferências de contacto', $with);
        $this->assertStringContainsString('https://lf.test/publico/contacto/abc', $with);
        $this->assertStringNotContainsString('preferências de contacto', $without);
    }

    // ---- the client's page -----------------------------------------------

    public function test_the_client_page_starts_from_the_answer_in_force(): void
    {
        [, , $holder] = $this->insuranceProposalReadyForApproval();
        // As the wizard leaves it: only the WhatsApp answer.
        ClientContactConsent::record($holder, ['whatsapp' => false], ClientContactConsent::SOURCE_CONSULTANT_DECLARED, ClientContactConsent::WIZARD_QUESTIONS);
        $token = $holder->contactPreferencesToken();

        $this->get(route('public.contact-preferences.show', ['token' => $token]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Public/ContactPreferences')
                ->where('firstName', 'Tomador')
                // Masked: a forwarded link must not hand over the client's
                // full address and number (the page needs no more to be recognised).
                ->where('email', 't***3@example.invalid')
                ->where('phone', '+351 9•• ••• 678')
                // Email «Sim» until the client answers; WhatsApp as declared.
                ->where('answers.email', true)
                ->where('answers.whatsapp', false)
                ->where('answeredByClient', false)
                ->where('proposalCancelled', false)
                // No policy, not final: both «Não» would cancel it.
                ->where('proposalState', ['cancellable' => true, 'cancelled' => false, 'policy_active' => false])
                ->where('insuranceName', 'Vida Crédito Habitação'));

        // Back through the same link after confirming: the page says they were the client's own answers.
        ClientContactConsent::record($holder, ['email' => false, 'whatsapp' => true], ClientContactConsent::SOURCE_CLIENT_PAGE, ClientContactConsent::CLIENT_QUESTIONS);
        $this->get(route('public.contact-preferences.show', ['token' => $token]))
            ->assertInertia(fn ($page) => $page->where('answeredByClient', true)->where('answers.email', false)->where('answers.whatsapp', true));
    }

    /**
     * LF-101104 — `answeredByClient` follows the latest answer: after the team
     * changes the client's answer, the page no longer calls it the client's own.
     */
    public function test_the_client_page_stops_calling_the_answers_the_clients_after_a_team_change(): void
    {
        [, , $holder] = $this->insuranceProposalReadyForApproval();
        ClientContactConsent::record($holder, ['whatsapp' => false], ClientContactConsent::SOURCE_CONSULTANT_DECLARED, ClientContactConsent::WIZARD_QUESTIONS);
        ClientContactConsent::record($holder, ['email' => false, 'whatsapp' => true], ClientContactConsent::SOURCE_CLIENT_PAGE, ClientContactConsent::CLIENT_QUESTIONS);
        $token = $holder->contactPreferencesToken();
        $this->get(route('public.contact-preferences.show', ['token' => $token]))
            ->assertInertia(fn ($page) => $page->where('answeredByClient', true));

        ClientContactConsent::record($holder, ['email' => true, 'whatsapp' => true], ClientContactConsent::SOURCE_CONSULTANT_CHANGED, ClientContactConsent::CONSULTANT_QUESTIONS, User::factory()->create(), note: 'cliente pediu ao telefone');

        $this->get(route('public.contact-preferences.show', ['token' => $token]))
            ->assertInertia(fn ($page) => $page->where('answeredByClient', false)->where('answers.email', true)->where('answers.whatsapp', true));
    }

    /**
     * LF-101104 — the two meanings of «the client answered», side by side on
     * the sequence where they part: wizard → client page → team «Alterar».
     */
    public function test_client_ever_answered_and_latest_client_answer_part_after_a_team_change(): void
    {
        [, , $holder] = $this->insuranceProposalReadyForApproval();
        $this->assertFalse(ClientContactConsent::clientEverAnswered($holder), 'no row at all');
        $this->assertNull(ClientContactConsent::latestClientAnswer($holder));

        ClientContactConsent::record($holder, ['whatsapp' => true], ClientContactConsent::SOURCE_CONSULTANT_DECLARED, ClientContactConsent::WIZARD_QUESTIONS);
        $this->assertFalse(ClientContactConsent::clientEverAnswered($holder), 'only the consultant declared');
        $this->assertNull(ClientContactConsent::latestClientAnswer($holder));

        ClientContactConsent::record($holder, ['email' => true, 'whatsapp' => false], ClientContactConsent::SOURCE_CLIENT_PAGE, ClientContactConsent::CLIENT_QUESTIONS);
        $clientRow = ClientContactConsent::where('consentable_id', $holder->id)->where('channel', 'whatsapp')->where('source', 'client_page')->sole();
        $this->assertTrue(ClientContactConsent::clientEverAnswered($holder));
        $latest = ClientContactConsent::latestClientAnswer($holder);
        $this->assertNotNull($latest);
        $this->assertTrue($latest->is($clientRow), 'the client\'s WhatsApp row, with its date');
        $this->assertNotNull($latest->created_at);

        ClientContactConsent::record($holder, ['email' => true, 'whatsapp' => true], ClientContactConsent::SOURCE_CONSULTANT_CHANGED, ClientContactConsent::CONSULTANT_QUESTIONS, User::factory()->create());
        $this->assertTrue(ClientContactConsent::clientEverAnswered($holder), 'the earlier client answer still counts');
        $this->assertNull(ClientContactConsent::latestClientAnswer($holder), 'the answers in force are the team\'s');
    }

    public function test_an_unknown_or_malformed_token_is_a_404(): void
    {
        $this->get(route('public.contact-preferences.show', ['token' => str_repeat('a', 64)]))->assertNotFound();
        $this->get(route('public.contact-preferences.show', ['token' => 'short']))->assertNotFound();
        $this->post(route('public.contact-preferences.update', ['token' => str_repeat('a', 64)]), ['email' => true, 'whatsapp' => true])->assertNotFound();
    }

    public function test_confirming_on_the_page_records_new_rows_with_ip_and_the_client_questions(): void
    {
        [, , $holder] = $this->insuranceProposalReadyForApproval();
        $this->answer($holder, email: true, whatsapp: false);
        $token = $holder->contactPreferencesToken();

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->post(route('public.contact-preferences.update', ['token' => $token]), ['email' => false, 'whatsapp' => true])
            ->assertRedirect(route('public.contact-preferences.show', ['token' => $token]))
            ->assertSessionHas('contact_preferences_saved_at');

        $this->assertSame(['email' => false, 'whatsapp' => true], ClientContactConsent::currentFor($holder));
        $this->assertDatabaseHas('client_contact_consents', [
            'consentable_type' => $holder->getMorphClass(),
            'consentable_id' => $holder->id,
            'channel' => 'whatsapp',
            'granted' => true,
            'source' => ClientContactConsent::SOURCE_CLIENT_PAGE,
            'consent_text' => 'Podemos contactar-te por WhatsApp?',
            'ip' => '203.0.113.7',
            'recorded_by' => null,
        ]);
        // Append-only: the consultant's two rows are still there.
        $this->assertSame(4, $holder->contactConsents()->count());
    }

    // ---- at least one channel; both «Não» cancels the proposal -----------

    public function test_both_no_without_the_confirmation_is_refused_and_records_nothing(): void
    {
        [$proposal, , $holder] = $this->insuranceProposalReadyForApproval();
        $token = $holder->contactPreferencesToken();

        $this->postJson(route('public.contact-preferences.update', ['token' => $token]), ['email' => false, 'whatsapp' => false])
            ->assertStatus(422)
            ->assertJsonPath('errors.contact.0', 'Tens de escolher pelo menos uma forma de contacto. Se não escolheres nenhuma, a tua proposta de seguro será cancelada.');

        $this->assertSame(0, $holder->contactConsents()->count());
        $this->assertSame('insurance-pending-validation', $proposal->fresh()->status->slug);
    }

    public function test_both_no_confirmed_cancels_the_proposal_once_and_tells_the_creator_and_the_assigned_user(): void
    {
        Notification::fake();
        [$proposal, , $holder] = $this->insuranceProposalReadyForApproval();
        $this->seedCancelledStatus();
        $assigned = User::factory()->create();
        $proposal->forceFill(['assigned_id' => $assigned->id])->save();
        $token = $holder->contactPreferencesToken();

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->post(route('public.contact-preferences.update', ['token' => $token]), ['email' => false, 'whatsapp' => false, 'confirm_none' => true, 'nif' => '123 456 789'])
            ->assertRedirect(route('public.contact-preferences.show', ['token' => $token]))
            ->assertSessionHas('contact_preferences_cancelled', true);

        $this->assertTrue(ClientContactConsent::refusedAll($holder));
        $this->assertDatabaseHas('client_contact_consents', ['consentable_id' => $holder->id, 'channel' => 'email', 'granted' => false, 'source' => 'client_page', 'ip' => '203.0.113.9']);
        $this->assertSame('insurance-cancelled', $proposal->fresh()->status->slug);
        $this->assertDatabaseHas('proposal_status_histories', [
            'proposal_id' => $proposal->id,
            'proposal_status_id' => ProposalStatus::where('slug', 'insurance-cancelled')->value('id'),
            'user_id' => null,
            'description' => 'Cancelada automaticamente: o cliente recusou todas as formas de contacto',
        ]);
        foreach ([$proposal->creator, $assigned] as $user) {
            Notification::assertSentTo($user, \App\Notifications\InsuranceContactRefusedAllNotification::class, function ($n) use ($proposal) {
                $data = $n->logData();

                // LF-100389 (tabs): the link opens «Comunicações», where the contact authorisation is.
                return $data['cancelled'] === true && $data['proposal_number'] === 'Nº ' . $proposal->id
                    && $data['detail_url'] === route('proposal.review-insurance-specific', ['id' => $proposal->id, 'tab' => 'comunicacoes'])
                    && $n->toMail($n)->subject === 'Seguros: Tomador Teste recusou todas as formas de contacto — Proposta Nº ' . $proposal->id;
            });
        }
        $this->get(route('public.contact-preferences.show', ['token' => $token]))->assertInertia(fn ($page) => $page->where('proposalCancelled', true));
        // Reopening the link later: «já cancelada», and both «Não» would cancel nothing more.
        $this->get(route('public.contact-preferences.show', ['token' => $token]))
            ->assertInertia(fn ($page) => $page->where('proposalCancelled', false)->where('proposalState', ['cancellable' => false, 'cancelled' => true, 'policy_active' => false]));

        // Idempotent: confirming again cancels nothing more and tells nobody again.
        $this->post(route('public.contact-preferences.update', ['token' => $token]), ['email' => false, 'whatsapp' => false, 'confirm_none' => true])
            ->assertSessionHas('contact_preferences_cancelled', false);
        $this->assertSame(1, DB::table('proposal_status_histories')->where('proposal_id', $proposal->id)->where('description', 'like', 'Cancelada automaticamente%')->count());
        Notification::assertSentToTimes($proposal->creator, \App\Notifications\InsuranceContactRefusedAllNotification::class, 1);
    }

    /** LF-101116: both «Não» that cancels needs the holder's NIF; without it, or with another, nothing is recorded. */
    public function test_both_no_that_cancels_asks_for_the_holders_nif(): void
    {
        Notification::fake();
        [$proposal, , $holder] = $this->insuranceProposalReadyForApproval();
        $this->seedCancelledStatus();
        $token = $holder->contactPreferencesToken();
        $route = route('public.contact-preferences.update', ['token' => $token]);

        $this->postJson($route, ['email' => false, 'whatsapp' => false, 'confirm_none' => true])
            ->assertStatus(422)
            ->assertJsonPath('errors.contact_nif.0', \App\Services\Insurance\ContactPreferences::NIF_MESSAGES['informal']['missing']);
        $this->postJson($route, ['email' => false, 'whatsapp' => false, 'confirm_none' => true, 'nif' => '987654321'])
            ->assertStatus(422)
            ->assertJsonPath('errors.contact_nif.0', 'O NIF não confere com o do tomador desta proposta.');

        $this->assertFalse(ClientContactConsent::refusedAll($holder));
        $this->assertDatabaseMissing('client_contact_consents', ['consentable_id' => $holder->id]);
        $this->assertNotSame('insurance-cancelled', $proposal->fresh()->status->slug);
        Notification::assertNothingSent();

        // A «Sim» answer needs no NIF.
        $this->post($route, ['email' => true, 'whatsapp' => false])->assertSessionHasNoErrors();
    }

    /** LF-101116 (a2 LOW, t40): a holder with no NIF on file cannot cancel with any NIF, and is told to talk to the consultant. */
    public function test_a_holder_without_a_nif_on_file_cannot_cancel_by_both_no(): void
    {
        Notification::fake();
        [$proposal, , $holder] = $this->insuranceProposalReadyForApproval();
        $this->seedCancelledStatus();
        $holder->forceFill(['taxpayer_number' => ''])->save();
        $route = route('public.contact-preferences.update', ['token' => $holder->contactPreferencesToken()]);

        foreach (['', '123456789', '000000000'] as $nif) {
            $this->postJson($route, ['email' => false, 'whatsapp' => false, 'confirm_none' => true, 'nif' => $nif])
                ->assertStatus(422)
                ->assertJsonPath('errors.contact_nif.0', \App\Services\Insurance\ContactPreferences::NIF_MESSAGES['informal']['unknown']);
        }

        $this->assertFalse(ClientContactConsent::refusedAll($holder));
        $this->assertNotSame('insurance-cancelled', $proposal->fresh()->status->slug);
        Notification::assertNothingSent();
    }

    public function test_with_a_policy_nothing_is_cancelled_and_the_team_is_told_to_talk_to_the_client(): void
    {
        Notification::fake();
        [$proposal, $approved, $holder] = $this->insuranceProposalReadyForApproval();
        $this->seedCancelledStatus();
        $this->approve($proposal, $approved, '700010');
        $statusBefore = $proposal->fresh()->proposal_status_id;
        // With a policy the page says nothing will be cancelled.
        $this->get(route('public.contact-preferences.show', ['token' => $holder->contactPreferencesToken()]))
            ->assertInertia(fn ($page) => $page->where('proposalState', ['cancellable' => false, 'cancelled' => false, 'policy_active' => true]));
        // Without the confirmation the server says what really happens: nothing is cancelled.
        $this->postJson(route('public.contact-preferences.update', ['token' => $holder->contactPreferencesToken()]), ['email' => false, 'whatsapp' => false])
            ->assertStatus(422)
            ->assertJsonPath('errors.contact.0', 'Se não escolheres nenhuma, deixas de receber por email e WhatsApp os avisos sobre o teu seguro.');

        $this->post(route('public.contact-preferences.update', ['token' => $holder->contactPreferencesToken()]), ['email' => false, 'whatsapp' => false, 'confirm_none' => true])
            ->assertSessionHas('contact_preferences_cancelled', false);

        // The rows are recorded; nothing is cancelled.
        $this->assertTrue(ClientContactConsent::refusedAll($holder));
        $this->assertSame($statusBefore, $proposal->fresh()->proposal_status_id);
        $this->assertFalse(DB::table('proposal_status_histories')->where('description', 'like', 'Cancelada automaticamente%')->exists());
        Notification::assertSentTo($proposal->creator, \App\Notifications\InsuranceContactRefusedAllNotification::class, function ($n) {
            $data = $n->logData();

            return $data['cancelled'] === false && $data['policy_number'] === 'RV01/700010'
                && str_contains(view('emails.notifications.insurance-contact-refused-all', ['data' => $data, 'relatedModel' => null, 'notifiable' => null])->render(), 'A apólice RV01/700010 mantém-se: falem com o cliente.');
        });

        // A second confirmation (the answer was already both «Não») tells nobody again.
        $this->post(route('public.contact-preferences.update', ['token' => $holder->contactPreferencesToken()]), ['email' => false, 'whatsapp' => false, 'confirm_none' => true])
            ->assertSessionHas('contact_preferences_cancelled', false);
        Notification::assertSentToTimes($proposal->creator, \App\Notifications\InsuranceContactRefusedAllNotification::class, 1);
    }

    /** Policies exist but none is active: never cancelled (a proposal with a policy never is), and no notice. */
    public function test_with_only_cancelled_policies_nothing_is_cancelled_and_nobody_is_told(): void
    {
        Notification::fake();
        [$proposal, $approved, $holder] = $this->insuranceProposalReadyForApproval();
        $this->seedCancelledStatus();
        $this->approve($proposal, $approved, '700011');
        Policy::where('proposal_id', $proposal->id)->update(['cancel_date' => now()->subDay()->toDateString()]);
        $statusBefore = $proposal->fresh()->proposal_status_id;

        $this->post(route('public.contact-preferences.update', ['token' => $holder->contactPreferencesToken()]), ['email' => false, 'whatsapp' => false, 'confirm_none' => true])
            ->assertSessionHas('contact_preferences_cancelled', false);

        $this->assertTrue(ClientContactConsent::refusedAll($holder));
        $this->assertSame($statusBefore, $proposal->fresh()->proposal_status_id);
        Notification::assertNotSentTo($proposal->creator, \App\Notifications\InsuranceContactRefusedAllNotification::class);
    }

    /** «Recusada» is a final state, like «Cancelada»: the status stays and nobody is told. */
    public function test_a_refused_proposal_keeps_its_status_and_nobody_is_told(): void
    {
        Notification::fake();
        [$proposal, , $holder] = $this->insuranceProposalReadyForApproval();
        $this->seedCancelledStatus();
        $refused = (new ProposalStatus())->forceFill(['slug' => 'insurance-refused', 'name' => 'Recusada', 'business_sector_id' => 1]);
        $refused->save();
        $proposal->forceFill(['proposal_status_id' => $refused->id])->save();

        $this->post(route('public.contact-preferences.update', ['token' => $holder->contactPreferencesToken()]), ['email' => false, 'whatsapp' => false, 'confirm_none' => true])
            ->assertSessionHas('contact_preferences_cancelled', false);

        $this->assertSame('insurance-refused', $proposal->fresh()->status->slug);
        $this->get(route('public.contact-preferences.show', ['token' => $holder->contactPreferencesToken()]))
            ->assertInertia(fn ($page) => $page->where('proposalState', ['cancellable' => false, 'cancelled' => false, 'policy_active' => false]));
        $this->assertFalse(DB::table('proposal_status_histories')->where('description', 'like', 'Cancelada automaticamente%')->exists());
        Notification::assertNotSentTo($proposal->creator, \App\Notifications\InsuranceContactRefusedAllNotification::class);
    }

    public function test_the_refusal_notice_says_the_proposal_was_cancelled(): void
    {
        $html = view('emails.notifications.insurance-contact-refused-all', [
            'data' => ['client_name' => 'Ana', 'proposal_number' => 'Nº 7', 'cancelled' => true],
            'relatedModel' => null,
            'notifiable' => null,
        ])->render();

        $this->assertStringContainsString('A proposta foi cancelada automaticamente. Se já foi enviada à Real Vida, avisem a seguradora.', $html);
        $this->assertStringNotContainsString('mantém-se', $html);
    }

    public function test_the_page_refuses_a_missing_answer_and_records_nothing(): void
    {
        [, , $holder] = $this->insuranceProposalReadyForApproval();
        $token = $holder->contactPreferencesToken();

        $this->post(route('public.contact-preferences.update', ['token' => $token]), ['email' => true])
            ->assertSessionHasErrors(['whatsapp' => 'Responde às duas perguntas para confirmar.']);

        $this->assertSame(0, $holder->contactConsents()->count());
    }

    public function test_the_history_groups_each_recording_newest_first(): void
    {
        [, , $holder] = $this->insuranceProposalReadyForApproval();
        $consultant = User::factory()->create(['name' => 'Consultora Teste']);
        ClientContactConsent::record($holder, ['email' => true, 'whatsapp' => false], ClientContactConsent::SOURCE_CONSULTANT_DECLARED, ClientContactConsent::CONSULTANT_QUESTIONS, $consultant);
        $this->travel(5)->minutes();
        ClientContactConsent::record($holder, ['email' => true, 'whatsapp' => true], ClientContactConsent::SOURCE_CLIENT_PAGE, ClientContactConsent::CLIENT_QUESTIONS);

        $history = ClientContactConsent::historyFor($holder);

        $this->assertCount(2, $history);
        $this->assertSame(['email' => true, 'whatsapp' => true, 'source' => 'client_page'], array_intersect_key($history[0], array_flip(['email', 'whatsapp', 'source'])));
        $this->assertSame('Confirmado pelo cliente na página', $history[0]['source_label']);
        $this->assertSame(['email' => true, 'whatsapp' => false], array_intersect_key($history[1], array_flip(['email', 'whatsapp'])));
        $this->assertSame('Declarado pelo consultor (Consultora Teste)', $history[1]['source_label']);
    }

    // ---- helpers -----------------------------------------------------------

    private function answer(Policyholder $holder, bool $email, bool $whatsapp): void
    {
        ClientContactConsent::record(
            $holder,
            ['email' => $email, 'whatsapp' => $whatsapp],
            ClientContactConsent::SOURCE_CONSULTANT_DECLARED,
            ClientContactConsent::CONSULTANT_QUESTIONS,
            User::factory()->create(),
        );
    }

    private function approve(Proposal $proposal, ProposalStatus $approved, string $number): void
    {
        $reviewer = User::factory()->create(['can_access_insurance' => true]);
        $reviewer->assignRole('CEO');

        $this->actingAs($reviewer)
            ->post(route('proposal.review-insurance-specific-post', ['id' => $proposal->id]), [
                'new_status' => $approved->id,
                'base_api' => 100,
                'complementary_api' => 0,
                'number' => $number,
                'notes' => 'Aprovada em teste.',
            ])
            ->assertRedirect();
    }

    private function seedClientEmailType(): void
    {
        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'policy_created_client'],
            ['name' => 'Seguro Ativo — Pedido de Feedback (Cliente)', 'description' => 'teste', 'category' => 'policies', 'is_active' => true]
        );

        EmailNotificationSetting::updateOrCreate(
            ['email_notification_type_id' => $type->id],
            [
                'is_enabled' => true,
                'recipient_type' => 'user_related',
                'recipient_roles' => [],
                'recipient_emails' => [],
                'user_related_field' => 'form_email',
                'include_supervisor' => false,
                'include_assigned' => false,
            ]
        );
    }

    private function seedCancelledStatus(): void
    {
        if (! ProposalStatus::where('slug', 'insurance-cancelled')->exists()) {
            (new ProposalStatus())->forceFill(['slug' => 'insurance-cancelled', 'name' => 'Cancelada', 'business_sector_id' => 1])->save();
        }
    }

    private function flushMailTransport(): void
    {
        $transport = Mail::mailer()->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);
        $transport->flush();
    }

    /**
     * @return array{0: Proposal, 1: ProposalStatus, 2: Policyholder}
     */
    private function insuranceProposalReadyForApproval(): array
    {
        DB::table('policy_statuses')->insertOrIgnore(['name' => 'Ativa', 'slug' => 'active']);

        $insuranceTypeId = DB::table('insurance_types')->insertGetId([
            'business_sector_id' => 1,
            'name' => 'Vida Crédito Habitação',
            'slug' => 'vida-ch-' . uniqid(),
            'rv_code' => 'RV01',
        ]);
        $paymentSplittingId = DB::table('payment_splittings')->insertGetId(['name' => 'Mensal ' . uniqid(), 'order' => 0, 'rv_code' => 77]);
        $genderId = DB::table('genders')->insertGetId(['name' => 'Feminino ' . uniqid()]);

        foreach ([['insurance-pending-validation', 'Pendente de Validação'], ['insurance-approved', 'Aprovada']] as [$slug, $name]) {
            if (! ProposalStatus::where('slug', $slug)->exists()) {
                (new ProposalStatus())->forceFill(['slug' => $slug, 'name' => $name, 'business_sector_id' => 1])->save();
            }
        }

        $consultant = User::factory()->create(['name' => 'Consultora Teste']);
        $consultant->assignRole('Consultant');

        $proposal = Proposal::create([
            'business_sector_id' => 1,
            'proposal_status_id' => ProposalStatus::where('slug', 'insurance-pending-validation')->value('id'),
            'creator_id' => $consultant->id,
            'stage' => 'Novo',
            'priority' => 'media',
        ]);

        $detailsId = DB::table('insurance_proposals')->insertGetId([
            'proposal_id' => $proposal->id,
            'insurance_type_id' => $insuranceTypeId,
            'policyholder_first_insured' => true,
            'iban' => 'PT50000000000000000000000',
            'payment_splitting_id' => $paymentSplittingId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $holderId = DB::table('policyholders')->insertGetId([
            'name' => 'Tomador Teste',
            'taxpayer_number' => '123456789',
            'citizen_card' => '12345678',
            'citizen_card_expiration' => '2030-01-01',
            'birth_date' => '1980-01-01',
            'citizenship' => 'Portuguesa',
            'gender_id' => $genderId,
            'email' => self::CLIENT_EMAIL,
            'phone_number' => '912345678',
            'address' => 'Rua Teste 1',
            'zip_code' => '1000-001',
            'marital_status' => 'Solteiro',
            'profession' => 'Programadora',
            'weight' => '70',
            'height' => '170',
            'health_issues' => 'Nenhum',
            'insurance_proposal_id' => $detailsId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$proposal->fresh(), ProposalStatus::where('slug', 'insurance-approved')->firstOrFail(), Policyholder::findOrFail($holderId)];
    }
}

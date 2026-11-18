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

    /** Proposals created before LF-1773 have no answer: the email goes out as before, without the link. */
    public function test_a_proposal_never_asked_sends_as_before_without_the_link(): void
    {
        Notification::fake();
        [$proposal, $approved, $holder] = $this->insuranceProposalReadyForApproval();

        $this->approve($proposal, $approved, '700003');

        Notification::assertSentOnDemand(
            PolicyCreatedClientNotification::class,
            fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === self::CLIENT_EMAIL
                && ! array_key_exists('contact_preferences_url', $notification->logData())
        );
        $this->assertNull($holder->fresh()->contact_preferences_token);
        $this->assertDatabaseHas('insurance_client_email_logs', ['policyholder_id' => $holder->id, 'status' => InsuranceClientEmailLog::STATUS_SENT]);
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
        $this->answer($holder, email: true, whatsapp: false);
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
                ->where('answers.email', true)
                ->where('answers.whatsapp', false)
                ->where('answeredByClient', false)
                ->where('insuranceName', 'Vida Crédito Habitação'));

        // Back through the same link after confirming: the page says they were the client's own answers.
        ClientContactConsent::record($holder, ['email' => true, 'whatsapp' => true], ClientContactConsent::SOURCE_CLIENT_PAGE, ClientContactConsent::CLIENT_QUESTIONS);
        $this->get(route('public.contact-preferences.show', ['token' => $token]))
            ->assertInertia(fn ($page) => $page->where('answeredByClient', true)->where('answers.whatsapp', true));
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

<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\Policy;
use App\Models\User;
use App\Notifications\PolicyCreatedClientNotification;
use App\Services\EmailNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100078 — "Email de conclusão de processo para seguros a pedir o feedback".
 *
 * The crédito half shipped as funding_deeded_client (LF-256). Insurance had no
 * client-facing email at all: policy_created and policy_status_changed both go
 * to staff. This is the seguros copy, sent to the policyholder when the policy
 * is issued.
 */
class PolicyCreatedClientEmailTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_EMAIL = 'tomador.teste@example.invalid';

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('Consultant', 'web');
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'seguros']);
    }

    private function seedType(bool $enabled = true): void
    {
        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'policy_created_client'],
            [
                'name'        => 'Seguro Ativo — Pedido de Feedback (Cliente)',
                'description' => 'teste',
                'category'    => 'policies',
                'is_active'   => true,
            ]
        );

        EmailNotificationSetting::updateOrCreate(
            ['email_notification_type_id' => $type->id],
            [
                'is_enabled'         => $enabled,
                'recipient_type'     => 'user_related',
                'recipient_roles'    => [],
                'recipient_emails'   => [],
                'user_related_field' => 'form_email',
                'include_supervisor' => false,
                'include_assigned'   => false,
            ]
        );
    }

    private function makePolicy(?User $consultant = null, string $number = 'RV01/123456'): Policy
    {
        $insuranceTypeId = DB::table('insurance_types')->insertGetId([
            'business_sector_id' => 1,
            'name'               => 'Vida Crédito Habitação',
            'slug'               => 'vida-ch-' . uniqid(),
            'rv_code'            => 'RV01',
        ]);

        $statusId = DB::table('policy_statuses')->insertGetId([
            'name' => 'Ativa',
        ]);

        $policy = new Policy();
        $policy->forceFill([
            'number'            => $number,
            'start_date'        => now(),
            'base_api'          => 100,
            'complementary_api' => 0,
            'taxpayer_number'   => '123456789',
            'insurance_type_id' => $insuranceTypeId,
            'policy_status_id'  => $statusId,
            'user_id'           => $consultant?->id,
        ])->save();

        return $policy;
    }

    private function consultant(): User
    {
        $user = User::factory()->create(['name' => 'Consultora Teste']);
        $user->assignRole('Consultant');

        return $user;
    }


    /**
     * Nothing at all left the building — asserted at the TRANSPORT (LF-100150).
     *
     * Not Mail::fake(): MailFake::raw() is an EMPTY METHOD, so
     * Mail::assertNothingOutgoing() is blind to a bare Mail::raw() — precisely
     * the call a mutation of the EmailNotificationService::send() call site
     * produces. phpunit.xml pins MAIL_MAILER=array, whose Symfony transport
     * collects every message actually handed to it.
     */
    private function assertNoMailLeftTheBuilding(): void
    {
        $transport = Mail::mailer()->getSymfonyTransport();

        $this->assertInstanceOf(
            ArrayTransport::class,
            $transport,
            'MAIL_MAILER must be "array" (phpunit.xml) for this assertion to mean anything'
        );
        $this->assertCount(0, $transport->messages(), 'an email reached the mail transport');
    }

    private function flushMailTransport(): void
    {
        $transport = Mail::mailer()->getSymfonyTransport();
        if ($transport instanceof ArrayTransport) {
            $transport->flush();
        }
    }

    public function test_policyholder_receives_the_feedback_request(): void
    {
        Notification::fake();
        $this->seedType();
        $policy = $this->makePolicy($this->consultant());

        EmailNotificationService::send('policy_created_client', [
            'policy_number' => $policy->number,
            'client_name'   => 'Tomador Teste',
        ], $policy, self::CLIENT_EMAIL);

        Notification::assertSentOnDemand(
            PolicyCreatedClientNotification::class,
            fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === self::CLIENT_EMAIL
        );
    }

    /**
     * The toggle in Admin → Definições de Email is the only switch.
     *
     * Asserted on the TRANSPORT (LF-100150): Notification::assertNothingSent()
     * alone says nothing about the mail transport, so a mutation that replaced
     * the EmailNotificationService::send() call with a bare Mail::raw() to the
     * client left this test green while the email went out.
     */
    public function test_nothing_is_sent_when_the_type_is_disabled(): void
    {
        Notification::fake();
        $this->flushMailTransport();
        $this->seedType(false);
        $policy = $this->makePolicy($this->consultant());

        $this->assertFalse(EmailNotificationService::isEnabled('policy_created_client'));

        EmailNotificationService::send('policy_created_client', [
            'policy_number' => $policy->number,
        ], $policy, self::CLIENT_EMAIL);

        Notification::assertNothingSent();
        $this->assertNoMailLeftTheBuilding();
    }

    // ---- the PRODUCTION call site (ProposalsController:1217) --------------

    /**
     * Everything above calls EmailNotificationService::send() by hand, so the
     * only place the application itself sends this email — the
     * `insurance-approved` branch of reviewInsuranceProposalPost, where the
     * policy is issued — was executed by no test at all. Deleting that whole
     * block would not have reddened a single assertion.
     */
    public function test_approving_the_proposal_emails_the_policyholder(): void
    {
        Notification::fake();
        $this->flushMailTransport();
        $this->seedType();

        [$proposal, $approvedStatus] = $this->makeInsuranceProposalReadyForApproval();

        $this->actingAs($this->reviewer())
            ->post(route('proposal.review-insurance-specific-post', ['id' => $proposal->id]), [
                'new_status'        => $approvedStatus->id,
                'base_api'          => 100,
                'complementary_api' => 0,
                'number'            => '654321',
                // The panel always posts `notes`. It must be sent here too:
                // ProposalsController:1258 reads $validatedData['notes'] with
                // no ?? null while the rule is `nullable|string`, so OMITTING
                // the field 500s the whole approval. See the PR body — real
                // latent bug, found by being the first test ever to drive this
                // route; left unfixed on purpose (test-only change).
                'notes'             => 'Aprovada em teste.',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('policies', ['proposal_id' => $proposal->id]);

        Notification::assertSentOnDemand(
            PolicyCreatedClientNotification::class,
            fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === self::CLIENT_EMAIL
        );
    }

    /** The same production path with the toggle off: policy issued, client not written to. */
    public function test_approving_the_proposal_respects_the_toggle(): void
    {
        Notification::fake();
        $this->flushMailTransport();
        $this->seedType(false);

        [$proposal, $approvedStatus] = $this->makeInsuranceProposalReadyForApproval();

        $this->actingAs($this->reviewer())
            ->post(route('proposal.review-insurance-specific-post', ['id' => $proposal->id]), [
                'new_status'        => $approvedStatus->id,
                'base_api'          => 100,
                'complementary_api' => 0,
                'number'            => '654322',
                'notes'             => 'Aprovada em teste.',
            ])
            ->assertRedirect();

        // The policy still exists — only the email is off.
        $this->assertDatabaseHas('policies', ['proposal_id' => $proposal->id]);

        Notification::assertNothingSentTo(Notification::route('mail', self::CLIENT_EMAIL));
        $this->assertNoMailLeftTheBuilding();
    }

    private function reviewer(): User
    {
        Role::findOrCreate('CEO', 'web');

        $user = User::factory()->create(['can_access_insurance' => true]);
        $user->assignRole('CEO');

        return $user;
    }

    /**
     * A real insurance proposal, one POST away from becoming a policy.
     *
     * @return array{0: \App\Models\Proposal, 1: \App\Models\ProposalStatus}
     */
    private function makeInsuranceProposalReadyForApproval(?string $startDate = null): array
    {
        DB::table('policy_statuses')->insertOrIgnore(['name' => 'Ativa', 'slug' => 'active']);

        $insuranceTypeId = DB::table('insurance_types')->insertGetId([
            'business_sector_id' => 1,
            'name'               => 'Vida Crédito Habitação',
            'slug'               => 'vida-ch-' . uniqid(),
            'rv_code'            => 'RV01',
        ]);

        $paymentSplittingId = DB::table('payment_splittings')->insertGetId([
            'name' => 'Mensal ' . uniqid(), 'order' => 0, 'rv_code' => 77,
        ]);

        $genderId = DB::table('genders')->insertGetId(['name' => 'Feminino ' . uniqid()]);

        foreach ([
            ['insurance-pending-validation', 'Pendente de Validação'],
            ['insurance-approved', 'Aprovada'],
        ] as [$slug, $name]) {
            if (!\App\Models\ProposalStatus::where('slug', $slug)->exists()) {
                (new \App\Models\ProposalStatus())->forceFill([
                    'slug' => $slug, 'name' => $name, 'business_sector_id' => 1,
                ])->save();
            }
        }

        $pending  = \App\Models\ProposalStatus::where('slug', 'insurance-pending-validation')->first();
        $approved = \App\Models\ProposalStatus::where('slug', 'insurance-approved')->first();

        $proposal = \App\Models\Proposal::create([
            'business_sector_id' => 1,
            'proposal_status_id' => $pending->id,
            'creator_id'         => $this->consultant()->id,
            'stage'              => 'Novo',
            'priority'           => 'media',
        ]);

        $detailsId = DB::table('insurance_proposals')->insertGetId([
            'proposal_id'                => $proposal->id,
            'insurance_type_id'          => $insuranceTypeId,
            'policyholder_first_insured' => true,
            'iban'                       => 'PT50000000000000000000000',
            'payment_splitting_id'       => $paymentSplittingId,
            'start_date'                 => $startDate,
            'created_at'                 => now(),
            'updated_at'                 => now(),
        ]);

        DB::table('policyholders')->insert([
            'name'                    => 'Tomador Teste',
            'taxpayer_number'         => '123456789',
            'citizen_card'            => '12345678',
            'citizen_card_expiration' => '2030-01-01',
            'birth_date'              => '1980-01-01',
            'citizenship'             => 'Portuguesa',
            'gender_id'               => $genderId,
            'email'                   => self::CLIENT_EMAIL,
            'phone_number'            => '912345678',
            'address'                 => 'Rua Teste 1',
            'zip_code'                => '1000-001',
            'marital_status'          => 'Solteiro',
            'profession'              => 'Programadora',
            'weight'                  => '70',
            'height'                  => '170',
            'health_issues'           => 'Nenhum',
            'insurance_proposal_id'   => $detailsId,
            'created_at'              => now(),
            'updated_at'              => now(),
        ]);

        return [$proposal->fresh(), $approved];
    }

    /**
     * The template thanks the consultant by resolving policies.user_id, never by
     * matching a name — that resolution is the part that breaks.
     */
    public function test_template_renders_and_thanks_the_responsible_consultant(): void
    {
        $consultant = $this->consultant();
        $policy = $this->makePolicy($consultant);

        $html = view('emails.notifications.policy-created-client', [
            'data' => [
                'policy_number' => 'RV01/123456',
                'client_name'   => 'Tomador Teste',
            ],
            'relatedModel' => $policy,
            'notifiable'   => null,
        ])->render();

        $this->assertStringContainsString('Tomador Teste', $html);
        $this->assertStringContainsString('RV01/123456', $html);
        $this->assertStringContainsString('Consultora Teste', $html);
        // The Google-review CTA is the whole point of the email.
        $this->assertStringContainsString('g.page/r/CQLkQnd1G_lBEBI/review', $html);

        // Born on-design (LF-268): the branded XD "gold" shell, not a bespoke
        // layout. Asserted so the Package R redesign cannot silently un-style
        // this email — if the shared layout moves, this fails loudly.
        $this->assertStringContainsString('img/email/email-header.png', $html);
        $this->assertStringContainsString('lfimovida', $html);
    }

    /**
     * With no consultant resolvable the email must still render — the thank-you
     * sentence is simply omitted rather than printing an empty name.
     */
    public function test_template_renders_without_a_consultant(): void
    {
        $policy = $this->makePolicy(null, 'RV01/999999');

        $html = view('emails.notifications.policy-created-client', [
            'data'         => ['policy_number' => 'RV01/999999'],
            'relatedModel' => $policy,
            'notifiable'   => null,
        ])->render();

        $this->assertStringContainsString('RV01/999999', $html);
        $this->assertStringNotContainsString('Um agradecimento especial', $html);
    }

    /**
     * The credit-side feedback request must be untouched by this — the card is
     * explicit that the créditos behaviour stays as it is.
     */
    public function test_credit_feedback_type_is_a_separate_type(): void
    {
        $this->seedType();

        $this->assertTrue(EmailNotificationService::isEnabled('policy_created_client'));
        $this->assertFalse(EmailNotificationService::isEnabled('funding_deeded_client'));
    }

    // ---- LF-101130: the start date chosen on the proposal ----------------

    private function approve(\App\Models\Proposal $proposal, \App\Models\ProposalStatus $approved, string $number): void
    {
        $this->actingAs($this->reviewer())
            ->post(route('proposal.review-insurance-specific-post', ['id' => $proposal->id]), [
                'new_status'        => $approved->id,
                'base_api'          => 100,
                'complementary_api' => 0,
                'number'            => $number,
                'notes'             => 'Aprovada em teste.',
            ])
            ->assertRedirect();
    }

    /** @return array{0: string, 1: string} subject and rendered HTML of the client's email */
    private function clientEmailAfterApproval(?string $startDate, string $number): array
    {
        Notification::fake();
        $this->seedType();
        [$proposal, $approved] = $this->makeInsuranceProposalReadyForApproval($startDate);

        $this->approve($proposal, $approved, $number);

        $sent = null;
        Notification::assertSentOnDemand(
            PolicyCreatedClientNotification::class,
            function ($notification, $channels, $notifiable) use (&$sent) {
                $sent = $notification->toMail($notifiable);

                return $notifiable->routes['mail'] === self::CLIENT_EMAIL;
            }
        );

        return [$sent->subject, (string) $sent->render()];
    }

    /**
     * Approved on 23/11 for an insurance starting on 01/12: the client was told
     * «O teu seguro já está ativo… Ficas desde já protegido» eight days early.
     */
    public function test_a_later_start_date_says_the_policy_is_issued_and_when_cover_starts(): void
    {
        $start = now('Europe/Lisbon')->addDays(8);

        [$subject, $html] = $this->clientEmailAfterApproval($start->toDateString(), '700001');

        $this->assertSame('A tua apólice foi emitida — conta-nos como correu', $subject);
        $this->assertStringContainsString(
            'A tua apólice <strong>RV01/700001</strong> já está emitida e o teu seguro começa a <strong>' . $start->format('d/m/Y') . '</strong>. A partir dessa data ficas protegido, e é para isso que cá estamos.',
            $html
        );
        $this->assertStringNotContainsString('já está ativo', $html);
        $this->assertStringNotContainsString('desde já protegido', $html);
    }

    /** Starting today: the email stays as it was. */
    public function test_a_start_date_today_keeps_the_active_wording(): void
    {
        $this->assertActiveWording(now('Europe/Lisbon')->toDateString(), '700002');
    }

    /** Started before the approval (cover already running): the email stays as it was. */
    public function test_an_earlier_start_date_keeps_the_active_wording(): void
    {
        $this->assertActiveWording(now('Europe/Lisbon')->subDays(3)->toDateString(), '700005');
    }

    /** No start date recorded (older proposals): the email stays as it was. */
    public function test_a_missing_start_date_keeps_the_active_wording(): void
    {
        $this->assertActiveWording(null, '700003');
    }

    private function assertActiveWording(?string $startDate, string $number): void
    {
        [$subject, $html] = $this->clientEmailAfterApproval($startDate, $number);

        $this->assertSame('O teu seguro está ativo — conta-nos como correu', $subject);
        $this->assertStringContainsString('O teu seguro já está ativo, com a apólice <strong>RV01/' . $number . '</strong>.', $html);
        $this->assertStringContainsString('Ficas desde já protegido', $html);
        $this->assertStringNotContainsString('já está emitida', $html);
    }

    // ---- LF-101130: the staff «Proposta Aprovada» email ------------------

    private function seedApprovedType(): void
    {
        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'proposal_approved'],
            ['name' => 'Proposta Aprovada', 'description' => 'teste', 'category' => 'proposals', 'is_active' => true]
        );
        EmailNotificationSetting::updateOrCreate(
            ['email_notification_type_id' => $type->id],
            [
                'is_enabled'         => true,
                'recipient_type'     => 'emails',
                'recipient_roles'    => [],
                'recipient_emails'   => ['equipa.teste@example.invalid'],
                'include_supervisor' => false,
                'include_assigned'   => false,
            ]
        );
    }

    /**
     * On an insurance approval the policy is issued in the same click, yet the
     * staff email said «Os próximos passos (emissão da apólice e agendamento)
     * seguem na plataforma.».
     */
    public function test_insurance_approval_email_says_the_policy_was_issued(): void
    {
        Notification::fake();
        $this->seedType();
        $this->seedApprovedType();
        [$proposal, $approved] = $this->makeInsuranceProposalReadyForApproval();

        $this->approve($proposal, $approved, '700004');

        $html = null;
        Notification::assertSentOnDemand(
            \App\Notifications\ProposalApprovedNotification::class,
            function ($notification, $channels, $notifiable) use (&$html) {
                $html = (string) $notification->toMail($notifiable)->render();

                return $notifiable->routes['mail'] === 'equipa.teste@example.invalid';
            }
        );

        $this->assertStringContainsString('A apólice <strong>RV01/700004</strong> já foi emitida.', $html);
        $this->assertStringNotContainsString('Os próximos passos', $html);
    }

    /** Financing approvals send the same email without a policy: unchanged. */
    public function test_approval_email_without_a_policy_keeps_the_next_steps_sentence(): void
    {
        $html = view('emails.notifications.proposal-approved', [
            'data'         => ['proposal_id' => 1, 'proposal_number' => '#1', 'status' => 'Aprovada'],
            'relatedModel' => null,
            'notifiable'   => null,
        ])->render();

        $this->assertStringContainsString('Os próximos passos (emissão da apólice e agendamento) seguem na plataforma.', $html);
        $this->assertStringNotContainsString('já foi emitida', $html);
    }
}

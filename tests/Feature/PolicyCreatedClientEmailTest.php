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
use Illuminate\Support\Facades\DB;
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
     */
    public function test_nothing_is_sent_when_the_type_is_disabled(): void
    {
        Notification::fake();
        $this->seedType(false);
        $policy = $this->makePolicy($this->consultant());

        $this->assertFalse(EmailNotificationService::isEnabled('policy_created_client'));

        EmailNotificationService::send('policy_created_client', [
            'policy_number' => $policy->number,
        ], $policy, self::CLIENT_EMAIL);

        Notification::assertNothingSent();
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
}

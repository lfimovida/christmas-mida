<?php

namespace Tests\Feature;

use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\Lead;
use App\Models\User;
use App\Notifications\LeadWantsContactNotification;
use App\Notifications\NewLeadCreatedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100369 D13 — avisos de uma simulação pública.
 *
 * Medido no DEV a 27/09: cada pedido de contacto dava DUAS notificações por
 * destinatário («Nova Lead Criada» + «Cliente Quer Ser Contactado»), e a
 * «Nova Lead Criada» saía também quando o pedido só se fundia numa lead já
 * aberta (a mesma lead recebeu-a 4 vezes). Regras daqui para a frente:
 *   - «Nova Lead Criada» (o aviso geral) só quando a lead nasce;
 *   - um pedido → no máximo uma notificação por pessoa;
 *   - quem recebe cada tipo continua a ser o que as Definições de Email dizem.
 */
class LeadNotificationDedupeTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '912 000 111';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'MarketingDirector', 'Consultant', 'OperationsDirector', 'NationalCoordinator'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        Http::fake([
            '*authentication/authenticate*' => Http::response(['token' => 'fake-token'], 200),
            '*' => Http::response(['sucesso' => true, 'premioTotalAnual' => 123.45, 'premiumTotal' => 123.45], 200),
        ]);
    }

    private function notificationType(string $key, array $roles): void
    {
        $type = EmailNotificationType::create([
            'key' => $key,
            'name' => $key,
            'category' => 'leads',
            'is_active' => true,
        ]);
        EmailNotificationSetting::create([
            'email_notification_type_id' => $type->id,
            'is_enabled' => true,
            'recipient_type' => 'roles',
            'recipient_roles' => $roles,
            'recipient_emails' => [],
            'user_related_field' => null,
        ]);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /** A public Vida Pleno quote; the contact (if any) goes in the same POST. */
    private function simulate(array $contact = []): string
    {
        return $this->postJson(route('simulate-vp-public'), array_merge([
            'numberOfInsurances' => 1,
            'birthDay1Insurance' => '1980-05-01',
            'capital' => 150000,
            'deadLine' => 30,
        ], $contact))->assertOk()->json('simulation_token');
    }

    private function askForContact(string $token, string $email): void
    {
        $this->postJson(route('simulations.update-contact', $token), [
            'wants_contact' => true,
            'email' => $email,
            'phone' => self::PHONE,
        ])->assertOk();
    }

    public function test_a_contact_request_that_creates_the_lead_notifies_each_person_once(): void
    {
        $this->notificationType('new_lead_created', ['MarketingDirector']);
        $this->notificationType('lead_wants_contact', ['MarketingDirector']);
        $marketing = $this->user('MarketingDirector');

        $token = $this->simulate();
        Notification::fake();
        $this->askForContact($token, 'primeiro-pedido@invalid.example');

        $this->assertSame(1, Lead::count(), 'âncora: o pedido criou a lead');
        Notification::assertSentToTimes($marketing, LeadWantsContactNotification::class, 1);
        Notification::assertNotSentTo($marketing, NewLeadCreatedNotification::class);
    }

    public function test_a_contact_request_merged_into_an_open_lead_is_not_a_new_lead(): void
    {
        $this->notificationType('new_lead_created', ['MarketingDirector']);
        $this->notificationType('lead_wants_contact', ['MarketingDirector']);
        $marketing = $this->user('MarketingDirector');

        $this->askForContact($this->simulate(), 'primeiro@invalid.example');
        $second = $this->simulate();

        Notification::fake();
        $this->askForContact($second, 'primeiro@invalid.example');

        $this->assertSame(1, Lead::count(), 'âncora: o segundo pedido fundiu-se na mesma lead (os dois contactos coincidem, LF-100637)');
        Notification::assertSentToTimes($marketing, LeadWantsContactNotification::class, 1);
        Notification::assertNotSentTo($marketing, NewLeadCreatedNotification::class);
    }

    public function test_a_contact_request_merged_into_an_unassigned_lead_still_announces_it_to_those_not_otherwise_told(): void
    {
        // M2 (André): lead aberta sem consultor → «Nova Lead» sai outra vez;
        // o Marketing já recebe «Quer ser contactado», por isso não duplica.
        $this->notificationType('new_lead_created', ['CEO', 'MarketingDirector']);
        $this->notificationType('lead_wants_contact', ['MarketingDirector']);
        $ceo = $this->user('CEO');
        $marketing = $this->user('MarketingDirector');

        $this->askForContact($this->simulate(), 'primeiro@invalid.example');
        $second = $this->simulate();

        Notification::fake();
        $this->askForContact($second, 'primeiro@invalid.example');

        $this->assertSame(1, Lead::count(), 'âncora: fundiu-se na mesma lead');
        Notification::assertSentToTimes($ceo, NewLeadCreatedNotification::class, 1);
        Notification::assertSentToTimes($marketing, LeadWantsContactNotification::class, 1);
        Notification::assertNotSentTo($marketing, NewLeadCreatedNotification::class);
    }

    /** LF-100637 — o estado por confirmar vem da linha da simulação. */
    public function test_a_contactless_flip_after_an_unconfirmed_quote_sends_no_unflagged_alert(): void
    {
        $this->notificationType('lead_wants_contact', ['MarketingDirector']);
        $marketing = $this->user('MarketingDirector');

        $this->askForContact($this->simulate(), 'primeiro@invalid.example');
        $token = $this->simulate(['email' => 'outro@invalid.example', 'phone' => self::PHONE]);
        $this->assertNotNull(\App\Models\Simulation::where('public_token', $token)->sole()->unconfirmed_lead_id, 'âncora: passo 1 por confirmar');

        Notification::fake();
        $this->postJson(route('simulations.update-contact', $token), ['wants_contact' => true])->assertOk();

        $this->assertTrue(\App\Models\Simulation::where('public_token', $token)->sole()->wants_contact);
        Notification::assertNotSentTo($marketing, LeadWantsContactNotification::class);
    }

    public function test_who_gets_each_type_does_not_change(): void
    {
        // «Nova Lead» vai ao CEO e ao Marketing; «Quer ser contactado» só ao
        // Marketing. O CEO não recebe o segundo, por isso continua a receber
        // o primeiro; o Marketing recebe um só.
        $this->notificationType('new_lead_created', ['CEO', 'MarketingDirector']);
        $this->notificationType('lead_wants_contact', ['MarketingDirector']);
        $ceo = $this->user('CEO');
        $marketing = $this->user('MarketingDirector');

        $token = $this->simulate();
        Notification::fake();
        $this->askForContact($token, 'terceiro@invalid.example');

        Notification::assertSentToTimes($ceo, NewLeadCreatedNotification::class, 1);
        Notification::assertNotSentTo($ceo, LeadWantsContactNotification::class);
        Notification::assertSentToTimes($marketing, LeadWantsContactNotification::class, 1);
        Notification::assertNotSentTo($marketing, NewLeadCreatedNotification::class);
    }

    public function test_a_quote_with_contact_announces_a_new_lead(): void
    {
        $this->notificationType('new_lead_created', ['MarketingDirector']);
        $marketing = $this->user('MarketingDirector');

        Notification::fake();
        $this->simulate(['email' => 'quarto@invalid.example', 'phone' => self::PHONE]);
        Notification::assertSentToTimes($marketing, NewLeadCreatedNotification::class, 1);
    }

    public function test_a_quote_merged_into_an_unassigned_open_lead_announces_a_new_lead_again(): void
    {
        // M2 (André): sem consultor, o aviso geral continua a sair, como na main.
        $this->notificationType('new_lead_created', ['MarketingDirector']);
        $marketing = $this->user('MarketingDirector');

        $this->simulate(['email' => 'quarto@invalid.example', 'phone' => self::PHONE]);

        Notification::fake();
        $this->simulate(['email' => 'quinto@invalid.example', 'phone' => self::PHONE]);
        $this->assertSame(1, Lead::count(), 'âncora: fundiu-se na lead do primeiro pedido');
        $this->assertNull(Lead::first()->assigned_consultant_id, 'âncora: sem consultor');
        Notification::assertSentToTimes($marketing, NewLeadCreatedNotification::class, 1);
    }

    public function test_a_quote_merged_into_an_assigned_open_lead_only_tells_the_assignee(): void
    {
        $this->notificationType('new_lead_created', ['MarketingDirector', 'Consultant']);
        $marketing = $this->user('MarketingDirector');
        $consultant = $this->user('Consultant');

        $this->simulate(['email' => 'quarto@invalid.example', 'phone' => self::PHONE]);
        Lead::first()->forceFill(['assigned_consultant_id' => $consultant->id])->save();

        Notification::fake();
        $this->simulate(['email' => 'quinto@invalid.example', 'phone' => self::PHONE]);
        $this->assertSame(1, Lead::count(), 'âncora: fundiu-se na lead do primeiro pedido');
        Notification::assertNotSentTo($marketing, NewLeadCreatedNotification::class);
        Notification::assertSentToTimes($consultant, NewLeadCreatedNotification::class, 1);
    }
}

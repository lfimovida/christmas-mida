<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\GeneralSetting;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Services\WhatsAppService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The «Envio por WhatsApp» switch on /admin/definicoes-email (LF-152), which
 * replaced the WHATSAPP_ENABLED env var. What it does to the send paths is
 * proven in WhatsAppInertByDefaultTest (templates) and WhatsAppReplyTest /
 * WhatsAppFreeTextContractTest (free text); this file covers the switch itself:
 * who can flip it, what it records, and that inbound keeps flowing while off.
 */
class WhatsAppToggleSettingTest extends TestCase
{
    use RefreshDatabase;

    private const APP_SECRET = 'test-app-secret';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        foreach (['CEO', 'Consultant'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /**
     * The channel ships OFF, and so does every type that could carry it.
     *
     * An environment without Meta credentials cannot send anything, so a switch
     * reading "ligado" there described a channel that did not work — next to
     * eight selectors reading "Email", which is what actually decided the
     * outcome. Turning it on is now the one deliberate act.
     */
    public function test_the_switch_ships_off_and_nothing_claims_otherwise(): void
    {
        $this->assertFalse(WhatsAppService::enabled());
        $this->assertNull(GeneralSetting::getValue('whatsapp_enabled_changed_by'));

        $this->seedTypes();
        foreach (array_keys(config('services.whatsapp.templates')) as $key) {
            $this->assertNotSame('both', $this->channelOf($key), "o tipo {$key} promete WhatsApp com o canal desligado");
        }
    }

    public function test_the_ceo_turns_it_off_and_the_page_says_who_and_when(): void
    {
        $ceo = $this->makeUser('CEO');
        // Ships off, so there is something to turn OFF only after turning it on.
        $this->actingAs($ceo)->put(route('admin.email-settings.whatsapp'), ['enabled' => true]);

        $this->actingAs($ceo)
            ->put(route('admin.email-settings.whatsapp'), ['enabled' => false])
            ->assertRedirect()
            ->assertSessionHas('success', 'Envio por WhatsApp desligado — os avisos ao cliente voltam a sair só por email.');

        $this->assertFalse(WhatsAppService::enabled());
        $this->assertSame($ceo->id, GeneralSetting::getValue('whatsapp_enabled_changed_by'));

        $this->actingAs($ceo)
            ->get(route('admin.email-settings.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Admin/EmailSettings')
                ->where('whatsapp.enabled', false)
                ->where('whatsapp.changed_by_name', $ceo->name)
                ->where('whatsapp.changed_at', fn ($at) => is_string($at) && $at !== ''));

        $this->actingAs($ceo)
            ->put(route('admin.email-settings.whatsapp'), ['enabled' => true])
            ->assertSessionHas('success', 'Envio por WhatsApp ligado — os avisos ao cliente passam a sair por email e WhatsApp.');

        $this->assertTrue(WhatsAppService::enabled());
    }

    /** The page never showed a "last changed by" for the seeded row. */
    public function test_nothing_is_attributed_before_anyone_changes_it(): void
    {
        $this->actingAs($this->makeUser('CEO'))
            ->get(route('admin.email-settings.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('whatsapp.enabled', false)
                ->where('whatsapp.changed_by_name', null)
                ->where('whatsapp.changed_at', null));
    }

    public function test_someone_without_access_cannot_flip_it(): void
    {
        $this->actingAs($this->makeUser('Consultant'))
            ->put(route('admin.email-settings.whatsapp'), ['enabled' => true])
            ->assertRedirect(route('homepage'));

        $this->assertFalse(WhatsAppService::enabled());
        $this->assertNull(GeneralSetting::getValue('whatsapp_enabled_changed_by'));
    }

    /** PUT /{id} is declared in the same group; "whatsapp" must not reach it as an id. */
    public function test_the_route_is_not_captured_by_the_notification_update(): void
    {
        $this->assertSame(
            url('/admin/definicoes-email/whatsapp'),
            route('admin.email-settings.whatsapp')
        );

        $this->actingAs($this->makeUser('CEO'))
            ->put('/admin/definicoes-email/whatsapp', ['enabled' => false])
            ->assertSessionHasNoErrors();

        $this->assertFalse(WhatsAppService::enabled());
    }

    public function test_inbound_messages_are_still_recorded_while_it_is_off(): void
    {
        GeneralSetting::setValue('whatsapp_enabled', false);
        config(['services.whatsapp.app_secret' => self::APP_SECRET]);
        $holder = $this->makeHolder('912 345 678');

        $json = json_encode(['object' => 'whatsapp_business_account', 'entry' => [[
            'id' => '123', 'changes' => [[
                'field' => 'messages',
                'value' => ['messaging_product' => 'whatsapp', 'messages' => [[
                    'from' => '351912345678', 'id' => 'wamid.IN1',
                    'timestamp' => (string) now()->timestamp,
                    'type' => 'text', 'text' => ['body' => 'Olá, já enviei os documentos.'],
                ]]],
            ]],
        ]]]);

        $this->call('POST', '/webhooks/whatsapp', [], [], [], [
            'HTTP_X-HUB-SIGNATURE-256' => 'sha256=' . hash_hmac('sha256', $json, self::APP_SECRET),
            'CONTENT_TYPE'             => 'application/json',
        ], $json)->assertOk();

        $this->assertSame(1, WhatsAppMessage::where('direction', 'inbound')
            ->where('account_holder_id', $holder->id)
            ->count());
    }

    private function makeHolder(string $phone): AccountHolder
    {
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $this->makeUser('Consultant')->id,
            'stage'              => 'Em Análise',
            'priority'           => 'media',
        ]);
        $funding = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'requested_capital' => 150000.00,
            'financing_type'    => 'Nova Aquisição',
        ]);

        $holder = new AccountHolder();
        $holder->name = 'Titular de Teste';
        $holder->email = 'titular@test.local';
        $holder->phone_number = $phone;
        $holder->funding_proposal_id = $funding->id;
        $holder->first_holder = true;
        $holder->save();

        return $holder;
    }

    // ---- LF-152: one decision instead of nine ----------------------------

    /** Every type that HAS a template, and only those. */
    private function seedTypes(): void
    {
        foreach (array_keys(config('services.whatsapp.templates')) as $key) {
            $type = EmailNotificationType::updateOrCreate(
                ['key' => $key],
                ['name' => $key, 'category' => 'financing', 'is_active' => true]
            );
            EmailNotificationSetting::updateOrCreate(
                ['email_notification_type_id' => $type->id],
                ['is_enabled' => true, 'channel' => 'email', 'recipient_type' => 'roles']
            );
        }

        // An internal alert with no Meta template — it must never be re-routed.
        $internal = EmailNotificationType::updateOrCreate(
            ['key' => 'whatsapp_client_replied'],
            ['name' => 'Cliente respondeu por WhatsApp', 'category' => 'financing', 'is_active' => true]
        );
        EmailNotificationSetting::updateOrCreate(
            ['email_notification_type_id' => $internal->id],
            ['is_enabled' => true, 'channel' => 'email', 'recipient_type' => 'roles']
        );
    }

    private function channelOf(string $key): ?string
    {
        return EmailNotificationType::where('key', $key)->first()?->setting?->channel;
    }

    /**
     * Turning the channel on routes every capable type through it. Before this,
     * an admin had to flip eight selectors by hand after flipping the switch —
     * and a forgotten one fails silently: it simply never sends.
     */
    public function test_turning_it_on_routes_every_capable_type_through_whatsapp(): void
    {
        $this->seedTypes();

        $this->actingAs($this->makeUser('CEO'))
            ->put(route('admin.email-settings.whatsapp'), ['enabled' => true])
            ->assertRedirect();

        foreach (array_keys(config('services.whatsapp.templates')) as $key) {
            $this->assertSame('both', $this->channelOf($key), "o tipo {$key} ficou por ligar");
        }
    }

    /** And turning it off stops the page from promising an envio that cannot happen. */
    public function test_turning_it_off_puts_every_capable_type_back_on_email(): void
    {
        $this->seedTypes();
        $ceo = $this->makeUser('CEO');
        $this->actingAs($ceo)->put(route('admin.email-settings.whatsapp'), ['enabled' => true]);

        $this->actingAs($ceo)
            ->put(route('admin.email-settings.whatsapp'), ['enabled' => false])
            ->assertRedirect();

        foreach (array_keys(config('services.whatsapp.templates')) as $key) {
            $this->assertSame('email', $this->channelOf($key), "o tipo {$key} ficou a prometer WhatsApp");
        }
    }

    /**
     * A type without a Meta template is not a client message and must be left
     * alone — routing the internal "the client replied" alert through WhatsApp
     * would try to send the team's own alert to the client's phone.
     */
    public function test_a_type_without_a_template_is_never_re_routed(): void
    {
        $this->seedTypes();

        $this->actingAs($this->makeUser('CEO'))
            ->put(route('admin.email-settings.whatsapp'), ['enabled' => true]);

        $this->assertSame('email', $this->channelOf('whatsapp_client_replied'));
    }
}

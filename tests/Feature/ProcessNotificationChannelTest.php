<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\FundingProposal;
use App\Models\ProcessNote;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\WhatsAppService;
use App\Support\ProcessNotificationChannels;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * LF-1164 — o canal das notificações automáticas ao cliente, por processo.
 *
 * A GC escolhe «Email» ou «Email + WhatsApp»; a escolha só pode TIRAR o
 * WhatsApp (o consentimento do titular, o interruptor e o canal do tipo
 * continuam a mandar), e todas as notificações automáticas passam pelo mesmo
 * ponto: WhatsAppService::sendToHolder → ProcessNotificationChannels.
 */
class ProcessNotificationChannelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        \App\Models\GeneralSetting::updateOrCreate(
            ['key' => 'whatsapp_enabled'],
            ['value' => 'true', 'type' => 'boolean']
        );

        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.OK']]], 200)]);

        config([
            'services.whatsapp.phone_number_id' => '109876543210987',
            'services.whatsapp.token' => 'EAAtest-access-token',
            'services.whatsapp.language' => 'pt_PT',
        ]);

        $this->seed(RolesSeeder::class);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->seed(FundingRequiredDocumentsSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);

        foreach (array_keys(config('services.whatsapp.templates')) as $key) {
            $type = EmailNotificationType::where('key', $key)->first();
            if ($type) {
                EmailNotificationSetting::updateOrCreate(
                    ['email_notification_type_id' => $type->id],
                    [
                        'is_enabled' => true,
                        'channel' => 'both',
                        'recipient_type' => 'user_related',
                        'user_related_field' => 'form_email',
                    ]
                );
            }
        }
    }

    private function makeStatus(): ProposalStatus
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug' => 'funding-pending-validation', 'name' => 'Pendente', 'business_sector_id' => 2,
            ])->save();
        }

        return $status;
    }

    /** @return array{0: Proposal, 1: AccountHolder, 2: User} */
    private function makeProcess(bool $optIn = true, string $stage = 'RGPD enviado'): array
    {
        $manager = tap(User::factory()->create())->assignRole('CreditManager');

        $proposal = Proposal::create([
            'business_sector_id' => 2, 'proposal_status_id' => $this->makeStatus()->id,
            'creator_id' => $manager->id, 'stage' => $stage,
            'priority' => 'media', 'number' => '9100',
        ]);
        $details = FundingProposal::create([
            'proposal_id' => $proposal->id, 'financing_type' => 'Nova Aquisição',
            'requested_capital' => 100000,
        ]);
        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id, 'name' => 'Joana Martins',
            'email' => 'joana@teste.pt', 'phone_number' => '912345678', 'nif' => '245678913',
            'whatsapp_opt_in' => $optIn, 'first_holder' => true,
        ]);
        $holder->save();

        return [$proposal->fresh(), $holder->fresh(), $manager];
    }

    private function resendRgpd(User $user, Proposal $proposal, AccountHolder $holder)
    {
        return $this->actingAs($user)->post(route('process.holder.rgpd-resend', [
            'proposalId' => $proposal->id, 'holderId' => $holder->id,
        ]));
    }

    private function choose(User $user, Proposal $proposal, string $channel)
    {
        return $this->actingAs($user)->put(
            route('process.notification-channel.update', $proposal->id),
            ['channel' => $channel]
        );
    }

    // ---- A decisão única -----------------------------------------------------

    public function test_without_a_choice_the_process_keeps_email_and_whatsapp(): void
    {
        [$proposal, $holder, $manager] = $this->makeProcess();

        $this->assertNull($proposal->client_notification_channel);
        $this->assertSame(['email' => true, 'whatsapp' => true], ProcessNotificationChannels::for($proposal));

        $this->resendRgpd($manager, $proposal, $holder)->assertSessionHasNoErrors();

        $this->assertDatabaseHas('whatsapp_messages', [
            'proposal_id' => $proposal->id, 'type_key' => 'rgpd_consent_request', 'status' => 'sent',
        ]);
    }

    public function test_email_only_stops_every_automatic_whatsapp_even_with_consent(): void
    {
        [$proposal, $holder, $manager] = $this->makeProcess();

        $this->choose($manager, $proposal, ProcessNotificationChannels::EMAIL)->assertSessionHasNoErrors();
        $proposal->refresh();

        $this->assertSame('email', $proposal->client_notification_channel);
        $this->assertSame(['email' => true, 'whatsapp' => false], ProcessNotificationChannels::for($proposal));

        $this->resendRgpd($manager, $proposal, $holder)->assertSessionHasNoErrors();

        $this->assertDatabaseCount('whatsapp_messages', 0);
        Http::assertNothingSent();

        // O ponto único: qualquer notificação automática (o lembrete do
        // agendador, o pedido de documentos…) passa por sendToHolder.
        $this->assertNull(WhatsAppService::sendToHolder($holder, $proposal, 'funding_documents_request', ['Joana', 'x'], 'body'));
        $this->assertDatabaseCount('whatsapp_messages', 0);
    }

    public function test_the_preview_says_email_only_because_of_the_process_choice(): void
    {
        [$proposal, $holder, $manager] = $this->makeProcess();
        $this->assertTrue(WhatsAppService::deliveryPreviewFor('rgpd_consent_request', $holder)['whatsapp']);

        $this->choose($manager, $proposal, ProcessNotificationChannels::EMAIL);

        // Com e sem o processo passado: o titular leva ao processo.
        $this->assertSame(
            ['whatsapp' => false, 'reason' => 'process_email_only'],
            WhatsAppService::deliveryPreviewFor('rgpd_consent_request', $holder->fresh())
        );
        $this->assertSame(
            ['whatsapp' => false, 'reason' => 'process_email_only'],
            WhatsAppService::deliveryPreviewFor('rgpd_consent_request', $holder->fresh(), $proposal->fresh())
        );
    }

    public function test_a_partially_selected_process_is_read_from_the_database(): void
    {
        [$proposal, $holder] = $this->makeProcess();
        Proposal::whereKey($proposal->id)->update(['client_notification_channel' => 'email']);

        $partial = Proposal::select('id', 'number', 'creator_id')->find($proposal->id);

        $this->assertFalse(ProcessNotificationChannels::allowsWhatsApp($partial));
    }

    public function test_choosing_whatsapp_never_overrides_the_holders_consent(): void
    {
        [$proposal, $holder, $manager] = $this->makeProcess();
        $this->choose($manager, $proposal, ProcessNotificationChannels::EMAIL_WHATSAPP)->assertSessionHasNoErrors();

        // O titular retira a autorização depois da escolha.
        $holder->forceFill(['whatsapp_opt_in' => false])->save();
        $proposal->refresh();

        $this->resendRgpd($manager, $proposal, $holder->fresh())->assertSessionHasNoErrors();
        $this->assertDatabaseCount('whatsapp_messages', 0);

        $state = ProcessNotificationChannels::stateFor($proposal, true);
        $this->assertSame('email_whatsapp', $state['choice']);
        $this->assertSame('no_consent', $state['whatsapp_blocked_reason']);
        $this->assertSame('email', $state['effective']);
    }

    public function test_whatsapp_cannot_be_chosen_without_consent_or_with_the_channel_off(): void
    {
        [$proposal, , $manager] = $this->makeProcess(optIn: false);
        $this->choose($manager, $proposal, ProcessNotificationChannels::EMAIL);

        $this->choose($manager, $proposal, ProcessNotificationChannels::EMAIL_WHATSAPP)
            ->assertSessionHasErrors('channel');
        $this->assertSame('email', $proposal->fresh()->client_notification_channel);
        $this->assertSame('no_consent', ProcessNotificationChannels::stateFor($proposal->fresh(), true)['whatsapp_blocked_reason']);

        [$other, , $otherManager] = $this->makeProcess();
        \App\Models\GeneralSetting::where('key', 'whatsapp_enabled')->update(['value' => 'false']);
        \Illuminate\Support\Facades\Cache::flush();
        $this->choose($otherManager, $other, ProcessNotificationChannels::EMAIL)->assertSessionHasNoErrors();
        $this->choose($otherManager, $other, ProcessNotificationChannels::EMAIL_WHATSAPP)
            ->assertSessionHasErrors('channel');
        $this->assertSame('whatsapp_off', ProcessNotificationChannels::stateFor($other->fresh(), true)['whatsapp_blocked_reason']);
    }

    public function test_an_unknown_channel_is_refused(): void
    {
        [$proposal, , $manager] = $this->makeProcess();

        $this->choose($manager, $proposal, 'whatsapp')->assertSessionHasErrors('channel');
        $this->choose($manager, $proposal, 'sms')->assertSessionHasErrors('channel');

        $this->assertNull($proposal->fresh()->client_notification_channel);
    }

    // ---- Quem escolhe, e o rasto -----------------------------------------------

    public function test_the_change_is_recorded_with_who_and_a_process_note(): void
    {
        [$proposal, , $manager] = $this->makeProcess();

        $this->choose($manager, $proposal, ProcessNotificationChannels::EMAIL)->assertSessionHasNoErrors();
        $proposal->refresh();

        $this->assertSame($manager->id, (int) $proposal->client_notification_channel_set_by);
        $this->assertNotNull($proposal->client_notification_channel_set_at);
        $this->assertTrue(ProcessNote::where('proposal_id', $proposal->id)
            ->where('note', 'like', 'Canal das notificações automáticas ao cliente: Email (%')
            ->exists());

        $state = ProcessNotificationChannels::stateFor($proposal, true);
        $this->assertSame($manager->name, $state['set_by']);
        $this->assertFalse($state['is_default']);
    }

    public function test_a_consultant_cannot_change_the_channel(): void
    {
        [$proposal, , $manager] = $this->makeProcess();
        $consultant = tap(User::factory()->create())->assignRole('Consultant');
        $proposal->forceFill(['creator_id' => $consultant->id])->save();

        $this->choose($consultant, $proposal, ProcessNotificationChannels::EMAIL)->assertForbidden();

        $this->assertNull($proposal->fresh()->client_notification_channel);
    }

    public function test_a_gc_outside_the_process_scope_cannot_change_the_channel(): void
    {
        [$proposal] = $this->makeProcess();
        $gc = tap(User::factory()->create())->assignRole('CreditTeamManager');

        $this->choose($gc, $proposal, ProcessNotificationChannels::EMAIL)->assertForbidden();

        $this->assertNull($proposal->fresh()->client_notification_channel);
    }

    public function test_a_withdrawn_process_cannot_be_changed(): void
    {
        [$proposal, , $manager] = $this->makeProcess(stage: 'Recusado RGPD');

        $this->choose($manager, $proposal, ProcessNotificationChannels::EMAIL)->assertForbidden();

        $this->assertNull($proposal->fresh()->client_notification_channel);
    }

    public function test_the_detail_page_carries_the_channel_state(): void
    {
        [$proposal, , $manager] = $this->makeProcess();

        $this->actingAs($manager)
            ->get(route('process.detail', ['processId' => $proposal->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('notificationChannel.choice', 'email_whatsapp')
                ->where('notificationChannel.effective', 'email_whatsapp')
                ->where('notificationChannel.whatsapp_blocked_reason', null)
                ->where('notificationChannel.can_edit', true)
                ->where('permissions.canChooseNotificationChannel', true));
    }
}

<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\EmailNotificationSetting;
use App\Models\EmailNotificationType;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Notifications\WhatsappClientRepliedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-152 — a client's WhatsApp message wakes somebody up.
 *
 * Why this exists at all: Meta only allows a free-text answer for **24 hours**
 * after the client writes. Before this, an inbound message was stored and
 * nothing else — it sat in the process until somebody opened the page for an
 * unrelated reason, and a question arriving on a Friday evening was unanswerable
 * on that channel by Monday. The alert is not a convenience; it is what makes
 * the inbound half of the channel usable.
 *
 * What these tests pin:
 *   • both people who act on the process are told, and nobody else;
 *   • the deadline travels WITH the alert, as an absolute time — "24 hours" is
 *     useless to whoever reads the email tomorrow morning;
 *   • the switch in Definições de Email really switches it off;
 *   • and a failure to notify NEVER costs us the client's message, because a
 *     throw inside the webhook makes Meta retry the whole delivery.
 */
class WhatsAppInboundAlertTest extends TestCase
{
    use RefreshDatabase;

    private const APP_SECRET = 'test-app-secret';

    protected function setUp(): void
    {
        parent::setUp();

        // The channel ships OFF (2026_09_24_120000): every test that exercises a
        // send has to turn it on, exactly as an admin does.
        \App\Models\GeneralSetting::updateOrCreate(
            ['key' => 'whatsapp_enabled'],
            ['value' => 'true', 'type' => 'boolean']
        );

        config(['services.whatsapp.app_secret' => self::APP_SECRET]);

        foreach (['Consultant', 'CreditManager'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        $type = EmailNotificationType::updateOrCreate(
            ['key' => 'whatsapp_client_replied'],
            ['name' => 'Cliente respondeu por WhatsApp', 'category' => 'financing', 'is_active' => true]
        );
        EmailNotificationSetting::updateOrCreate(
            ['email_notification_type_id' => $type->id],
            ['is_enabled' => true, 'recipient_type' => 'roles', 'recipient_roles' => [], 'include_credit_manager' => true]
        );
    }

    /** @return array{0: Proposal, 1: AccountHolder, 2: User, 3: User} */
    private function makeProcess(bool $withCreditManager = true, bool $withAssignee = true): array
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $creator = tap(User::factory()->create(['name' => 'Consultor Criador']))->assignRole('Consultant');
        $assignee = tap(User::factory()->create(['name' => 'Consultor Responsável']))->assignRole('Consultant');
        $gc = tap(User::factory()->create(['name' => 'Gestora de Crédito']))->assignRole('CreditManager');

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $creator->id,
            'stage'              => 'Em Análise',
            'priority'           => 'media',
        ]);
        $proposal->forceFill([
            'number'            => '5099',
            'assigned_id'       => $withAssignee ? $assignee->id : null,
            'credit_manager_id' => $withCreditManager ? $gc->id : null,
        ])->save();

        $funding = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'requested_capital' => 150000.00,
            'financing_type'    => 'Nova Aquisição',
        ]);

        $holder = new AccountHolder();
        $holder->forceFill([
            'funding_proposal_id' => $funding->id,
            'name'                => 'Ana Ferreira',
            'email'               => 'ana@teste.pt',
            'phone_number'        => '912 345 678',
            'first_holder'        => true,
        ])->save();

        return [$proposal->fresh(), $holder, $gc, $withAssignee ? $assignee : $creator];
    }

    private function postInbound(string $body = 'Bom dia, já enviei tudo?')
    {
        $payload = ['object' => 'whatsapp_business_account', 'entry' => [[
            'id' => '123', 'changes' => [[
                'field' => 'messages',
                'value' => ['messaging_product' => 'whatsapp', 'messages' => [[
                    'from'      => '351912345678',
                    'id'        => 'wamid.IN-' . uniqid(),
                    'timestamp' => (string) now()->timestamp,
                    'type'      => 'text',
                    'text'      => ['body' => $body],
                ]]],
            ]],
        ]]];

        $json = json_encode($payload);

        return $this->call('POST', '/webhooks/whatsapp', [], [], [], [
            'HTTP_X-HUB-SIGNATURE-256' => 'sha256=' . hash_hmac('sha256', $json, self::APP_SECRET),
            'CONTENT_TYPE'             => 'application/json',
        ], $json);
    }

    // -----------------------------------------------------------------

    public function test_the_credit_manager_and_the_responsible_consultant_are_alerted(): void
    {
        Notification::fake();
        [, , $gc, $consultant] = $this->makeProcess();

        $this->postInbound()->assertOk();

        Notification::assertSentTo($gc, WhatsappClientRepliedNotification::class);
        Notification::assertSentTo($consultant, WhatsappClientRepliedNotification::class);
        Notification::assertCount(2);
    }

    /**
     * "Consultor responsável" means the ASSIGNEE, falling back to the creator —
     * the same definition the rest of the app uses (Proposal::responsibleConsultant).
     * A reassigned process must not keep alerting whoever opened it.
     */
    public function test_the_creator_is_not_alerted_once_somebody_else_is_responsible(): void
    {
        Notification::fake();
        [$proposal, , , $assignee] = $this->makeProcess();
        $creator = User::find($proposal->creator_id);

        $this->postInbound()->assertOk();

        Notification::assertSentTo($assignee, WhatsappClientRepliedNotification::class);
        Notification::assertNotSentTo($creator, WhatsappClientRepliedNotification::class);
    }

    /** No GC assigned yet is the normal state of a young process; the consultant still hears. */
    public function test_a_process_without_a_credit_manager_still_alerts_the_consultant(): void
    {
        Notification::fake();
        [, , , $consultant] = $this->makeProcess(withCreditManager: false);

        $this->postInbound()->assertOk();

        Notification::assertSentTo($consultant, WhatsappClientRepliedNotification::class);
        Notification::assertCount(1);
    }

    /** One person in both roles is one alert, not two. */
    public function test_the_same_person_in_both_roles_is_alerted_once(): void
    {
        Notification::fake();
        [$proposal, , $gc] = $this->makeProcess();
        $proposal->forceFill(['assigned_id' => $gc->id])->save();

        $this->postInbound()->assertOk();

        Notification::assertSentToTimes($gc, WhatsappClientRepliedNotification::class, 1);
        Notification::assertCount(1);
    }

    /**
     * The deadline is the payload's reason to exist: an alert that says "the
     * client wrote" without saying until when is an alert you cannot act on.
     */
    public function test_the_alert_carries_the_absolute_reply_deadline(): void
    {
        Notification::fake();
        [, , $gc] = $this->makeProcess();

        $this->postInbound('Falta alguma coisa?')->assertOk();

        Notification::assertSentTo($gc, WhatsappClientRepliedNotification::class, function ($notification) {
            // LF-1462: the EMAIL keeps its text (logData); the bell's toArray() never has it.
            $data = $notification->logData();

            return ($data['reply_until'] ?? null) === now()->addHours(24)->format('d-m-Y H:i')
                && ($data['proposal_number'] ?? null) === '5099'
                && ($data['client_name'] ?? null) === 'Ana Ferreira'
                && str_contains($data['message'] ?? '', 'Falta alguma coisa?');
        });
    }

    /** The switch in Definições de Email is the switch. */
    public function test_nobody_is_alerted_when_the_type_is_disabled(): void
    {
        Notification::fake();
        $type = EmailNotificationType::where('key', 'whatsapp_client_replied')->first();
        EmailNotificationSetting::where('email_notification_type_id', $type->id)->update(['is_enabled' => false]);

        $this->makeProcess();
        $this->postInbound()->assertOk();

        Notification::assertNothingSent();
        // …and the message itself is still recorded.
        $this->assertDatabaseHas('whatsapp_messages', ['direction' => 'inbound']);
    }

    /**
     * The message survives a broken alert. A throw inside the webhook makes Meta
     * retry the whole delivery, which would duplicate nothing (the wamid is
     * idempotent) but would hide a real failure behind a retry loop.
     */
    public function test_a_failing_alert_does_not_cost_us_the_message(): void
    {
        [, , $gc] = $this->makeProcess();
        // A type row that names a class which does not exist is the cheapest way
        // to make the notification leg throw without touching the transport.
        EmailNotificationType::where('key', 'whatsapp_client_replied')->update(['key' => 'whatsapp_client_replied_x']);

        $this->postInbound()->assertOk();

        $this->assertDatabaseHas('whatsapp_messages', [
            'direction' => 'inbound',
            'body'      => 'Bom dia, já enviei tudo?',
        ]);
    }
}

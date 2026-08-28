<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppUnmatchedMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The Meta WhatsApp webhook, Phase 2 (LF-152): verification handshake,
 * signature enforcement, status reconciliation, and idempotent inbound-message
 * ingestion with phone→titular matching (unmatched → holding table).
 */
class WhatsAppWebhookInboundTest extends TestCase
{
    use RefreshDatabase;

    private const APP_SECRET = 'test-app-secret';
    private const VERIFY_TOKEN = 'test-verify-token';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.app_secret'   => self::APP_SECRET,
            'services.whatsapp.verify_token' => self::VERIFY_TOKEN,
        ]);

        Role::findOrCreate('Consultant', 'web');
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    /** @return array{0: Proposal, 1: AccountHolder} */
    private function makeProcessWithHolder(string $phone = '912 345 678'): array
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

        $creator = User::factory()->create();
        $creator->assignRole('Consultant');

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $creator->id,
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

        return [$proposal, $holder];
    }

    /** POST the payload with a valid (or overridden) X-Hub-Signature-256. */
    private function postSigned(array $payload, ?string $signature = null)
    {
        $json = json_encode($payload);
        $signature ??= 'sha256=' . hash_hmac('sha256', $json, self::APP_SECRET);

        return $this->call('POST', '/webhooks/whatsapp', [], [], [], [
            'HTTP_X-HUB-SIGNATURE-256' => $signature,
            'CONTENT_TYPE'             => 'application/json',
        ], $json);
    }

    private function inboundPayload(string $from, string $wamid, string $body, string $type = 'text'): array
    {
        $message = ['from' => $from, 'id' => $wamid, 'timestamp' => (string) now()->timestamp, 'type' => $type];
        if ($type === 'text') {
            $message['text'] = ['body' => $body];
        }

        return ['object' => 'whatsapp_business_account', 'entry' => [[
            'id' => '123', 'changes' => [[
                'field' => 'messages',
                'value' => ['messaging_product' => 'whatsapp', 'messages' => [$message]],
            ]],
        ]]];
    }

    private function statusPayload(string $wamid, string $status): array
    {
        return ['object' => 'whatsapp_business_account', 'entry' => [[
            'id' => '123', 'changes' => [[
                'field' => 'messages',
                'value' => ['messaging_product' => 'whatsapp', 'statuses' => [[
                    'id' => $wamid, 'status' => $status, 'timestamp' => (string) now()->timestamp,
                ]]],
            ]],
        ]]];
    }

    // ---- GET verification handshake -------------------------------------

    public function test_get_challenge_is_echoed_for_the_right_verify_token(): void
    {
        $response = $this->get('/webhooks/whatsapp?hub_mode=subscribe&hub_verify_token=' . self::VERIFY_TOKEN . '&hub_challenge=challenge-42');

        $response->assertOk();
        $this->assertSame('challenge-42', $response->getContent());
    }

    public function test_get_challenge_with_a_wrong_token_is_refused(): void
    {
        $this->get('/webhooks/whatsapp?hub_mode=subscribe&hub_verify_token=wrong&hub_challenge=x')
            ->assertForbidden();
    }

    // ---- Signature enforcement ------------------------------------------

    public function test_post_with_an_invalid_signature_is_refused_and_ingests_nothing(): void
    {
        $this->makeProcessWithHolder();

        $response = $this->postSigned(
            $this->inboundPayload('351912345678', 'wamid.BAD', 'Olá'),
            'sha256=' . str_repeat('0', 64)
        );

        $response->assertForbidden();
        $this->assertSame(0, WhatsAppMessage::count());
        $this->assertSame(0, WhatsAppUnmatchedMessage::count());
    }

    public function test_post_without_configured_app_secret_is_refused(): void
    {
        config(['services.whatsapp.app_secret' => null]);

        $this->postSigned($this->inboundPayload('351912345678', 'wamid.X', 'Olá'), 'sha256=abc')
            ->assertForbidden();
    }

    // ---- Status reconciliation (Phase 1 rows) ---------------------------

    public function test_statuses_advance_the_delivery_lifecycle_but_never_regress(): void
    {
        [$proposal] = $this->makeProcessWithHolder();
        $message = WhatsAppMessage::create([
            'direction'     => 'outbound',
            'wa_message_id' => 'wamid.OUT1',
            'phone'         => '+351912345678',
            'type_key'      => 'rgpd_consent_request',
            'status'        => 'sent',
            'proposal_id'   => $proposal->id,
        ]);

        $this->postSigned($this->statusPayload('wamid.OUT1', 'read'))->assertOk();
        $this->assertSame('read', $message->fresh()->status);

        // A late/redelivered "delivered" must not regress "read".
        $this->postSigned($this->statusPayload('wamid.OUT1', 'delivered'))->assertOk();
        $this->assertSame('read', $message->fresh()->status);
    }

    public function test_a_failed_status_is_always_recorded(): void
    {
        [$proposal] = $this->makeProcessWithHolder();
        $message = WhatsAppMessage::create([
            'direction'     => 'outbound',
            'wa_message_id' => 'wamid.OUT2',
            'phone'         => '+351912345678',
            'type_key'      => 'rgpd_consent_request',
            'status'        => 'delivered',
            'proposal_id'   => $proposal->id,
        ]);

        $this->postSigned($this->statusPayload('wamid.OUT2', 'failed'))->assertOk();
        $this->assertSame('failed', $message->fresh()->status);
    }

    // ---- Inbound ingestion ----------------------------------------------

    public function test_inbound_text_from_a_known_phone_attaches_to_the_holders_process(): void
    {
        // Stored free-text with spaces vs Meta's bare "351..." digits — the
        // match happens on the normalised +351 E.164 form.
        [$proposal, $holder] = $this->makeProcessWithHolder('912 345 678');

        $this->postSigned($this->inboundPayload('351912345678', 'wamid.IN1', 'Bom dia, já enviei os documentos.'))
            ->assertOk();

        $this->assertDatabaseHas('whatsapp_messages', [
            'wa_message_id'     => 'wamid.IN1',
            'direction'         => 'inbound',
            'phone'             => '+351912345678',
            'body'              => 'Bom dia, já enviei os documentos.',
            'status'            => 'received',
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
        ]);
        $this->assertSame(0, WhatsAppUnmatchedMessage::count());
    }

    public function test_the_same_wamid_delivered_twice_is_ingested_once(): void
    {
        $this->makeProcessWithHolder('912345678');
        $payload = $this->inboundPayload('351912345678', 'wamid.DUP', 'Olá');

        $this->postSigned($payload)->assertOk();
        $this->postSigned($payload)->assertOk();

        $this->assertSame(1, WhatsAppMessage::where('wa_message_id', 'wamid.DUP')->count());
    }

    public function test_inbound_from_an_unknown_phone_lands_in_the_holding_table(): void
    {
        $this->makeProcessWithHolder('912345678');

        $this->postSigned($this->inboundPayload('351960000000', 'wamid.UNK', 'Quem fala?'))
            ->assertOk();

        $this->assertSame(0, WhatsAppMessage::count());
        $this->assertDatabaseHas('whatsapp_unmatched_messages', [
            'wa_message_id' => 'wamid.UNK',
            'phone'         => '+351960000000',
            'body'          => 'Quem fala?',
            'reason'        => 'unmatched_phone',
        ]);

        // Redelivery of the unmatched wamid is also a no-op.
        $this->postSigned($this->inboundPayload('351960000000', 'wamid.UNK', 'Quem fala?'))
            ->assertOk();
        $this->assertSame(1, WhatsAppUnmatchedMessage::count());
    }

    public function test_unsupported_message_types_are_held_not_dropped(): void
    {
        $this->makeProcessWithHolder('912345678');

        $this->postSigned($this->inboundPayload('351912345678', 'wamid.IMG', '', 'image'))
            ->assertOk();

        $this->assertSame(0, WhatsAppMessage::count());
        $this->assertDatabaseHas('whatsapp_unmatched_messages', [
            'wa_message_id' => 'wamid.IMG',
            'message_type'  => 'image',
            'reason'        => 'unsupported_type',
        ]);
    }
}

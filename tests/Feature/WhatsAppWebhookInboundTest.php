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

        // The channel ships OFF (2026_09_24_120000): every test that exercises a
        // send has to turn it on, exactly as an admin does.
        \App\Models\GeneralSetting::updateOrCreate(
            ['key' => 'whatsapp_enabled'],
            ['value' => 'true', 'type' => 'boolean']
        );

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

    /**
     * A second, unrelated process + titular.
     *
     * Its job in most of these tests is to make the holder scan hydrate MORE
     * THAN ONE row — see test_inbound_still_matches_when_several_titulares_exist
     * for why that is the difference between a green suite and a dead endpoint.
     */
    private function makeOtherProcessWithHolder(string $phone = '963 111 222'): AccountHolder
    {
        [, $holder] = $this->makeProcessWithHolder($phone);

        return $holder;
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

    private function inboundPayload(string $from, string $wamid, string $body, string $type = 'text', ?string $quoted = null): array
    {
        $message = ['from' => $from, 'id' => $wamid, 'timestamp' => (string) now()->timestamp, 'type' => $type];
        if ($type === 'text') {
            $message['text'] = ['body' => $body];
        }
        // What Meta sends when the client used the "reply" gesture: the wamid
        // of the message he answered.
        if ($quoted !== null) {
            $message['context'] = ['from' => '351000000000', 'id' => $quoted];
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

    /**
     * "Held, never dropped" still holds — for a sender we cannot attach to
     * anyone. The original version of this test used a KNOWN titular and so
     * pinned the defect instead of the intent: a client photographing his
     * Cartão de Cidadão got no error and his message never reached his process,
     * because the type check ran before the matching. The known-titular case
     * now lands in the conversation and is covered by
     * WhatsAppPhase2ReviewFixesTest.
     */
    public function test_unsupported_message_types_from_an_unknown_number_are_held_not_dropped(): void
    {
        $this->makeProcessWithHolder('912345678');

        $this->postSigned($this->inboundPayload('351960000000', 'wamid.IMG', '', 'image'))
            ->assertOk();

        $this->assertSame(0, WhatsAppMessage::count());
        $this->assertDatabaseHas('whatsapp_unmatched_messages', [
            'wa_message_id' => 'wamid.IMG',
            'message_type'  => 'image',
            'reason'        => 'unsupported_type',
        ]);
    }

    // ---- H-1: the holder scan must not lazy-load -------------------------

    /**
     * THE REGRESSION TEST FOR THE BUG THIS SUITE ORIGINALLY MISSED.
     *
     * Everything above creates exactly ONE titular, and that is precisely why
     * they all passed against an endpoint that ingested nothing. Laravel arms
     * Model::preventLazyLoading() (on outside production) only for models that
     * came out of a hydrate of MORE THAN ONE row — Builder::hydrate() sets the
     * per-model flag under `count($items) > 1`. With a single holder in the
     * table the guard is dormant, so the controller's lazy
     * `$holder->fundingProposal->proposal->id` quietly worked; with two, it
     * throws LazyLoadingViolationException, the webhook's catch-all swallows
     * it, and the 200 ack tells Meta never to retry. Every inbound message on
     * dev and staging was lost, silently, 100% of the time.
     *
     * A real database always has more than one titular. So does this test.
     */
    public function test_inbound_still_matches_when_several_titulares_exist(): void
    {
        // Other people's processes — the reason the holder scan hydrates more
        // than one model, exactly as production does.
        $this->makeOtherProcessWithHolder('963 111 222');
        $this->makeOtherProcessWithHolder('933 444 555');
        [$proposal, $holder] = $this->makeProcessWithHolder('912 345 678');

        $this->postSigned($this->inboundPayload('351912345678', 'wamid.MULTI', 'Bom dia.'))
            ->assertOk();

        $this->assertDatabaseHas('whatsapp_messages', [
            'wa_message_id'     => 'wamid.MULTI',
            'direction'         => 'inbound',
            'body'              => 'Bom dia.',
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
        ]);
        // Nothing was quietly diverted to the holding table either.
        $this->assertSame(0, WhatsAppUnmatchedMessage::count());
    }

    // ---- M-2: one bad message must not take the batch down ---------------

    /**
     * Meta batches several messages into one POST and never retries a call we
     * acked. A single try/catch around the whole loop therefore turned one
     * unlucky message into the permanent loss of every sibling that had not yet
     * been reached. The bad message here is one whose body will not fit the
     * column — the failure mode does not matter, only that it aborts its own
     * ingestion and no one else's.
     */
    public function test_a_failing_message_does_not_discard_its_siblings(): void
    {
        $this->makeOtherProcessWithHolder();
        [$proposal, $holder] = $this->makeProcessWithHolder('912 345 678');

        $bad = ['from' => '351912345678', 'id' => 'wamid.BAD1', 'type' => 'text',
                'text' => ['body' => str_repeat('x', 200000)]];
        $good = ['from' => '351912345678', 'id' => 'wamid.GOOD1', 'type' => 'text',
                 'text' => ['body' => 'Esta tem de chegar.']];

        $payload = ['object' => 'whatsapp_business_account', 'entry' => [[
            'id' => '123', 'changes' => [[
                'field' => 'messages',
                'value' => ['messaging_product' => 'whatsapp', 'messages' => [$bad, $good]],
            ]],
        ]]];

        // Still a 200: Meta must not redeliver a payload we consumed.
        $this->postSigned($payload)->assertOk();

        $this->assertDatabaseMissing('whatsapp_messages', ['wa_message_id' => 'wamid.BAD1']);
        $this->assertDatabaseHas('whatsapp_messages', [
            'wa_message_id'     => 'wamid.GOOD1',
            'direction'         => 'inbound',
            'body'              => 'Esta tem de chegar.',
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
        ]);
    }

    // ---- M-3a / L-9: phone coercion --------------------------------------

    /**
     * A nine-digit foreign number stored on a titular must never be read as a
     * PT one: "612345678" is a Spanish mobile, and inventing "+351612345678"
     * for it hands a stranger's inbound message to this client's process — and
     * points the staff's replies at that stranger.
     */
    public function test_a_non_pt_number_on_file_is_never_coerced_into_a_match(): void
    {
        $this->makeOtherProcessWithHolder();
        $this->makeProcessWithHolder('612345678');

        $this->postSigned($this->inboundPayload('351612345678', 'wamid.ES', 'Hola?'))
            ->assertOk();

        $this->assertSame(0, WhatsAppMessage::count());
        $this->assertDatabaseHas('whatsapp_unmatched_messages', [
            'wa_message_id' => 'wamid.ES',
            'reason'        => 'unmatched_phone',
        ]);
    }

    /** The sender goes through the holder side's normaliser, "00" and all. */
    public function test_a_sender_with_the_00_access_prefix_still_matches(): void
    {
        $this->makeOtherProcessWithHolder();
        [$proposal] = $this->makeProcessWithHolder('912 345 678');

        $this->postSigned($this->inboundPayload('00351912345678', 'wamid.ZZ', 'Olá'))
            ->assertOk();

        $this->assertDatabaseHas('whatsapp_messages', [
            'wa_message_id' => 'wamid.ZZ',
            'phone'         => '+351912345678',
            'proposal_id'   => $proposal->id,
        ]);
    }

    // ---- L-10: statuses belong to outbound rows only ---------------------

    /**
     * The wamid space is shared between the two directions and 'received' is
     * not on the outbound ladder, so a status that reached an inbound row could
     * only ever corrupt it.
     */
    public function test_a_status_never_touches_an_inbound_row(): void
    {
        $this->makeOtherProcessWithHolder();
        [$proposal, $holder] = $this->makeProcessWithHolder('912 345 678');

        $inbound = WhatsAppMessage::create([
            'direction'         => 'inbound',
            'wa_message_id'     => 'wamid.SHARED',
            'phone'             => '+351912345678',
            'body'              => 'Olá',
            'status'            => 'received',
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
        ]);

        $this->postSigned($this->statusPayload('wamid.SHARED', 'read'))->assertOk();
        $this->assertSame('received', $inbound->fresh()->status);

        $this->postSigned($this->statusPayload('wamid.SHARED', 'failed'))->assertOk();
        $this->assertSame('received', $inbound->fresh()->status);
    }

    /** A status value Meta has not taught us is ignored, never written through. */
    public function test_an_unknown_status_is_ignored(): void
    {
        [$proposal] = $this->makeProcessWithHolder();
        $message = WhatsAppMessage::create([
            'direction'     => 'outbound',
            'wa_message_id' => 'wamid.OUT3',
            'phone'         => '+351912345678',
            'type_key'      => 'rgpd_consent_request',
            'status'        => 'sent',
            'proposal_id'   => $proposal->id,
        ]);

        $this->postSigned($this->statusPayload('wamid.OUT3', 'warped'))->assertOk();

        $this->assertSame('sent', $message->fresh()->status);
    }

    // ---- L-8: the challenge echo ----------------------------------------

    /**
     * A text message from a sender we cannot normalise is held under its own
     * reason. Filing it as "unsupported_type" would send whoever reads this
     * table (LF-1132) hunting a media bug that is not there.
     */
    public function test_an_unreadable_sender_is_held_under_its_own_reason(): void
    {
        $this->makeOtherProcessWithHolder();
        $this->makeProcessWithHolder('912 345 678');

        $this->postSigned($this->inboundPayload('42', 'wamid.JUNK', 'Olá'))->assertOk();

        $this->assertSame(0, WhatsAppMessage::count());
        $this->assertDatabaseHas('whatsapp_unmatched_messages', [
            'wa_message_id' => 'wamid.JUNK',
            'message_type'  => 'text',
            'body'          => 'Olá',
            'reason'        => 'unreadable_phone',
        ]);
    }

    public function test_the_challenge_echo_is_length_capped_and_nosniffed(): void
    {
        $response = $this->get('/webhooks/whatsapp?hub_mode=subscribe&hub_verify_token=' . self::VERIFY_TOKEN
            . '&hub_challenge=' . str_repeat('A', 500));

        $response->assertOk();
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame(128, strlen($response->getContent()));
    }

    // ---- One phone, more than one process ---------------------------------

    /**
     * Two live processes on the same handset — the same client back for a
     * second credit — and the client replies to a message from the OLDER one.
     *
     * A phone number is not a process identifier, so the fallback can only pick
     * the newest and hope. When the client uses WhatsApp's reply gesture, Meta
     * tells us which message he answered, and that message knows its process:
     * he is disambiguating without realising, and guessing is no longer needed.
     */
    public function test_a_reply_goes_to_the_process_of_the_message_it_quotes(): void
    {
        [$old, $oldHolder] = $this->makeProcessWithHolder();
        [$new] = $this->makeProcessWithHolder();  // newer, same phone — would win on its own

        // Something we sent on the OLDER process, which the client now answers.
        WhatsAppMessage::create([
            'direction'         => 'outbound',
            'wa_message_id'     => 'wamid.OUT-OLD',
            'phone'             => '+351912345678',
            'type_key'          => 'funding_documents_request',
            'body'              => 'Envie os documentos.',
            'status'            => 'sent',
            'proposal_id'       => $old->id,
            'account_holder_id' => $oldHolder->id,
        ]);

        $this->postSigned($this->inboundPayload('351912345678', 'wamid.REPLY', 'Já enviei.', 'text', 'wamid.OUT-OLD'))
            ->assertOk();

        $this->assertDatabaseHas('whatsapp_messages', [
            'wa_message_id' => 'wamid.REPLY',
            'proposal_id'   => $old->id,
        ]);
        $this->assertSame(0, WhatsAppMessage::where('wa_message_id', 'wamid.REPLY')->where('proposal_id', $new->id)->count());
    }

    /** A quoted wamid we do not know falls back to the phone, rather than failing. */
    public function test_an_unknown_quoted_message_falls_back_to_the_phone(): void
    {
        [$proposal] = $this->makeProcessWithHolder();

        $this->postSigned($this->inboundPayload('351912345678', 'wamid.R2', 'Olá', 'text', 'wamid.NEVER-SEEN'))
            ->assertOk();

        $this->assertDatabaseHas('whatsapp_messages', [
            'wa_message_id' => 'wamid.R2',
            'proposal_id'   => $proposal->id,
        ]);
    }

    /**
     * A closed process must never steal a message from a live one.
     *
     * "Newest wins" alone did exactly that: a credit deeded last month outranks
     * the one being worked on today, and the message lands where nobody is
     * looking. That is the quietest failure this endpoint can produce — no
     * error, no held row, just silence on a process somebody is waiting on.
     */
    public function test_a_live_process_beats_a_newer_closed_one(): void
    {
        [$live] = $this->makeProcessWithHolder();
        [$closed] = $this->makeProcessWithHolder();      // newer
        $closed->forceFill(['stage' => 'Escriturado'])->save();

        $this->postSigned($this->inboundPayload('351912345678', 'wamid.R3', 'Bom dia'))->assertOk();

        $this->assertDatabaseHas('whatsapp_messages', [
            'wa_message_id' => 'wamid.R3',
            'proposal_id'   => $live->id,
        ]);
    }

    /** With every candidate closed there is nothing better to choose: newest still wins. */
    public function test_with_only_closed_processes_the_newest_still_takes_it(): void
    {
        [$older] = $this->makeProcessWithHolder();
        [$newer] = $this->makeProcessWithHolder();
        $older->forceFill(['stage' => 'Escriturado'])->save();
        $newer->forceFill(['stage' => 'Cancelado'])->save();

        $this->postSigned($this->inboundPayload('351912345678', 'wamid.R4', 'Olá'))->assertOk();

        $this->assertDatabaseHas('whatsapp_messages', [
            'wa_message_id' => 'wamid.R4',
            'proposal_id'   => $newer->id,
        ]);
    }
}

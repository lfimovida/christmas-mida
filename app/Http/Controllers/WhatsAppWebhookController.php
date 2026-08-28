<?php

namespace App\Http\Controllers;

use App\Models\AccountHolder;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppUnmatchedMessage;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Meta WhatsApp webhook (LF-152).
 *
 * Handles Meta's verification handshake (GET), reconciles per-message
 * delivery/read status (POST `statuses[]`) onto the WhatsAppMessage ledger
 * (Phase 1), and ingests inbound client messages (POST `messages[]`) into the
 * per-process conversation (Phase 2): text messages whose sender phone matches
 * a titular are attached to that titular's process (direction=inbound); every
 * other inbound (unknown number, unsupported type) lands in the
 * whatsapp_unmatched_messages holding table so nothing a client sends is lost.
 * Ingestion is idempotent on the Meta message id (wamid) — Meta redelivers.
 */
class WhatsAppWebhookController extends Controller
{
    /**
     * GET — Meta's subscription verification handshake. Echoes back the
     * challenge when the mode + verify_token match our configured token.
     */
    public function verify(Request $request)
    {
        $mode = $request->query('hub_mode');
        $token = $request->query('hub_verify_token');
        $challenge = $request->query('hub_challenge');

        $expected = config('services.whatsapp.verify_token');

        if ($mode === 'subscribe' && $expected && hash_equals((string) $expected, (string) $token)) {
            return response($challenge, 200)->header('Content-Type', 'text/plain');
        }

        return response('Forbidden', 403);
    }

    /**
     * POST — status callbacks. Verifies Meta's payload signature, then updates
     * the matching WhatsAppMessage rows. Always returns 200 quickly so Meta does
     * not retry (webhook handlers must ack fast).
     */
    public function handle(Request $request)
    {
        if (! $this->signatureValid($request)) {
            Log::warning('WhatsApp webhook rejected — invalid signature');

            return response('Forbidden', 403);
        }

        try {
            $entries = $request->input('entry', []);
            foreach ($entries as $entry) {
                foreach ($entry['changes'] ?? [] as $change) {
                    foreach ($change['value']['statuses'] ?? [] as $status) {
                        $this->applyStatus($status);
                    }
                    foreach ($change['value']['messages'] ?? [] as $message) {
                        $this->ingestInbound($message);
                    }
                }
            }
        } catch (\Throwable $e) {
            // Never fail the ack: log and move on.
            Log::warning('WhatsApp webhook processing error: ' . $e->getMessage());
        }

        return response()->json(['received' => true]);
    }

    /**
     * Update one WhatsAppMessage from a Meta status entry. Statuses can arrive
     * out of order and be redelivered — only advance the lifecycle
     * (sent → delivered → read), and always record a terminal failure.
     */
    private function applyStatus(array $status): void
    {
        $waId = $status['id'] ?? null;
        $newStatus = $status['status'] ?? null;
        if (! $waId || ! $newStatus) {
            return;
        }

        $message = WhatsAppMessage::where('wa_message_id', $waId)->first();
        if (! $message) {
            return;
        }

        $rank = ['queued' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];

        if ($newStatus === 'failed') {
            $message->status = 'failed';
            $message->error = $status['errors'][0]['title'] ?? ($message->error ?? 'failed');
            $message->save();

            return;
        }

        // Only move forward through the delivery lifecycle.
        if (isset($rank[$newStatus]) && $rank[$newStatus] > ($rank[$message->status] ?? 0)) {
            $message->status = $newStatus;
            $message->save();
        }
    }

    /**
     * Ingest one inbound client message (Phase 2). Idempotent on the wamid:
     * a message already in the ledger OR the holding table is skipped, so
     * Meta's webhook redeliveries are no-ops.
     */
    private function ingestInbound(array $message): void
    {
        $waId = $message['id'] ?? null;
        $from = $message['from'] ?? null;
        $type = $message['type'] ?? null;
        if (! $waId || ! $from) {
            return;
        }

        if (WhatsAppMessage::where('wa_message_id', $waId)->exists()
            || WhatsAppUnmatchedMessage::where('wa_message_id', $waId)->exists()) {
            return;
        }

        // Meta sends `from` as bare digits with the country code ("3519...").
        $phone = PhoneNumber::toE164('+' . ltrim($from, '+'));
        $body = $type === 'text' ? (string) ($message['text']['body'] ?? '') : null;

        // Only text messages join the conversation for now; media intake is a
        // later iteration. Unsupported types are held, never dropped.
        if ($type !== 'text' || $phone === null) {
            WhatsAppUnmatchedMessage::create([
                'wa_message_id' => $waId,
                'phone'         => $phone ?? $from,
                'message_type'  => $type,
                'body'          => $body,
                'reason'        => 'unsupported_type',
            ]);
            Log::info('WhatsApp inbound held (unsupported type)', ['wamid' => $waId, 'type' => $type]);

            return;
        }

        $holder = $this->matchHolderByPhone($phone);

        if (! $holder) {
            WhatsAppUnmatchedMessage::create([
                'wa_message_id' => $waId,
                'phone'         => $phone,
                'message_type'  => $type,
                'body'          => $body,
                'reason'        => 'unmatched_phone',
            ]);
            Log::info('WhatsApp inbound held (no matching titular)', ['wamid' => $waId, 'phone' => $phone]);

            return;
        }

        WhatsAppMessage::create([
            'direction'         => 'inbound',
            'wa_message_id'     => $waId,
            'phone'             => $phone,
            'type_key'          => null,
            'template_name'     => null,
            'body'              => $body,
            'status'            => 'received',
            'proposal_id'       => $holder->fundingProposal?->proposal?->id,
            'account_holder_id' => $holder->id,
        ]);
    }

    /**
     * Find the titular whose stored (free-text) phone normalises to the same
     * E.164 number as the sender. Stored phones are free-text ("912 345 678",
     * "+351 91..."), so the comparison happens in PHP via PhoneNumber::toE164,
     * scanning newest holders first — when the same client has more than one
     * process, the conversation attaches to the most recent one. Inbound
     * messages are rare events, so the chunked scan is acceptable.
     */
    private function matchHolderByPhone(string $phone): ?AccountHolder
    {
        $match = null;

        AccountHolder::whereNotNull('phone_number')
            ->where('phone_number', '!=', '')
            ->orderByDesc('id')
            ->chunk(500, function ($holders) use (&$match, $phone) {
                foreach ($holders as $holder) {
                    if (PhoneNumber::toE164($holder->phone_number) === $phone) {
                        $match = $holder;

                        return false; // stop chunking
                    }
                }
            });

        return $match;
    }

    /** Verify Meta's X-Hub-Signature-256 HMAC over the raw request body. */
    private function signatureValid(Request $request): bool
    {
        $secret = config('services.whatsapp.app_secret');
        // With no app secret configured the endpoint stays closed — we never
        // accept unauthenticated status updates.
        if (empty($secret)) {
            return false;
        }

        $signature = $request->header('X-Hub-Signature-256');
        if (empty($signature)) {
            return false;
        }

        $expected = 'sha256=' . hash_hmac('sha256', $request->getContent(), $secret);

        return hash_equals($expected, $signature);
    }
}

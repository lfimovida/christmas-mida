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
     * Longest hub_challenge we will ever echo. Meta's is a short numeric
     * nonce; the cap keeps this endpoint from being used to reflect an
     * arbitrary attacker-chosen payload back over our own domain.
     */
    private const MAX_CHALLENGE_LENGTH = 128;

    /**
     * GET — Meta's subscription verification handshake. Echoes back the
     * challenge when the mode + verify_token match our configured token.
     *
     * The echo is the one place this app returns caller-supplied bytes on a
     * public, unauthenticated-by-cookie route, so it is bounded (see
     * MAX_CHALLENGE_LENGTH) and served with nosniff: text/plain plus nosniff
     * means no browser will ever decide the reflected bytes are HTML.
     */
    public function verify(Request $request)
    {
        $mode = $request->query('hub_mode');
        $token = $request->query('hub_verify_token');
        $challenge = mb_substr((string) $request->query('hub_challenge', ''), 0, self::MAX_CHALLENGE_LENGTH);

        $expected = config('services.whatsapp.verify_token');

        if ($mode === 'subscribe' && $expected && hash_equals((string) $expected, (string) $token)) {
            return response($challenge, 200)
                ->header('Content-Type', 'text/plain')
                ->header('X-Content-Type-Options', 'nosniff');
        }

        return response('Forbidden', 403)->header('X-Content-Type-Options', 'nosniff');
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

        // One try/catch PER ITEM, deliberately. Meta batches several messages
        // and statuses into a single POST and never retries a call we acked —
        // so a single malformed or unlucky item wrapped in one outer try/catch
        // silently destroyed every sibling in the same batch, permanently. The
        // 200 ack stays (Meta must not retry a payload we did consume), but the
        // blast radius of one failure is now that one item, and it is logged.
        foreach ($this->itemsOf($request) as [$kind, $item]) {
            try {
                $kind === 'status' ? $this->applyStatus($item) : $this->ingestInbound($item);
            } catch (\Throwable $e) {
                Log::warning('WhatsApp webhook item failed', [
                    'kind'  => $kind,
                    'wamid' => is_array($item) ? ($item['id'] ?? null) : null,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return response()->json(['received' => true]);
    }

    /**
     * Flatten Meta's entry→changes→value envelope into a single ordered list of
     * ['status'|'message', payload] pairs. Statuses of a change come first, as
     * before: a status can only refer to a row that already exists, so ordering
     * them ahead of the inbound ingestion of the same batch costs nothing.
     *
     * @return list<array{0: string, 1: array<string, mixed>}>
     */
    private function itemsOf(Request $request): array
    {
        $items = [];

        foreach ((array) $request->input('entry', []) as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                if (! is_array($change)) {
                    continue;
                }
                foreach ((array) ($change['value']['statuses'] ?? []) as $status) {
                    if (is_array($status)) {
                        $items[] = ['status', $status];
                    }
                }
                foreach ((array) ($change['value']['messages'] ?? []) as $message) {
                    if (is_array($message)) {
                        $items[] = ['message', $message];
                    }
                }
            }
        }

        return $items;
    }

    /** Outbound delivery lifecycle, in the order Meta walks it. */
    private const STATUS_RANK = ['queued' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];

    /**
     * Update one WhatsAppMessage from a Meta status entry. Statuses can arrive
     * out of order and be redelivered — only advance the lifecycle
     * (sent → delivered → read), and always record a terminal failure.
     *
     * Scoped to direction=outbound: delivery receipts describe messages WE
     * sent. An inbound row carries status 'received', which is not on the
     * outbound ladder at all, so letting a status touch one could only ever
     * corrupt it — and the wamid space is shared between the two directions.
     *
     * A status Meta has not taught us (a future value, or junk) is logged and
     * ignored rather than written through: an unknown string in `status` would
     * otherwise land in the ledger and render as an unknown badge in the UI.
     */
    private function applyStatus(array $status): void
    {
        $waId = $status['id'] ?? null;
        $newStatus = $status['status'] ?? null;
        if (! $waId || ! $newStatus || ! is_string($waId) || ! is_string($newStatus)) {
            return;
        }

        $message = WhatsAppMessage::where('wa_message_id', $waId)
            ->where('direction', 'outbound')
            ->first();
        if (! $message) {
            return;
        }

        // A failure is terminal, and has to be enforced rather than assumed.
        // 'failed' has no entry in STATUS_RANK, so the lookup below falls back
        // to 0 and ANY later sent/delivered/read callback outranks it — and Meta
        // both redelivers callbacks and delivers them out of order. The row then
        // read "Enviado" on the panel while `error` still held the reason it
        // never arrived, which is the one combination a gestor cannot make sense
        // of. (The local $rank this replaces became STATUS_RANK in phase 2.)
        if ($message->status === 'failed') {
            return;
        }

        if ($newStatus === 'failed') {
            $message->status = 'failed';
            $message->error = $status['errors'][0]['title'] ?? ($message->error ?? 'failed');
            $message->save();

            return;
        }

        if (! isset(self::STATUS_RANK[$newStatus])) {
            Log::info('WhatsApp status ignored — unknown value', ['status' => $newStatus]);

            return;
        }

        // Only move forward through the delivery lifecycle.
        if (self::STATUS_RANK[$newStatus] > (self::STATUS_RANK[$message->status] ?? 0)) {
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
        // Normalised through PhoneNumber so the sender and the holder side go
        // through exactly the same rules — the previous '+' . ltrim() shortcut
        // skipped the "00" access-prefix handling and produced a plausible but
        // wrong number for a "00351…" sender.
        $phone = PhoneNumber::fromInternationalDigits((string) $from);
        $body = $type === 'text' ? (string) ($message['text']['body'] ?? '') : null;

        // Only text messages join the conversation for now; media intake is a
        // later iteration. Unsupported types are held, never dropped.
        //
        // A sender we cannot normalise is held too, but under its own reason:
        // "unsupported_type" on a perfectly ordinary text message would send
        // whoever eventually reads this table (LF-1132) looking for a media
        // bug that is not there. The two causes are different problems.
        if ($type !== 'text' || $phone === null) {
            $reason = $type !== 'text' ? 'unsupported_type' : 'unreadable_phone';
            WhatsAppUnmatchedMessage::create([
                'wa_message_id' => $waId,
                'phone'         => $phone ?? $from,
                'message_type'  => $type,
                'body'          => $body,
                'reason'        => $reason,
            ]);
            Log::info('WhatsApp inbound held', ['wamid' => $waId, 'type' => $type, 'reason' => $reason]);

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
            // The number itself is personal data and is already stored on the
            // held row — repeating it in the application log would spread it to
            // a store with its own retention and its own readers (LF RGPD).
            Log::info('WhatsApp inbound held (no matching titular)', ['wamid' => $waId]);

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
     *
     * The eager load is NOT an optimisation, it is the correctness of this
     * whole endpoint. AppServiceProvider calls Model::preventLazyLoading()
     * outside production, and Builder::hydrate() only arms that guard on
     * models from a hydrate that returned MORE THAN ONE row — so reading
     * $holder->fundingProposal lazily works with one holder in the table and
     * throws LazyLoadingViolationException on any real database. Because the
     * webhook is a best-effort acker, that exception was swallowed and Meta,
     * seeing a 200, never retried: every inbound message on dev and staging
     * was lost in silence. Load the chain up front and there is nothing to
     * violate.
     */
    private function matchHolderByPhone(string $phone): ?AccountHolder
    {
        $match = null;

        AccountHolder::with('fundingProposal.proposal')
            ->whereNotNull('phone_number')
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

<?php

namespace App\Http\Controllers;

use App\Models\WhatsAppMessage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Meta WhatsApp webhook — delivery-status callbacks only (LF-152 Phase 1).
 *
 * SCOPE: this is a SKELETON. It handles Meta's verification handshake (GET) and
 * reconciles per-message delivery/read status (POST `statuses[]`) onto the
 * WhatsAppMessage ledger. Phase 2 (inbound replies + media intake, threaded
 * per-client inbox) is deliberately OUT OF SCOPE — inbound `messages[]` payloads
 * are acknowledged and ignored here so Meta doesn't retry, nothing more.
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
                    // Phase 2: $change['value']['messages'] (inbound) — ignored for now.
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

        // A failure is terminal, and has to be enforced rather than assumed.
        // 'failed' has no entry in $rank, so the lookup below fell back to 0 and
        // ANY later sent/delivered/read callback outranked it — and Meta both
        // redelivers callbacks and delivers them out of order. The row then read
        // "Enviado" on the panel while `error` still held the reason it never
        // arrived, which is the one combination a gestor cannot make sense of.
        if ($message->status === 'failed') {
            return;
        }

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

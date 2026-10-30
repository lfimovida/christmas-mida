<?php

namespace App\Http\Controllers\Concerns;

use App\Models\MidaMeeting;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

/**
 * The worker's signed callbacks (/authority, /assistant): one door, two rooms.
 *
 * Request: `Authorization: Bearer <callback_token>` of this meeting and
 * `X-Mida-Meet-Signature: hex(HMAC-SHA256(MIDA_MEET_WORKER_TOKEN, body))`, with
 * a `nonce` in the JSON body. Every answer past the signature check is signed
 * over `<nonce>.<body>`, so the worker only trusts an answer the platform gave
 * to THIS request.
 */
trait MidaMeetSignedCallback
{
    /** Longer than any request can live (the worker gives up after 75 s), and than an authority proof (300 s). */
    private const NONCE_TTL_SECONDS = 900;

    /**
     * @return array{key: string, data: array, nonce: string, meeting: MidaMeeting}|Response
     *                                                                                       the verified request, or the refusal to send back
     */
    protected function signedWorkerRequest(Request $request, string $uuid, int $maxBytes = 16 * 1024): array|Response
    {
        $key = (string) config('services.mida_meet.worker_token', '');
        $raw = $request->getContent();
        if ($key === '') {
            return $this->plain(['error' => 'not_configured'], 503);
        }
        if (strlen($raw) > $maxBytes) {
            return $this->plain(['error' => 'payload_too_large'], 413);
        }
        $signature = (string) $request->header(self::SIGNATURE_HEADER, '');
        if (! preg_match('/^[a-f0-9]{64}$/', $signature) || ! hash_equals(hash_hmac('sha256', $raw, $key), $signature)) {
            return $this->plain(['error' => 'unauthorized'], 401);
        }

        $data = json_decode($raw, true);
        $nonce = is_array($data) ? ($data['nonce'] ?? null) : null;
        if (! is_string($nonce) || ! preg_match('/^[A-Za-z0-9_-]{16,128}$/', $nonce)) {
            return $this->plain(['error' => 'invalid'], 422);
        }
        // A signed request is good once: a captured one replayed (a «sim», a lease) is refused.
        // The worker makes a new nonce per request, retries included.
        if (! Cache::add('mida-meet-nonce:'.hash('sha256', $nonce), 1, now()->addSeconds(self::NONCE_TTL_SECONDS))) {
            return $this->plain(['error' => 'replayed'], 409);
        }

        $meeting = MidaMeeting::where('uuid', $uuid)->first();
        if (! $meeting) {
            return $this->signed($key, $nonce, ['verified' => false, 'reason' => 'meeting_gone'], 410);
        }
        if (! $meeting->callbackTokenMatches($request->bearerToken())) {
            return $this->plain(['error' => 'unauthorized'], 401);
        }

        return ['key' => $key, 'data' => $data, 'nonce' => $nonce, 'meeting' => $meeting];
    }

    protected function signed(string $key, string $nonce, array $payload, int $status): Response
    {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return response($body, $status, [
            'Content-Type' => 'application/json',
            self::SIGNATURE_HEADER => hash_hmac('sha256', $nonce.'.'.$body, $key),
        ]);
    }

    protected function plain(array $payload, int $status): Response
    {
        return response(json_encode($payload), $status, ['Content-Type' => 'application/json']);
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\MidaMeeting;
use App\Services\MidaMeet\MeetingAuthority;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * POST /api/mida-meet/{uuid}/authority — o worker pergunta se pode entrar,
 * esperar na sala, começar a gravar ou continuar (MeetingAuthority).
 *
 * Autenticação, como nos outros callbacks: `Authorization: Bearer <callback_token>`
 * desta reunião; e, por ser a porta da captação, também
 * `X-Mida-Meet-Signature: hex(HMAC-SHA256(MIDA_MEET_WORKER_TOKEN, corpo))`.
 * A resposta vem assinada da mesma forma sobre `<nonce>.<corpo>`, para o
 * worker só aceitar uma autorização que saiu da plataforma para ESTE pedido.
 *
 * Recusas são 423 (410 se a reunião já não existe), sempre assinadas: o
 * worker distingue «recusado» (pára já) de «sem resposta» (a autorização
 * caduca sozinha em MeetingAuthority::TTL_SECONDS).
 */
class MidaMeetAuthorityController extends Controller
{
    public const SIGNATURE_HEADER = 'X-Mida-Meet-Signature';

    public function verify(Request $request, string $uuid): Response
    {
        $key = (string) config('services.mida_meet.worker_token', '');
        $raw = $request->getContent();
        if ($key === '') {
            return $this->plain(['error' => 'not_configured'], 503);
        }
        if (strlen($raw) > 16 * 1024) {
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

        $meeting = MidaMeeting::where('uuid', $uuid)->first();
        if (! $meeting) {
            return $this->signed($key, $nonce, ['verified' => false, 'reason' => 'meeting_gone'], 410);
        }
        if (! $meeting->callbackTokenMatches($request->bearerToken())) {
            return $this->plain(['error' => 'unauthorized'], 401);
        }
        if (! is_string($data['uuid'] ?? null) || strtolower($data['uuid']) !== strtolower($meeting->uuid)
            || ! in_array($data['operation'] ?? null, MeetingAuthority::OPERATIONS, true)
            || (($data['bot_id'] ?? null) !== null && (! is_string($data['bot_id']) || strlen($data['bot_id']) > 120))) {
            return $this->signed($key, $nonce, ['verified' => false, 'reason' => 'invalid_request'], 422);
        }

        $result = MeetingAuthority::verify($meeting, [
            'operation' => $data['operation'],
            'generation' => $data['generation'] ?? null,
            'bot_id' => $data['bot_id'] ?? null,
            'phase' => $data['phase'] ?? 'live',
        ]);
        if (! $result['ok']) {
            Log::info("Reunião da Mida #{$meeting->id}: autoridade recusada ({$data['operation']}: {$result['reason']})");

            return $this->signed($key, $nonce, ['verified' => false, 'operation' => $data['operation'], 'reason' => $result['reason']], 423);
        }

        return $this->signed($key, $nonce, [...$result['proof'], 'nonce' => $nonce], 200);
    }

    private function signed(string $key, string $nonce, array $payload, int $status): Response
    {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return response($body, $status, [
            'Content-Type' => 'application/json',
            self::SIGNATURE_HEADER => hash_hmac('sha256', $nonce.'.'.$body, $key),
        ]);
    }

    private function plain(array $payload, int $status): Response
    {
        return response(json_encode($payload), $status, ['Content-Type' => 'application/json']);
    }
}

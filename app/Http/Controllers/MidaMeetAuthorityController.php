<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\MidaMeetSignedCallback;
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
    use MidaMeetSignedCallback;

    public const SIGNATURE_HEADER = 'X-Mida-Meet-Signature';

    public function verify(Request $request, string $uuid): Response
    {
        $verified = $this->signedWorkerRequest($request, $uuid);
        if ($verified instanceof Response) {
            return $verified;
        }
        ['key' => $key, 'data' => $data, 'nonce' => $nonce, 'meeting' => $meeting] = $verified;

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
}

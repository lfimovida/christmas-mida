<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\MidaMeetSignedCallback;
use App\Models\MidaMeeting;
use App\Services\MidaMeet\MeetingAssistant;
use App\Services\MidaMeet\MeetingAuthority;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * POST /api/mida-meet/{uuid}/assistant — LF-100582: o que foi dito à Mida na
 * reunião, para ela fazer na plataforma como o organizador (MeetingAssistant).
 *
 * Autenticação igual à de /authority (MidaMeetSignedCallback): callback_token
 * da reunião + HMAC do MIDA_MEET_WORKER_TOKEN, resposta assinada sobre
 * `<nonce>.<corpo>`. Antes de qualquer turno a autoridade do organizador tem de
 * estar de pé para esta geração e este bot, com a reunião a decorrer
 * (MeetingAuthority::verify, operação lease ao vivo). Recusas: 423 assinado.
 *
 * Corpo: {uuid, generation, bot_id, nonce, text, speaker?, follow_up?, heard_at?}.
 * follow_up = um «sim»/«não» dito como resposta a uma pergunta de confirmação
 * (depois de ela ser dita); heard_at = quando o worker o ouviu (ISO 8601). Um
 * «sim» só confirma com os dois, e ouvido depois de a ação ficar ligada.
 * Um pedido assinado só vale uma vez (nonce): repetido dá 409.
 */
class MidaMeetAssistantController extends Controller
{
    use MidaMeetSignedCallback;

    public const SIGNATURE_HEADER = 'X-Mida-Meet-Signature';

    public function handle(Request $request, string $uuid, MeetingAssistant $assistant): Response
    {
        $verified = $this->signedWorkerRequest($request, $uuid);
        if ($verified instanceof Response) {
            return $verified;
        }
        ['key' => $key, 'data' => $data, 'nonce' => $nonce, 'meeting' => $meeting] = $verified;

        $text = $data['text'] ?? null;
        if (! is_string($data['uuid'] ?? null) || strtolower($data['uuid']) !== strtolower($meeting->uuid)
            || ! is_string($text) || trim($text) === '' || mb_strlen($text) > 1000
            || (($data['bot_id'] ?? null) !== null && (! is_string($data['bot_id']) || strlen($data['bot_id']) > 120))
            || (isset($data['follow_up']) && ! is_bool($data['follow_up']))) {
            return $this->signed($key, $nonce, ['handled' => false, 'reason' => 'invalid_request'], 422);
        }

        $authority = MeetingAuthority::verify($meeting, [
            'operation' => 'lease',
            'generation' => $data['generation'] ?? null,
            'bot_id' => $data['bot_id'] ?? null,
            'phase' => 'live',
        ]);
        $reason = ! $authority['ok'] ? $authority['reason'] : ($meeting->status !== MidaMeeting::STATUS_LIVE ? 'meeting_not_live' : null);
        if ($reason !== null) {
            Log::info("Reunião da Mida #{$meeting->id}: assistente recusado ({$reason})");

            return $this->signed($key, $nonce, ['handled' => false, 'reason' => $reason], 423);
        }

        $heardAt = null;
        if (is_string($data['heard_at'] ?? null) && strlen($data['heard_at']) <= 40) {
            try {
                $heardAt = (int) \Illuminate\Support\Carbon::parse($data['heard_at'])->getPreciseTimestamp(3);
            } catch (\Throwable) {
                $heardAt = null;
            }
        }
        $result = $assistant->handle($meeting, $text, (bool) ($data['follow_up'] ?? false), $heardAt);

        return $this->signed($key, $nonce, [...$result, 'uuid' => $meeting->uuid, 'nonce' => $nonce], 200);
    }
}

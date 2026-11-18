<?php

namespace App\Http\Controllers;

use App\Models\MidaChannelIdentity;
use App\Models\MidaConversation;
use App\Models\User;
use App\Services\Mida\MidaChatService;
use App\Support\MidaAccess;
use App\Support\MidaDailyLimit;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * POST /mida/channel/inbound — LF-1843: a porta de canais da Mida.
 *
 * Um OpenClaw sem modelo (tools/lf-openclaw-doorway) reencaminha cada mensagem
 * recebida (Discord, depois WhatsApp/Telegram) para aqui; a Mida responde como
 * o utilizador LIGADO a essa conta, com as mesmas ferramentas e permissões, mas
 * só a consultar (ver MidaChatService::CHANNEL_READ_ONLY).
 *
 * Autenticação, igual à dos callbacks do worker das reuniões
 * (MidaMeetSignedCallback): `X-Mida-Channel-Signature` = hex HMAC-SHA256(chave,
 * corpo em bruto), um `nonce` no corpo (uso único, 900 s: repetido dá 409), 503
 * com a porta desligada ou sem chave, 401 com assinatura errada. Toda a resposta
 * depois da assinatura vai assinada sobre `<nonce>.<corpo>` no mesmo cabeçalho.
 *
 * Corpo: {channel, account, message_id, text (≤ 4000), direct (true: só mensagens diretas), nonce, sent_at (± 300 s do relógio do servidor)}.
 */
class MidaChannelInboundController extends Controller
{
    public const SIGNATURE_HEADER = 'X-Mida-Channel-Signature';

    public const UNLINKED = 'Esta conta não está ligada a nenhum utilizador da plataforma.';

    public const MAX_BODY_BYTES = 8 * 1024;

    public const MAX_TEXT = 4000;

    private const NONCE_TTL_SECONDS = 900;

    public const MAX_CLOCK_SKEW_SECONDS = 300;

    public function handle(Request $request, MidaChatService $chat): Response
    {
        $key = self::key();
        $raw = $request->getContent();
        if ($key === '') {
            return $this->plain(['error' => 'not_configured'], 503);
        }
        if (strlen($raw) > self::MAX_BODY_BYTES) {
            return $this->plain(['error' => 'payload_too_large'], 413);
        }
        if (! self::signatureOk($request, $raw, $key)) {
            return $this->plain(['error' => 'unauthorized'], 401);
        }

        $data = json_decode($raw, true);
        $nonce = is_array($data) ? ($data['nonce'] ?? null) : null;
        if (! is_string($nonce) || ! preg_match('/^[A-Za-z0-9_-]{16,128}$/', $nonce)) {
            return $this->plain(['error' => 'invalid'], 422);
        }
        // A signed request is good once: a captured one replayed is refused.
        if (! Cache::add('mida-channel-nonce:'.hash('sha256', $nonce), 1, now()->addSeconds(self::NONCE_TTL_SECONDS))) {
            return $this->plain(['error' => 'replayed'], 409);
        }

        // The nonce is remembered for 900 s; a request older (or newer) than
        // 300 s is refused, so a captured one cannot come back after its nonce expired.
        $sentAt = is_string($data['sent_at'] ?? null) ? strtotime($data['sent_at']) : false;
        if ($sentAt === false || abs(time() - $sentAt) > self::MAX_CLOCK_SKEW_SECONDS) {
            return $this->signed($key, $nonce, ['error' => 'stale'], 422);
        }

        // t41 a2 MED on #1480: only a direct message gets a turn. The doorway signs `direct: true`
        // for DMs only; anything else (a group/server message, or a body without the flag) is
        // refused before any lookup, so a person's Mida answer never goes to a shared channel.
        if (($data['direct'] ?? null) !== true) {
            return $this->signed($key, $nonce, ['error' => 'not_direct'], 422);
        }

        $channel = $data['channel'] ?? null;
        $account = $data['account'] ?? null;
        $text = $data['text'] ?? null;
        if (! is_string($channel) || ! in_array($channel, MidaChannelIdentity::CHANNELS, true)
            || ! is_string($account) || $account === '' || strlen($account) > 191
            || ! is_string($text) || trim($text) === '' || mb_strlen($text) > self::MAX_TEXT
            || (isset($data['message_id']) && (! is_string($data['message_id']) || strlen($data['message_id']) > 191))) {
            return $this->signed($key, $nonce, ['error' => 'invalid_request'], 422);
        }

        $user = MidaChannelIdentity::userFor($channel, $account);
        if (! $user) {
            // Only the attempt, never the text; the account id is hashed.
            Log::info('Mida canal: conta não ligada', ['channel' => $channel, 'account' => substr(hash('sha256', $account), 0, 12)]);

            return $this->signed($key, $nonce, ['reply' => self::UNLINKED], 200);
        }
        if ($user->hasRole('Inactive') || ! MidaAccess::forUser($user)) {
            return $this->signed($key, $nonce, ['reply' => 'A Mida não está disponível para esta conta.'], 200);
        }

        $lock = Cache::lock('mida-channel-turn:'.$user->id, 150);
        if (! $lock->get()) {
            return $this->signed($key, $nonce, ['reply' => 'Um momento, ainda estou a tratar do pedido anterior.'], 200);
        }
        $previous = Auth::guard('web')->user();
        try {
            // Tools that call platform controllers read Auth::user().
            Auth::guard('web')->setUser($user);

            return $this->signed($key, $nonce, ['reply' => $this->turn($chat, $user, $channel, trim($text))], 200);
        } catch (Throwable $e) {
            Log::warning('Mida canal: o turno falhou', ['channel' => $channel, 'exception' => $e::class]);

            return $this->signed($key, $nonce, ['error' => 'assistant_failed'], 503);
        } finally {
            if ($previous) {
                Auth::guard('web')->setUser($previous);
            } else {
                Auth::guard('web')->forgetUser();
            }
            $lock->release();
        }
    }

    private function turn(MidaChatService $chat, User $user, string $channel, #[\SensitiveParameter] string $text): string
    {
        // One open conversation per user and channel, in his Mida history.
        $conversation = MidaConversation::where('user_id', $user->id)->where('channel', $channel)->orderByDesc('id')->first()
            ?? MidaConversation::create(['user_id' => $user->id, 'title' => $channel === 'phone' ? 'Telefone' : ucfirst($channel), 'channel' => $channel]);

        // LF-100651 — the daily Mida limit is the user's, whatever door he uses.
        if (! MidaDailyLimit::consume($user)) {
            return MidaDailyLimit::MESSAGE;
        }

        $message = $chat->send($conversation, $user, $text, ['shown_message_id' => null, 'channel' => $channel]);

        return (string) $message->content;
    }

    /**
     * For the throttle limiter: the channel/account/user of a request whose
     * signature is good, or null. Nothing unsigned can spend an account's bucket.
     *
     * @return array{channel: string, account: string, user_id: ?int}|null
     */
    public static function signedAccount(Request $request): ?array
    {
        $key = self::key();
        $raw = $request->getContent();
        if ($key === '' || strlen($raw) > self::MAX_BODY_BYTES || ! self::signatureOk($request, $raw, $key)) {
            return null;
        }
        $data = json_decode($raw, true);
        if (! is_array($data) || ! is_string($data['channel'] ?? null) || ! is_string($data['account'] ?? null)) {
            return null;
        }
        $user = MidaChannelIdentity::userFor($data['channel'], $data['account']);

        return ['channel' => $data['channel'], 'account' => $data['account'], 'user_id' => $user?->id];
    }

    private static function key(): string
    {
        if (! filter_var(config('services.mida.channel_doorway.enabled', false), FILTER_VALIDATE_BOOL)) {
            return '';
        }

        return (string) config('services.mida.channel_doorway.key', '');
    }

    private static function signatureOk(Request $request, string $raw, string $key): bool
    {
        $signature = (string) $request->header(self::SIGNATURE_HEADER, '');

        return preg_match('/^[a-f0-9]{64}$/', $signature) === 1 && hash_equals(hash_hmac('sha256', $raw, $key), $signature);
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

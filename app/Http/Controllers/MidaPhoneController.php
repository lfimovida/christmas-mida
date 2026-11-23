<?php

namespace App\Http\Controllers;

use App\Models\MidaChannelIdentity;
use App\Models\MidaPhoneCall;
use App\Services\Mida\Phone\MidaPhoneClientAssistant;
use App\Services\Mida\Phone\MidaPhoneHolderMatcher;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * LF-101089 — a Mida ao telefone com quem liga de um número que não é de um
 * colaborador. Quatro rotas do worker das chamadas (tools/mida-calls), todas
 * assinadas como a porta de canais (MidaChannelInboundController: HMAC do corpo
 * em X-Mida-Channel-Signature, nonce de uso único partilhado com essa porta,
 * sent_at ± 300 s, resposta assinada sobre «<nonce>.<corpo>»):
 *
 *  - POST /mida/phone/lookup  {account}                → {match: none|ambiguous|one, call_ref, can_verify}
 *    (`match` is for the worker's logs only: every caller hears the same steps, known or not)
 *  - POST /mida/phone/verify  {account, call_ref, digits} (últimos 4 do NIF) → {verified, tries_left, locked}
 *  - POST /mida/phone/turn    {account, call_ref, text} → {reply}
 *  - POST /mida/phone/end     {account, call_ref}       → {ok}
 *
 * O worker nunca recebe nome, processo nem número de processo: só o que precisa
 * para decidir o passo seguinte. O `call_ref` só serve com o mesmo número que o
 * abriu (caller_hash), dura 2 h e acaba no /end.
 *
 * Desligada por omissão (MIDA_PHONE_CLIENTS_ENABLED); ligada, só atende os
 * números de MIDA_PHONE_CLIENT_NUMBERS («*» = todos; André 19/11, fase de teste).
 */
class MidaPhoneController extends Controller
{
    public const NONCE_TTL_SECONDS = 900;

    public const CALL_TTL_MINUTES = 120;

    /** Wrong NIF answers per call, then per number per Lisbon day (then locked until tomorrow). */
    public const TRIES_PER_CALL = 2;

    public const WRONG_PER_DAY = 3;

    public const MAX_TEXT = 2000;

    public const BUDGET_MESSAGE = 'Por hoje já não consigo responder a mais pedidos por telefone. Pode contactar o seu consultor ou o escritório da L&F.';

    public function lookup(Request $request): Response
    {
        $open = $this->open($request);
        if ($open instanceof Response) {
            return $open;
        }
        [$data, $key, $nonce, $e164] = $open;

        $found = MidaPhoneHolderMatcher::match($e164);
        $hash = MidaPhoneCall::callerHash($e164);
        $call = MidaPhoneCall::create([
            'call_ref' => Str::random(40),
            'caller_hash' => $hash,
            'match' => $found['match'],
            'proposal_id' => $found['proposal']?->id,
            'acting_user_id' => $found['proposal']?->responsibleConsultant()?->id,
        ]);

        return $this->signed($key, $nonce, [
            'match' => $found['match'],
            'call_ref' => $call->call_ref,
            // Every number is asked for the check (unless locked today), known or not.
            'can_verify' => ! self::lockedToday($hash),
        ], 200);
    }

    public function verify(Request $request): Response
    {
        $open = $this->open($request);
        if ($open instanceof Response) {
            return $open;
        }
        [$data, $key, $nonce, $e164] = $open;
        $call = $this->call($data, $e164);
        if (! $call) {
            return $this->signed($key, $nonce, ['error' => 'unknown_call'], 404);
        }
        $hash = $call->caller_hash;
        if ($call->verified()) {
            return $this->signed($key, $nonce, ['verified' => true, 'tries_left' => 0, 'locked' => false], 200);
        }
        // An unknown or ambiguous number goes through the very same steps below (the same tries,
        // the same lock): what the caller hears never tells whether the number is on file.
        if (self::lockedToday($hash) || $call->verify_failures >= self::TRIES_PER_CALL) {
            return $this->signed($key, $nonce, ['verified' => false, 'tries_left' => 0, 'locked' => self::lockedToday($hash)], 200);
        }

        $digits = $data['digits'] ?? null;
        if (! is_string($digits) || ! preg_match('/^\d{4}$/', $digits)) {
            // Like the staff PIN: something that is not 4 digits (a mishearing) spends no try.
            return $this->signed($key, $nonce, ['verified' => false, 'invalid' => true, 'tries_left' => $this->triesLeft($call), 'locked' => false], 200);
        }

        // The candidates again, from the number that is calling now, on the call's process only.
        $found = MidaPhoneHolderMatcher::match($e164);
        $holders = $call->match === MidaPhoneCall::MATCH_ONE && $call->proposal_id !== null
            && $found['match'] === MidaPhoneCall::MATCH_ONE && (int) $found['proposal']->id === (int) $call->proposal_id
            ? $found['holders'] : [];
        $winner = null;
        foreach ($holders as $holder) {
            $last4 = MidaPhoneHolderMatcher::nifLast4($holder->nif);
            // Every candidate is compared (no early exit), in constant time.
            if ($last4 !== null && hash_equals($last4, $digits) && $winner === null) {
                $winner = $holder;
            }
        }

        if ($winner) {
            $call->forceFill([
                'account_holder_id' => $winner->id,
                'verify_method' => 'nif4',
                'verified_at' => now(),
                'acting_user_id' => $found['proposal']->responsibleConsultant()?->id,
            ])->save();

            return $this->signed($key, $nonce, ['verified' => true, 'tries_left' => 0, 'locked' => false], 200);
        }

        $call->forceFill(['verify_failures' => $call->verify_failures + 1, 'verify_method' => 'nif4'])->save();
        $wrong = self::countWrong($hash);
        Log::info('Mida telefone: verificação falhada', ['call' => $call->id, 'wrong_today' => $wrong]);

        return $this->signed($key, $nonce, ['verified' => false, 'tries_left' => $this->triesLeft($call), 'locked' => self::lockedToday($hash)], 200);
    }

    public function turn(Request $request, MidaPhoneClientAssistant $assistant): Response
    {
        $open = $this->open($request);
        if ($open instanceof Response) {
            return $open;
        }
        [$data, $key, $nonce, $e164] = $open;
        $text = $data['text'] ?? null;
        if (! is_string($text) || trim($text) === '' || mb_strlen($text) > self::MAX_TEXT) {
            return $this->signed($key, $nonce, ['error' => 'invalid_request'], 422);
        }
        $call = $this->call($data, $e164);
        if (! $call) {
            return $this->signed($key, $nonce, ['error' => 'unknown_call'], 404);
        }

        // One lock per call: two calls (even of the same consultant) never wait on each other.
        $lock = Cache::lock('mida-phone-turn:'.$call->id, 60);
        if (! $lock->get()) {
            return $this->signed($key, $nonce, ['reply' => 'Um momento, ainda estou a tratar do pedido anterior.'], 200);
        }
        try {
            $this->dropStaleVerification($call);
            // A budget per number and Lisbon day, apart from the consultant's own Mida limit.
            if (! self::spendBudget($call->caller_hash)) {
                return $this->signed($key, $nonce, ['reply' => self::BUDGET_MESSAGE], 200);
            }

            return $this->signed($key, $nonce, ['reply' => $assistant->reply($call->fresh(), trim($text))], 200);
        } catch (Throwable $e) {
            Log::warning('Mida telefone: o turno falhou', ['call' => $call->id, 'exception' => $e::class]);

            return $this->signed($key, $nonce, ['error' => 'assistant_failed'], 503);
        } finally {
            $lock->release();
        }
    }

    public function end(Request $request): Response
    {
        $open = $this->open($request);
        if ($open instanceof Response) {
            return $open;
        }
        [$data, $key, $nonce, $e164] = $open;
        $call = $this->call($data, $e164);
        if ($call) {
            $call->forceFill(['ended_at' => now()])->save();
        }

        return $this->signed($key, $nonce, ['ok' => true], 200);
    }

    /**
     * The checks every route shares. Returns [data, key, nonce, E.164] or the refusal.
     *
     * @return array{0: array, 1: string, 2: string, 3: string}|Response
     */
    private function open(Request $request): array|Response
    {
        $key = MidaChannelInboundController::key();
        $raw = $request->getContent();
        // LF-101120: with no key there is nothing to sign against, so no
        // endpoint either (404). With a key, the signature comes BEFORE the
        // flags: an unsigned caller learns nothing about whether the phone
        // line is on (it used to get 503 not_configured, signed or not).
        if ($key === '') {
            return $this->plain(['error' => 'not_found'], 404);
        }
        if (strlen($raw) > MidaChannelInboundController::MAX_BODY_BYTES) {
            return $this->plain(['error' => 'payload_too_large'], 413);
        }
        if (! MidaChannelInboundController::signatureOk($request, $raw, $key)) {
            return $this->plain(['error' => 'unauthorized'], 401);
        }
        if (! filter_var(config('services.mida.phone_clients.enabled', false), FILTER_VALIDATE_BOOL)
            || ! filter_var(config('services.mida.enabled', false), FILTER_VALIDATE_BOOL)) {
            return $this->plain(['error' => 'not_configured'], 503);
        }
        $data = json_decode($raw, true);
        $nonce = is_array($data) ? ($data['nonce'] ?? null) : null;
        if (! is_string($nonce) || ! preg_match('/^[A-Za-z0-9_-]{16,128}$/', $nonce)) {
            return $this->plain(['error' => 'invalid'], 422);
        }
        // The same nonce space as the channel doorway: a request signed for one route is good once, anywhere.
        if (! Cache::add('mida-channel-nonce:'.hash('sha256', $nonce), 1, now()->addSeconds(self::NONCE_TTL_SECONDS))) {
            return $this->plain(['error' => 'replayed'], 409);
        }
        $sentAt = is_string($data['sent_at'] ?? null) ? strtotime($data['sent_at']) : false;
        if ($sentAt === false || abs(time() - $sentAt) > MidaChannelInboundController::MAX_CLOCK_SKEW_SECONDS) {
            return $this->signed($key, $nonce, ['error' => 'stale'], 422);
        }
        $account = $data['account'] ?? null;
        if (($data['channel'] ?? null) !== 'phone' || ! is_string($account) || PhoneNumber::toE164($account) !== $account) {
            return $this->signed($key, $nonce, ['error' => 'invalid_request'], 422);
        }
        // A staff number is the staff path (/mida/channel/inbound with its PIN), never this one.
        if (MidaChannelIdentity::userFor('phone', $account) !== null) {
            return $this->signed($key, $nonce, ['error' => 'staff_number'], 422);
        }
        // Test phase (André 19/11): a number off the list is not answered at all (the worker rejects the call).
        if (! MidaPhoneHolderMatcher::numberAllowed($account)) {
            return $this->signed($key, $nonce, ['error' => 'not_allowed'], 403);
        }

        return [$data, $key, $nonce, $account];
    }

    /** The call of this ref, only for the number that opened it, still open and younger than 2 h. */
    private function call(array $data, string $e164): ?MidaPhoneCall
    {
        $ref = $data['call_ref'] ?? null;
        if (! is_string($ref) || ! preg_match('/^[A-Za-z0-9]{40}$/', $ref)) {
            return null;
        }
        $call = MidaPhoneCall::where('call_ref', $ref)->first();
        if (! $call || ! hash_equals($call->caller_hash, MidaPhoneCall::callerHash($e164))
            || $call->ended_at !== null || $call->created_at->lt(now()->subMinutes(self::CALL_TTL_MINUTES))) {
            return null;
        }

        return $call;
    }

    /** A verification holds only while that holder is still on that live process. */
    private function dropStaleVerification(MidaPhoneCall $call): void
    {
        if (! $call->verified()) {
            return;
        }
        $holderProposal = $call->holder?->fundingProposal?->proposal;
        if ($holderProposal && (int) $holderProposal->id === (int) $call->proposal_id && MidaPhoneHolderMatcher::isLive($holderProposal)) {
            return;
        }
        $call->forceFill(['verified_at' => null, 'account_holder_id' => null])->save();
    }

    private function triesLeft(MidaPhoneCall $call): int
    {
        return max(0, min(self::TRIES_PER_CALL - $call->verify_failures, self::WRONG_PER_DAY - self::wrongToday($call->caller_hash)));
    }

    private static function dayKey(string $prefix, string $hash): string
    {
        return $prefix.$hash.':'.now('Europe/Lisbon')->toDateString();
    }

    private static function wrongToday(string $hash): int
    {
        return (int) Cache::get(self::dayKey('mida-phone-wrong:', $hash), 0);
    }

    private static function lockedToday(string $hash): bool
    {
        return self::wrongToday($hash) >= self::WRONG_PER_DAY;
    }

    private static function countWrong(string $hash): int
    {
        $key = self::dayKey('mida-phone-wrong:', $hash);
        Cache::add($key, 0, now()->addDays(2));

        return (int) Cache::increment($key);
    }

    private static function spendBudget(string $hash): bool
    {
        $key = self::dayKey('mida-phone-budget:', $hash);
        Cache::add($key, 0, now()->addDays(2));

        return (int) Cache::increment($key) <= max(1, (int) config('services.mida.phone_clients.daily_turns', 60));
    }

    private function signed(string $key, string $nonce, array $payload, int $status): Response
    {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return response($body, $status, [
            'Content-Type' => 'application/json',
            MidaChannelInboundController::SIGNATURE_HEADER => hash_hmac('sha256', $nonce.'.'.$body, $key),
        ]);
    }

    private function plain(array $payload, int $status): Response
    {
        return response(json_encode($payload), $status, ['Content-Type' => 'application/json']);
    }
}

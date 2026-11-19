<?php

namespace App\Services\MidaMeet;

use App\Models\MidaConversation;
use App\Models\MidaMeeting;
use App\Models\MidaMessage;
use App\Models\User;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaConfirmation;
use App\Services\Mida\MidaFragmentStore;
use App\Services\Mida\MidaWriteGate;
use App\Support\MidaAccess;
use App\Support\MidaLinkPolicy;
use App\Support\MidaDailyLimit;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;
use Throwable;

/**
 * LF-100582 (André 30/10) — «Mida, cria uma proposta de seguro para o João
 * Teste» numa reunião. The worker forwards what was said to Mida
 * (/api/mida-meet/{uuid}/assistant); this runs the chat's own turn
 * (MidaChatService, MidaToolRegistry, MidaWriteGate) AS THE ORGANISER
 * (`requested_by`), whoever spoke, with the tools the organiser's role is
 * offered on the platform, in one Mida conversation per meeting.
 *
 * Writes: the chat's write gate is unchanged. A preview the turn presented is
 * bound to the meeting (one at a time) and Mida asks out loud «Confirma …?».
 * Only an unambiguous spoken yes (MidaConfirmation) in the meeting's next
 * turn, within CONFIRM_SECONDS, executes it: the server, not the model, turns
 * that yes into «confirmo M-XXXX» for that bound action. This is the meeting's
 * equivalent of the chat's «Confirmar» button (decision on LF-100582); in the
 * chat a spoken «sim» still never executes. Anything else (a «não», another
 * request, the window passing) cancels the action, and a yes with nothing
 * bound executes nothing.
 */
final class MeetingAssistant
{
    public const CONFIRM_SECONDS = 120;

    private const MAX_SPOKEN = 600;

    public function __construct(private readonly MidaChatService $chat) {}

    /**
     * @return array{handled: bool, reply: string, links: list<array{label: string, url: string}>, awaiting_confirmation: bool, expires_at: ?string, executed: list<string>, reason?: string}
     */
    /**
     * @param  ?int  $heardAtMs  when the worker heard the utterance (epoch ms); a yes heard before the
     *                           question was bound is not its answer
     */
    public function handle(MidaMeeting $meeting, #[SensitiveParameter] string $text, bool $followUp, ?int $heardAtMs = null): array
    {
        $organizer = User::find($meeting->requested_by);
        if (! $organizer || $organizer->hasRole('Inactive') || ! MidaAccess::forUser($organizer)) {
            return self::unhandled('organizer_unavailable');
        }

        $lock = Cache::lock('mida-meet-assistant:'.$meeting->id, 150);
        if (! $lock->get()) {
            return self::reply('Um momento, ainda estou a tratar do pedido anterior.');
        }
        $previous = Auth::guard('web')->user();
        try {
            // Write tools run the platform's controllers, which read Auth::user().
            Auth::guard('web')->setUser($organizer);

            return $this->turn($meeting->fresh(), $organizer, trim($text), $followUp, $heardAtMs);
        } finally {
            if ($previous) {
                Auth::guard('web')->setUser($previous);
            } else {
                Auth::guard('web')->forgetUser();
            }
            $lock->release();
        }
    }

    private function turn(MidaMeeting $meeting, User $organizer, #[SensitiveParameter] string $text, bool $followUp, ?int $heardAtMs): array
    {
        $conversation = $this->conversation($meeting, $organizer);
        $gate = app(MidaWriteGate::class);
        // «Sim, Mida.»: her name is how the room addresses her, not part of the answer.
        $named = MidaConfirmation::parse(trim(preg_replace('/\bmida\b[\s,.!:;]*/iu', ' ', $text) ?? ''));
        $saysYes = $named !== null;
        $bound = $meeting->assistant_pending_action_id;

        if ($bound !== null) {
            $expired = $meeting->assistant_pending_expires_at === null || $meeting->assistant_pending_expires_at->isPast();
            // A yes counts only as THE answer to the question: sent as its follow-up and heard
            // after the action was bound. A «sim» said earlier (queued while the first request
            // was still running) or out of that context confirms nothing and leaves the question open.
            if (! $expired && $saysYes && (! $followUp || $heardAtMs === null
                || $meeting->assistant_pending_bound_ms === null || $heardAtMs < $meeting->assistant_pending_bound_ms)) {
                Log::info('Reunião da Mida #'.$meeting->id.': «sim» fora da resposta à pergunta ignorado');

                return self::reply('');
            }
            // One shot: whatever this turn is, the binding is used up.
            $this->bind($meeting, null);
            if ($expired) {
                $gate->supersede((int) $bound, $organizer, (int) $conversation->id);
                if ($saysYes || $followUp) {
                    return self::reply('A confirmação expirou e não fiz nada. Se quiser, peça outra vez.');
                }
            } elseif ($saysYes) {
                return $this->confirm($conversation, $organizer, (int) $bound, $named);
            } else {
                $gate->supersede((int) $bound, $organizer, (int) $conversation->id);
                if ($followUp) {
                    return self::reply('Está bem, não fiz nada.');
                }
            }
        }
        if ($followUp) {
            // A yes/no heard without the wake word, with nothing to confirm: stay quiet.
            return self::reply('');
        }
        if ($saysYes) {
            // A yes never reaches the chat without a bound action (it would answer «toque em Confirmar»).
            return self::reply('Não há nenhuma ação por confirmar.');
        }

        // LF-100651 — o limite diário da Mida vale também aqui (é o chat do organizador).
        if (! MidaDailyLimit::consume($organizer)) {
            return self::reply(MidaDailyLimit::MESSAGE);
        }

        try {
            $message = $this->chat->send($conversation, $organizer, $text, ['shown_message_id' => null, 'voice' => true, 'meeting' => true]);
        } catch (Throwable $e) {
            Log::warning('Reunião da Mida #'.$meeting->id.': o assistente falhou', ['exception' => $e::class]);

            return self::unhandled('assistant_failed');
        }

        $presented = DB::table('mida_write_actions')->where('user_id', $organizer->id)->where('conversation_id', $conversation->id)
            ->where('presented_message_id', $message->id)->whereNull('consumed_at')->whereNull('superseded_at')
            ->where('expires_at', '>', now())->orderBy('id')->get();
        $rendered = app(MidaFragmentStore::class)->rendered((int) $message->id);
        if ($presented->count() > 1) {
            foreach ($presented as $action) {
                $gate->supersede((int) $action->id, $organizer, (int) $conversation->id);
            }

            return self::reply('Numa reunião confirmo uma ação de cada vez. Peça-me só uma, por favor.', self::links($rendered, $message));
        }
        if ($presented->count() === 1) {
            $action = $presented->first();
            $expires = now()->addSeconds(self::CONFIRM_SECONDS);
            $this->bind($meeting, (int) $action->id, $expires);

            return [...self::reply(self::question($rendered, (string) $action->reference, (string) $action->tool), self::links($rendered, $message)),
                'awaiting_confirmation' => true, 'expires_at' => $expires->copy()->utc()->format('Y-m-d\TH:i:s\Z')];
        }

        return self::reply(self::spoken($rendered), self::links($rendered, $message));
    }

    /** The spoken yes, bound by the server to the one action it asked about. */
    private function confirm(MidaConversation $conversation, User $organizer, int $actionId, array $named): array
    {
        // Pilot safety: with MIDA_MEET_VOICE_WRITES off a spoken yes executes nothing.
        if (! filter_var(config('services.mida_meet.voice_writes', false), FILTER_VALIDATE_BOOL)) {
            app(MidaWriteGate::class)->supersede($actionId, $organizer, (int) $conversation->id);

            return self::reply(\App\Services\Mida\MidaChatService::MEETING_READ_ONLY.' Não fiz nada.');
        }
        $action = DB::table('mida_write_actions')->where('id', $actionId)->where('user_id', $organizer->id)
            ->where('conversation_id', $conversation->id)->whereNotNull('presented_at')
            ->whereNull('consumed_at')->whereNull('superseded_at')->where('expires_at', '>', now())->first();
        if (! $action) {
            return self::reply('Essa ação já não está por confirmar, por isso não fiz nada.');
        }
        // «confirmo M-XXXX» naming another action is not a yes to this one.
        if ($named !== [] && $named !== [(string) $action->reference]) {
            app(MidaWriteGate::class)->supersede($actionId, $organizer, (int) $conversation->id);

            return self::reply('Essa não é a ação que lhe perguntei, por isso não fiz nada.');
        }
        // LF-100651 — a confirmação também é um turno da IA: no limite, nada é feito.
        if (! MidaDailyLimit::consume($organizer)) {
            app(MidaWriteGate::class)->supersede($actionId, $organizer, (int) $conversation->id);

            return self::reply(MidaDailyLimit::MESSAGE.' Não fiz nada.');
        }
        $message = null;
        try {
            $message = $this->chat->send($conversation, $organizer, 'confirmo '.$action->reference,
                ['shown_message_id' => (int) $action->presented_message_id, 'voice' => false, 'meeting' => true]);
        } catch (Throwable $e) {
            Log::warning('Reunião da Mida: a confirmação falhou', ['action' => $actionId, 'exception' => $e::class]);
        }
        $done = DB::table('mida_write_actions')->where('id', $actionId)->whereNotNull('consumed_at')->exists();
        if (! $done) {
            return self::reply($message ? 'Não consegui fazer isso. '.self::spoken(app(MidaFragmentStore::class)->rendered((int) $message->id))
                : 'Não consegui confirmar se a ação foi feita. Verifique na plataforma, por favor.');
        }
        $rendered = $message ? app(MidaFragmentStore::class)->rendered((int) $message->id) : '';

        return [...self::reply(self::spoken($rendered) ?: 'Feito.', $message ? self::links($rendered, $message) : []), 'executed' => [(string) $action->reference]];
    }

    private function conversation(MidaMeeting $meeting, User $organizer): MidaConversation
    {
        $conversation = $meeting->assistant_conversation_id
            ? MidaConversation::whereKey($meeting->assistant_conversation_id)->where('user_id', $organizer->id)->first() : null;
        if (! $conversation) {
            $conversation = MidaConversation::create(['user_id' => $organizer->id, 'title' => mb_substr('Reunião: '.$meeting->title, 0, 120)]);
            $meeting->forceFill(['assistant_conversation_id' => $conversation->id])->save();
        }

        return $conversation;
    }

    private function bind(MidaMeeting $meeting, ?int $actionId, $expires = null): void
    {
        $meeting->forceFill(['assistant_pending_action_id' => $actionId, 'assistant_pending_expires_at' => $actionId ? $expires : null,
            'assistant_pending_bound_ms' => $actionId ? (int) now()->getPreciseTimestamp(3) : null])->save();
    }

    /** «Confirma: Iniciar proposta de seguro, Nome João Teste…?» from the server-rendered block, never the model's prose. */
    public static function question(#[SensitiveParameter] string $rendered, string $reference, string $tool): string
    {
        $title = str_replace('_', ' ', $tool);
        $fields = [];
        if (preg_match('/\*\*Ação por confirmar \('.preg_quote($reference, '/').'\): (.+?)\*\*\n((?:- [^\n]*\n?)*)/u', $rendered, $m)) {
            $title = $m[1];
            foreach (preg_split('/\n/u', trim($m[2])) as $line) {
                if (preg_match('/^- ([^:]+): (.+)$/u', trim($line), $f)) {
                    $fields[] = $f[1].' '.mb_substr(trim($f[2]), 0, 80);
                }
            }
        }
        $details = $fields === [] ? '' : ' — '.implode('; ', array_slice($fields, 0, 5));

        return 'Confirma: '.self::plainText($title).self::plainText($details).'? Diga «sim» para confirmar ou «não» para cancelar.';
    }

    /** Markdown answer → a few spoken sentences: no action blocks, links, lists or references. */
    public static function spoken(#[SensitiveParameter] string $content): string
    {
        $text = preg_replace('/\*\*Ação por confirmar \(M-[A-Z0-9]{4}\):.*?(?:\n|$)(?:- [^\n]*(?:\n|$))*(?:Nada foi alterado\.[^\n]*)?/u', ' ', $content) ?? '';
        $text = preg_replace('/Ação M-[A-Z0-9]{4} executada: /u', 'Feito: ', $text) ?? '';
        $text = preg_replace('/\[([^\]]+)\]\([^)\s]+\)/u', '$1', $text) ?? '';
        $text = preg_replace('#https?://\S+#u', '', $text) ?? '';
        $text = self::plainText($text);
        if (mb_strlen($text) > self::MAX_SPOKEN) {
            $cut = mb_substr($text, 0, self::MAX_SPOKEN);
            $end = max(mb_strrpos($cut, '. ') ?: 0, mb_strrpos($cut, '? ') ?: 0, mb_strrpos($cut, '! ') ?: 0);
            $text = $end > 80 ? mb_substr($cut, 0, $end + 1) : rtrim($cut).'…';
        }

        return $text;
    }

    private static function plainText(string $text): string
    {
        $text = preg_replace('/(\*\*|__|`|^#+\s*|^\s*[-*]\s+)/mu', '', $text) ?? '';

        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    /** @return list<array{label: string, url: string}> */
    private static function links(#[SensitiveParameter] string $rendered, MidaMessage $message): array
    {
        $links = [];
        if (preg_match_all('/\[([^\]]{1,120})\]\(((?:https?:\/\/|\/)[^)\s]{1,500})\)/u', $rendered, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                // LF-100882 — the worker shows these links in the meeting: only the allowed destinations.
                if (MidaLinkPolicy::allows($m[2])) {
                    $links[] = ['label' => $m[1], 'url' => $m[2]];
                }
            }
        }
        $navigation = $message->navigation ?? null;
        if (is_array($navigation) && is_string($navigation['url'] ?? null)) {
            $links[] = ['label' => (string) ($navigation['label'] ?? 'Abrir'), 'url' => $navigation['url']];
        }

        return array_slice(array_values(array_unique($links, SORT_REGULAR)), 0, 5);
    }

    private static function reply(string $text, array $links = []): array
    {
        return ['handled' => true, 'reply' => $text, 'links' => $links, 'awaiting_confirmation' => false, 'expires_at' => null, 'executed' => []];
    }

    private static function unhandled(string $reason): array
    {
        return ['handled' => false, 'reply' => '', 'links' => [], 'awaiting_confirmation' => false, 'expires_at' => null, 'executed' => [], 'reason' => $reason];
    }
}

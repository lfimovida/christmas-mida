<?php

namespace App\Services\Mida;

use App\Models\MidaConversation;
use App\Models\MidaMessage;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use SensitiveParameter;

/**
 * LF-1919 — Mida's voice through Azure OpenAI gpt-realtime, as a configuration
 * option (MIDA_VOICE_ENGINE=realtime). Off by default: `speech` keeps today's
 * chain (Azure Speech STT → the chat → Azure TTS + visemes) untouched.
 *
 * Every value lives in config('services.mida.realtime'); this class only
 * normalises it (an invalid value falls back to the documented default).
 *
 * The browser talks to Azure directly over WebRTC with an EPHEMERAL client
 * secret minted here; the resource key never leaves the server. The session is
 * configured here, not by the browser: Mida's system prompt for this user, the
 * European-Portuguese rule and the tools this user's role is offered.
 *
 * Tools never run in the browser or at Azure: the model's function call comes
 * back to POST /web-api/mida/realtime/tool, which runs it through the SAME
 * registry path as the chat (MidaToolRegistry::executeForChat: role re-check,
 * effective args, source validation). A write is always a dry run here: spoken
 * words never confirm a write in the chat either (MidaWriteGate::VOICE_NOT_ACCEPTED),
 * so a voice session can preview an action but never execute it.
 *
 * Azure GA shape, verified on 20/11/2026 against
 * https://learn.microsoft.com/en-us/azure/ai-foundry/openai/how-to/realtime-audio-webrtc
 * (page updated 09/11/2026):
 *  - POST https://<resource>.openai.azure.com/openai/v1/realtime/client_secrets, NO
 *    api-version parameter («generally available for WebRTC»), auth by `api-key`
 *    header or Entra bearer; body {session: {type: "realtime", model: <deployment>,
 *    instructions, audio: {output: {voice}}}}; the ephemeral token is the response's
 *    top-level `value` (the OpenAI shape also carries `expires_at`, unix seconds,
 *    which we read when present).
 *  - The browser POSTs its SDP offer to <resource>/openai/v1/realtime/calls with
 *    `Authorization: Bearer <ephemeral>` and Content-Type application/sdp.
 *  - The docs' sample adds `?webrtcfilter=on` to keep the instructions private, but
 *    that filter drops every event except transcripts and speech start/stop, the
 *    function-call events included. Tools need those events in the browser, so the
 *    filter is NOT used: the browser can read its own session's instructions (the
 *    same prompt the chat builds for this user; no secret, no memory block), and a
 *    tool it might add to the session still has to pass runTool()'s role check.
 *  - `expires_after`, `turn_detection` (server_vad threshold / prefix_padding_ms /
 *    silence_duration_ms, semantic_vad eagerness, null = manual turns) and
 *    `max_output_tokens` are not on the Azure page: its reference
 *    (https://learn.microsoft.com/en-us/azure/ai-foundry/openai/realtime-audio-reference)
 *    says Azure «follows the OpenAI Realtime API specification», and they are taken
 *    from that spec. Each is sent only when configured; unset, Azure's default applies.
 */
final class MidaRealtimeSession
{
    public const ENGINE_SPEECH = 'speech';

    public const ENGINE_REALTIME = 'realtime';

    public const ENGINE_HYBRID = 'hybrid';

    public const SPEAKER_AZURE = 'azure';

    public const SPEAKER_REALTIME = 'realtime';

    /** LF-1919 FAIL 1: the browser transcribes the person with the chain's Azure Speech pt-PT recogniser. */
    public const USER_TRANSCRIPTION_SPEECH = 'speech';

    /** The realtime resource's own transcription deployment (transcription_model). */
    public const USER_TRANSCRIPTION_REALTIME = 'realtime';

    public const DEFAULT_VOICES = ['marin', 'cedar', 'coral', 'shimmer'];

    /**
     * Never offered by voice, whatever MIDA_REALTIME_EXCLUDED_TOOLS says (that variable can
     * only ADD tools): memory writes (remember is refused whenever the prompt holds process
     * data, which a live session cannot track), navigation/page/browser (they act on the
     * chat's page) and the process emails (never sent to a tool-enabled round-trip).
     */
    public const ALWAYS_EXCLUDED_TOOLS = ['remember', 'forget', 'navigate_platform', 'open_page',
        'get_process_email_context',
        \App\Services\Mida\Browser\MidaBrowser::TOOL, \App\Services\Mida\Browser\MidaBrowser::SITE_TOOL];

    public const TURN_DETECTIONS = ['server_vad', 'semantic_vad', 'none'];

    public const EAGERNESS = ['low', 'medium', 'high', 'auto'];

    public const FALLBACKS = ['speech', 'none'];

    /** Assumed life of a client secret when neither Azure nor MIDA_REALTIME_SECRET_TTL says: the shortest plausible. */
    public const ASSUMED_TTL = 60;

    /** Spoken to the model on every write: nothing ran, and how the person can do it. */
    public const VOICE_WRITE_NOTICE = 'Pré-visualização apenas: nada foi alterado. Por voz a Mida nunca executa ações. '
        .'Diga à pessoa, numa frase curta, o que ficaria feito e que, para o executar, deve pedi-lo por escrito na conversa da Mida, onde poderá confirmar.';

    /**
     * LF-1953 part 3 (André 23/11) — the preview is on the person's screen with a «Confirmar»
     * button (the written path of the conversation executes it); a spoken «sim» never does.
     */
    public const VOICE_TAP_NOTICE = 'Pré-visualização apenas: nada foi alterado. A ação %s está no ecrã com um botão «Confirmar». '
        .'Fale diretamente com quem está a ouvir, numa frase curta: diga o que ficaria feito e termine com «Para executar, toque em Confirmar %s no ecrã, ou escreva confirmo %s.» '
        .'Nunca fale dela na terceira pessoa («a pessoa deve confirmar»). Por voz a Mida nunca executa ações: um «sim» falado não confirma.';

    /** LF-1953 (André 23/11: «she sounds verbose») — falado é ainda mais curto que escrito. */
    public const VOICE_BREVITY_RULE = 'Fale no máximo 2 frases curtas por resposta: diga primeiro o número ou o dado pedido, sem introdução nem resumo; nunca leia listas inteiras em voz alta (diga o total e os 2 ou 3 primeiros, e pergunte se quer mais); nunca leia links. '
        .'Exceção: o campo «atenção» ou «efeitos» de uma pré-visualização lê-se sempre por inteiro, antes de pedir a confirmação, mesmo que passe das 2 frases. ';

    public const EUROPEAN_PORTUGUESE_RULE = 'REGRA CRÍTICA — FALA EM PORTUGUÊS EUROPEU: está a FALAR em voz alta, com sotaque e vocabulário de Portugal (PT-PT), nunca do Brasil. '
        .'Diga «telemóvel» (nunca «celular»), «ecrã» (nunca «tela»), «utilizador» (nunca «usuário»), «ficheiro» (nunca «arquivo»), «equipa» (nunca «time»), «autocarro», «pequeno-almoço». '
        .'Use «estou a fazer», «estou a consultar» (nunca o gerúndio brasileiro «estou fazendo», «estou consultando»). '
        .'Trate a pessoa por «você» ou pelo nome, nunca por «a gente»; pronomes à portuguesa («diga-me», «envio-lhe»), nunca «me diga», «te envio». '
        // DEV 23/11 (t42 Chrome of hybrid: «ajudar você»; Francisco: «ouvi-la» e depois «encaminhá-lo» na mesma conversa).
        .'«Você» nunca vem depois do verbo nem de uma preposição: diga «posso ajudar?», «envio-lhe», «para si», nunca «ajudar você», «para você», «com você». '
        .'Não sabe o género da pessoa: evite pronomes com género sobre ela («ouvi-la», «encaminhá-lo», «obrigado/obrigada» dirigido a ela); prefira frases sem eles («posso ouvir o pedido», «vou encaminhar o pedido»). '
        .'Fale de forma natural e breve: no máximo três frases por resposta, sem listas, sem tabelas, sem markdown e sem ler URLs. Números e datas por extenso como se diz em Portugal. '
        .self::EUROPEAN_PORTUGUESE_ACCENT;

    /**
     * LF-1919 (André 20/11, opção 2): o vocabulário já era de Portugal, mas a VOZ
     * soava brasileira. A pronúncia é descrita em sons, que é o que o modelo de
     * áudio segue: vogais átonas reduzidas, «s» chiado, «t»/«d» duros.
     */
    public const EUROPEAN_PORTUGUESE_ACCENT = 'SOTAQUE: você é portuguesa, de Lisboa, e fala SEMPRE com pronúncia de Portugal, nunca com sotaque brasileiro. '
        .'As vogais átonas quase desaparecem («telefone» soa «tlefone», «pequeno» soa «p\'queno», «processo» soa «prucéssu») e o «e» final quase não se ouve («tarde», «sete», «este»). '
        .'O «s» no fim da palavra ou antes de consoante soa «ch» («os processos» soa «uch prucéssuch», «está» soa «ichtá», «mesmo» soa «mejmu»). '
        .'«t» e «d» antes de «i» ou «e» ficam duros, NUNCA «tchi» nem «dji» («dia», «tarde», «noite», «gente», «diferente»). '
        .'O «l» no fim é escuro («Portugal», «mil»); o «r» no início da palavra é forte. '
        .'Ritmo de Portugal: frases mais rápidas e secas, vogais fechadas, sem cantar as frases nem esticar as vogais. '
        .'Diga «está bem» (nunca «tá bom»), «registo», «contacto», «facto», «equipa», «propostas»; verbos na terceira pessoa com «você» ou pelo nome, nunca «tu». ';

    public function __construct(private readonly MidaToolRegistry $tools) {}

    private static function cfg(string $key, mixed $default = null): mixed
    {
        return config('services.mida.realtime.'.$key, $default);
    }

    /** A number from config within [$min, $max], else $default (null = "not configured"). */
    private static function number(string $key, int|float|null $default, bool $integer, float $min = 0, ?float $max = null): int|float|null
    {
        $raw = self::cfg($key);
        if (! is_numeric($raw) || (float) $raw < $min || ($max !== null && (float) $raw > $max)) {
            return $default;
        }

        return $integer ? (int) $raw : (float) $raw;
    }

    /** @return list<string> a comma-separated config list, trimmed and lower-cased */
    private static function list(string $key): array
    {
        $raw = self::cfg($key);
        $items = is_array($raw) ? $raw : explode(',', (string) $raw);

        return array_values(array_unique(array_filter(array_map(fn ($v) => trim((string) $v), $items), fn ($v) => $v !== '')));
    }

    /**
     * `realtime` or `hybrid` only when configured so; anything else (unset, "",
     * `chain`, a typo) is today's chain (`speech`).
     *  - realtime: gpt-realtime listens, thinks and speaks with its own voice.
     *  - hybrid (LF-1919 option 1): gpt-realtime listens and thinks with TEXT output;
     *    who speaks it is speaker() — by default the chain's Azure pt-PT neural voice,
     *    sentence by sentence as the text streams in.
     */
    public static function engine(): string
    {
        $value = strtolower(trim((string) self::cfg('engine', self::ENGINE_SPEECH)));

        return in_array($value, [self::ENGINE_REALTIME, self::ENGINE_HYBRID], true) ? $value : self::ENGINE_SPEECH;
    }

    /** gpt-realtime runs the conversation (realtime or hybrid). */
    public static function enabled(): bool
    {
        return self::engine() !== self::ENGINE_SPEECH;
    }

    /**
     * Who speaks Mida's answer: `azure` (the chain's neural voice) or `realtime`
     * (the model's own voice). `realtime` engine: always the model. `hybrid`:
     * MIDA_REALTIME_SPEECH (default azure), and `realtime` when Azure Speech is not
     * configured here (no key), so the conversation never goes silent.
     */
    public static function speaker(): string
    {
        if (self::engine() !== self::ENGINE_HYBRID) {
            return self::SPEAKER_REALTIME;
        }
        $value = strtolower(trim((string) self::cfg('speech', self::SPEAKER_AZURE)));
        if ($value === self::SPEAKER_REALTIME) {
            return self::SPEAKER_REALTIME;
        }

        return config('services.mida.speech.key') ? self::SPEAKER_AZURE : self::SPEAKER_REALTIME;
    }

    /**
     * The Azure voice for the hybrid engine (MIDA_HYBRID_AZURE_VOICE, e.g.
     * pt-PT-RaquelNeural); '' = the chain's voice (Definições Gerais, else MIDA_SPEECH_VOICE).
     */
    public static function hybridAzureVoice(): string
    {
        $value = trim((string) self::cfg('hybrid_azure_voice', ''));

        return preg_match('/^[A-Za-z]{2,3}-[A-Za-z]{2,4}-[A-Za-z0-9:]+$/', $value) ? $value : '';
    }

    /** @return list<string> */
    public static function voices(): array
    {
        $voices = array_map('strtolower', self::list('voices'));

        return $voices !== [] ? $voices : self::DEFAULT_VOICES;
    }

    /** The configured voice, or the first offered one when it is not offered. */
    public static function voice(): string
    {
        $value = strtolower(trim((string) self::cfg('voice', '')));
        $voices = self::voices();

        return in_array($value, $voices, true) ? $value : $voices[0];
    }

    /** @return list<string> */
    public static function excludedTools(): array
    {
        // a1 MED-1 (#1575): the safety list is a floor, the variable only adds to it.
        return array_values(array_unique([...self::ALWAYS_EXCLUDED_TOOLS, ...self::list('excluded_tools')]));
    }

    public static function fallback(): string
    {
        $value = strtolower(trim((string) self::cfg('fallback', 'speech')));

        return in_array($value, self::FALLBACKS, true) ? $value : 'speech';
    }

    public static function turnDetectionType(): string
    {
        $value = strtolower(trim((string) self::cfg('turn_detection', 'server_vad')));

        return in_array($value, self::TURN_DETECTIONS, true) ? $value : 'server_vad';
    }

    /** The session's turn_detection object; null = manual turns (the mic button ends each one). */
    public static function turnDetection(): ?array
    {
        $type = self::turnDetectionType();
        if ($type === 'none') {
            return null;
        }
        $detection = ['type' => $type];
        if ($type === 'server_vad') {
            $detection += array_filter([
                'threshold' => self::number('vad_threshold', null, false, 0, 1),
                'prefix_padding_ms' => self::number('vad_prefix_padding_ms', null, true),
                'silence_duration_ms' => self::number('vad_silence_ms', null, true, 1),
            ], fn ($v) => $v !== null);
        } else {
            $eagerness = strtolower(trim((string) self::cfg('vad_eagerness', '')));
            if (in_array($eagerness, self::EAGERNESS, true)) {
                $detection['eagerness'] = $eagerness;
            }
        }

        return $detection;
    }

    /** Seconds for expires_after (10..7200, the spec's range), or null = Azure's default. */
    public static function secretTtl(): ?int
    {
        return self::number('secret_ttl', null, true, 10, 7200);
    }

    public static function mintTimeout(): int
    {
        return self::number('mint_timeout', 10, true, 1);
    }

    public static function toolTimeout(): int
    {
        return self::number('tool_timeout', 60, true, 1);
    }

    public static function connectTimeout(): int
    {
        return self::number('connect_timeout', 15, true, 1);
    }

    /** max_output_tokens per spoken answer (1..4096), or null = Azure's default. */
    public static function maxOutputTokens(): ?int
    {
        return self::number('max_output_tokens', null, true, 1, 4096);
    }

    public static function ratePerMinute(): int
    {
        return self::number('rate_per_minute', 30, true, 1);
    }

    public static function usageRatePerMinute(): int
    {
        return self::number('usage_rate_per_minute', 60, true, 1);
    }

    /** LF-101111 — spoken turns saved in the history, per person per minute. */
    public static function turnsRatePerMinute(): int
    {
        return self::number('turns_rate_per_minute', 60, true, 1);
    }

    public static function usageMaxTokens(): int
    {
        return self::number('usage_max_tokens', 100000, true, 1);
    }

    public static function reportWindow(): int
    {
        return self::number('report_window', 7200, true, 1);
    }

    private const SESSION_MARK = 'mida.realtime.session.';

    /**
     * This person minted a session: for reportWindow() they may report usage or a
     * WebRTC failure. LF-101111 (t41 a2): returns the session's own id; its tool
     * sources and saved turns are keyed by it, so a second tab or a restart never
     * borrows (or wipes) another session's sources.
     */
    public static function markSession(User $user): string
    {
        Cache::put(self::SESSION_MARK.$user->id, 1, self::reportWindow());
        $sid = \Illuminate\Support\Str::random(32);
        Cache::put(self::sourcesKey($user, $sid), ['versions' => [], 'evidence' => []], self::sourcesTtl());

        return $sid;
    }

    /** A session id this person minted and whose sources have not expired. */
    public static function knownSession(User $user, mixed $sid): bool
    {
        return is_string($sid) && preg_match('/^[A-Za-z0-9]{32}$/', $sid) === 1 && Cache::has(self::sourcesKey($user, $sid));
    }

    private static function sourcesKey(User $user, string $sid): string
    {
        return self::SOURCES.$user->id.'.'.$sid;
    }

    /** Never shorter than the window in which the session may still post (t41 a2 LOW). */
    private static function sourcesTtl(): int
    {
        return max(self::reportWindow(), self::SOURCES_TTL);
    }

    public static function hasRecentSession(User $user): bool
    {
        return Cache::has(self::SESSION_MARK.$user->id);
    }

    /**
     * A browser-reported `response.done` usage block → six non-negative integers,
     * each at most usageMaxTokens(), cached never above its input. Whatever the
     * browser sends (strings, negatives, floats, nesting, extra keys) cannot write
     * anything else. Totals are recomputed from the parts, never taken from it.
     *
     * Shape read (OpenAI Realtime spec, which Azure follows): {input_token_details:
     * {text_tokens, audio_tokens, cached_tokens_details: {text_tokens, audio_tokens}},
     * output_token_details: {text_tokens, audio_tokens}}.
     *
     * @return array{input_text: int, input_audio: int, cached_text: int, cached_audio: int, output_text: int, output_audio: int}
     */
    public static function clampUsage(mixed $usage): array
    {
        $max = self::usageMaxTokens();
        $get = function (array $path) use ($usage, $max): int {
            $value = $usage;
            foreach ($path as $key) {
                $value = is_array($value) ? ($value[$key] ?? null) : null;
            }
            if (is_bool($value) || ! is_numeric($value)) {
                return 0;
            }

            return (int) min($max, max(0, (int) floor((float) $value)));
        };

        $inputText = $get(['input_token_details', 'text_tokens']);
        $inputAudio = $get(['input_token_details', 'audio_tokens']);

        return [
            'input_text' => $inputText,
            'input_audio' => $inputAudio,
            'cached_text' => min($inputText, $get(['input_token_details', 'cached_tokens_details', 'text_tokens'])),
            'cached_audio' => min($inputAudio, $get(['input_token_details', 'cached_tokens_details', 'audio_tokens'])),
            'output_text' => $get(['output_token_details', 'text_tokens']),
            'output_audio' => $get(['output_token_details', 'audio_tokens']),
        ];
    }

    /**
     * Record one clamped usage block. Called from here so the recorder attributes
     * the row to this consumer (MidaProviderFactory::CONSUMERS). `response` = the
     * realtime deployment's own turn; `transcription` = what the transcription
     * model billed for the person's speech, under THAT model (nothing when no
     * transcription model is configured, or while the browser transcribes: a browser
     * can't invent one).
     *
     * @return bool false when there was nothing to record (all zero)
     */
    public function recordUsage(mixed $usage, string $kind = 'response'): bool
    {
        $model = $kind === 'transcription' ? self::realtimeTranscriptionModel() : (string) self::cfg('deployment');
        $clamped = self::clampUsage($usage);
        if ($model === '' || array_sum($clamped) === 0) {
            return false;
        }
        MidaAiUsageRecorder::recordRealtime($model, $clamped);

        return true;
    }

    /** @return array{silence: float, low: float, mid: float, high: float} ascending; invalid → defaults */
    public static function lipsync(): array
    {
        $levels = [
            'silence' => self::number('lipsync_silence', 0.015, false, 0, 1),
            'low' => self::number('lipsync_low', 0.04, false, 0, 1),
            'mid' => self::number('lipsync_mid', 0.08, false, 0, 1),
            'high' => self::number('lipsync_high', 0.14, false, 0, 1),
        ];
        $values = array_values($levels);
        for ($i = 1; $i < count($values); $i++) {
            if ($values[$i] <= $values[$i - 1]) {
                return ['silence' => 0.015, 'low' => 0.04, 'mid' => 0.08, 'high' => 0.14];
            }
        }

        return $levels;
    }

    /** The model Azure uses to transcribe what the person says; '' = no transcription. */
    public static function transcriptionModel(): string
    {
        return trim((string) self::cfg('transcription_model', ''));
    }

    /**
     * LF-1919 FAIL 1 (t34 23/11): who writes down what the person says.
     *  - `speech`: the browser runs the chain's Azure Speech recogniser (pt-PT, the
     *    MIDA_SPEECH_KEY resource) on the same microphone; Azure OpenAI is asked for no
     *    transcription at all. Needs the Speech key; without it this is `realtime`.
     *  - `realtime`: the realtime resource's transcription deployment
     *    (MIDA_REALTIME_TRANSCRIPTION_MODEL; blank = nobody transcribes).
     * Unset, "" or anything else: `speech` where the Speech key exists, else `realtime`.
     * The DEV case: the transcription deployment never existed on the resource we can
     * reach, so the person's side of the chat stayed empty.
     */
    public static function userTranscription(): string
    {
        $value = strtolower(trim((string) self::cfg('user_transcription', '')));
        if ($value === self::USER_TRANSCRIPTION_REALTIME) {
            return self::USER_TRANSCRIPTION_REALTIME;
        }

        return config('services.mida.speech.key') ? self::USER_TRANSCRIPTION_SPEECH : self::USER_TRANSCRIPTION_REALTIME;
    }

    /** The transcription deployment actually sent to Azure: none while the browser transcribes. */
    private static function realtimeTranscriptionModel(): string
    {
        return self::userTranscription() === self::USER_TRANSCRIPTION_REALTIME ? self::transcriptionModel() : '';
    }

    /** Endpoint and key both present: the engine can mint sessions in this environment. */
    public static function configured(): bool
    {
        return self::endpoint() !== '' && (string) self::cfg('api_key', '') !== '';
    }

    /** The resource base, without a trailing slash nor any path the env may carry. */
    public static function endpoint(): string
    {
        $raw = trim((string) self::cfg('endpoint', ''));
        if ($raw === '') {
            return '';
        }
        $parts = parse_url($raw);
        if (! is_array($parts) || ! isset($parts['host'])) {
            return '';
        }

        return ($parts['scheme'] ?? 'https').'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    public static function callsUrl(): string
    {
        return self::endpoint().'/openai/v1/realtime/calls';
    }

    /**
     * The non-secret values the browser needs, shipped only in the session response.
     *
     * @return array{turn_detection: string, transcription: bool, user_transcription: string, connect_timeout_ms: int, tool_timeout_ms: int, fallback: string, lipsync: array}
     */
    public static function clientConfig(): array
    {
        return [
            'turn_detection' => self::turnDetectionType(),
            // LF-1919: whether the person's words come back (user bubbles in the chat), and who
            // writes them: `speech` = the browser's Azure Speech recogniser, `realtime` = Azure OpenAI.
            'transcription' => self::userTranscription() === self::USER_TRANSCRIPTION_SPEECH || self::transcriptionModel() !== '',
            'user_transcription' => self::userTranscription(),
            // LF-1919 option 1: who speaks (azure = the browser sends the text to the chain's voice).
            'speech' => self::speaker(),
            'connect_timeout_ms' => self::connectTimeout() * 1000,
            'tool_timeout_ms' => self::toolTimeout() * 1000,
            'fallback' => self::fallback(),
            'lipsync' => self::lipsync(),
        ];
    }

    /**
     * Chat-completions function definitions → realtime session tools.
     * {type: function, function: {name, description, parameters}} → {type: function, name, description, parameters}.
     *
     * @param  list<array>  $definitions
     * @param  list<string>|null  $excluded  null = the configured excluded tools
     * @return list<array{type: string, name: string, description: string, parameters: array|object}>
     */
    public static function toRealtimeTools(array $definitions, ?array $excluded = null): array
    {
        $excluded ??= self::excludedTools();
        $tools = [];
        foreach ($definitions as $def) {
            $fn = is_array($def['function'] ?? null) ? $def['function'] : $def;
            $name = $fn['name'] ?? null;
            if (! is_string($name) || $name === '' || in_array($name, $excluded, true)) {
                continue;
            }
            $parameters = $fn['parameters'] ?? null;
            $tools[] = [
                'type' => 'function',
                'name' => $name,
                'description' => (string) ($fn['description'] ?? ''),
                // An empty PHP array would encode as [] — the schema must be an object.
                'parameters' => is_array($parameters) && $parameters !== [] ? $parameters : ['type' => 'object', 'properties' => new \stdClass],
            ];
        }

        return $tools;
    }

    /** The tools this user is offered by voice: the chat's role-scoped catalogue minus the excluded ones. */
    public function toolsFor(User $user): array
    {
        return self::toRealtimeTools($this->tools->definitionsForUser($user));
    }

    /** Mida's system prompt for this user, spoken, in European Portuguese, then the configured add-on. */
    public function instructions(User $user): string
    {
        $writes = array_values(array_diff($this->tools->availableWriteTools($user), self::excludedTools()));
        $extra = trim((string) self::cfg('instructions_extra', ''));

        return self::EUROPEAN_PORTUGUESE_RULE
            .MidaSystemPrompt::build($user, $writes, '', false)
            .' VOZ: esta conversa é falada, em tempo real. '.self::VOICE_BREVITY_RULE.($writes === [] ? '' : 'As ferramentas de escrita, por voz, só fazem a pré-visualização (dry_run=true) e NUNCA executam: '
                .'depois da pré-visualização diga numa frase o que ficaria feito e que, para o executar, a pessoa deve pedi-lo por escrito na conversa da Mida. Não peça «confirmo M-XXXX» por voz. ')
            .self::EUROPEAN_PORTUGUESE_RULE
            .($extra === '' ? '' : ' '.$extra);
    }

    /** The body sent to Azure with the client-secret request. */
    public function sessionConfig(User $user): array
    {
        $input = ['turn_detection' => self::turnDetection()];
        $transcription = self::realtimeTranscriptionModel();
        if ($transcription !== '') {
            $language = trim((string) self::cfg('transcription_language', 'pt'));
            $input['transcription'] = array_filter(['model' => $transcription, 'language' => $language], fn ($v) => $v !== '');
        }

        $session = [
            'type' => 'realtime',
            'model' => (string) self::cfg('deployment'),
            'instructions' => $this->instructions($user),
            'output_modalities' => ['audio'],
            'audio' => [
                'input' => $input,
                'output' => ['voice' => self::voice(), 'format' => ['type' => 'audio/pcm', 'rate' => 24000]],
            ],
        ];
        if (self::speaker() === self::SPEAKER_AZURE) {
            // Hybrid: the model answers in text; the browser speaks it with the Azure voice.
            $session['output_modalities'] = ['text'];
            $session['audio'] = ['input' => $input];
        }
        if (($max = self::maxOutputTokens()) !== null) {
            $session['max_output_tokens'] = $max;
        }
        $tools = $this->toolsFor($user);
        if ($tools !== []) {
            $session['tools'] = $tools;
            $session['tool_choice'] = 'auto';
        }

        $body = ['session' => $session];
        if (($ttl = self::secretTtl()) !== null) {
            $body['expires_after'] = ['anchor' => 'created_at', 'seconds' => $ttl];
        }

        return $body;
    }

    /**
     * Mint an ephemeral client secret for this user's session.
     *
     * @return array{client_secret: string, expires_at: int, calls_url: string, voice: string}
     */
    public function mint(User $user): array
    {
        $response = Http::withHeaders(['api-key' => (string) self::cfg('api_key')])
            ->acceptJson()->asJson()->timeout(self::mintTimeout())
            ->post(self::endpoint().'/openai/v1/realtime/client_secrets', $this->sessionConfig($user));

        if (! $response->successful()) {
            // The status and Azure's error code only: never the body (it may echo the session).
            Log::warning('Mida realtime session request failed', [
                'status' => $response->status(),
                'code' => is_string($response->json('error.code')) ? $response->json('error.code') : null,
            ]);
            throw new RuntimeException('Azure realtime session request failed');
        }

        $value = $response->json('value') ?? $response->json('client_secret.value');
        if (! is_string($value) || $value === '') {
            Log::warning('Mida realtime session response without a client secret', ['status' => $response->status()]);
            throw new RuntimeException('Azure realtime session response without a client secret');
        }
        $expiresAt = $response->json('expires_at') ?? $response->json('client_secret.expires_at');
        $now = now()->getTimestamp();

        return [
            'client_secret' => $value,
            'expires_at' => is_numeric($expiresAt) && (int) $expiresAt > $now ? (int) $expiresAt : $now + (self::secretTtl() ?? self::ASSUMED_TTL),
            'calls_url' => self::callsUrl(),
            'voice' => self::voice(),
        ];
    }

    /**
     * Run one function call of a voice session through the chat's registry path.
     * Returns what goes back to the model as the function_call_output.
     *
     * LF-1953 part 3: with the person's conversation (and session), a write preview is
     * registered there like a typed one — the server-rendered block is saved as Mida's
     * message and presented, so the screen shows «Confirmar M-XXXX» and the tap goes
     * the written way (MidaWriteGate::authorize). Nothing is ever executed by voice.
     *
     * @return array{ok: bool, output: string, write_preview: bool, action?: array{reference: string, message_id: int, content: string}}
     */
    public function runTool(string $name, #[SensitiveParameter] array $args, User $user, ?string $sid = null, ?MidaConversation $conversation = null): array
    {
        if (in_array($name, self::excludedTools(), true) || ! $this->tools->mayUseTool($name, $user)) {
            // Same sentence as the registry's own refusal: the role is not offered this tool.
            return ['ok' => false, 'output' => json_encode(['error' => "Não tem permissão para usar a ferramenta '{$name}'."], JSON_UNESCAPED_UNICODE), 'write_preview' => false];
        }

        $write = $this->tools->isWriteTool($name);
        if ($write) {
            // Whatever the model sent: by voice a write is only ever previewed.
            $args['dry_run'] = true;
        }

        // Only a session-bound call can present a preview: its saved message carries the session's sources.
        $bind = $write && $conversation !== null && $sid !== null && (int) $conversation->user_id === (int) $user->id;
        $this->tools->forConversation($bind ? (int) $conversation->id : null);
        // voice: the registry's write gate refuses any spoken confirmation (belt and braces:
        // dry_run above already keeps executeForChat on the preview path).
        $this->tools->forTurn(null, ['voice' => true]);

        $result = MidaProvenance::constrainResult($name, $this->tools->executeForChat($name, $args, $user));
        $content = (string) ($result['content'] ?? '');
        // LF-101111 — what this call read, so the spoken turns saved later carry it.
        if ($sid !== null) {
            $this->rememberSources($user, $sid, $name, $args, $result);
        }

        $action = null;
        if ($bind && ($result['ok'] ?? false) && isset($result['write_action_id'], $result['write_action_block'])) {
            $action = $this->presentPreview($conversation, $user, (string) $sid, (int) $result['write_action_id'], (string) $result['write_action_block']);
        }
        $this->tools->forConversation(null);

        if ($write && ($result['ok'] ?? false)) {
            $decoded = json_decode($content, true);
            $content = json_encode([
                'dry_run' => true,
                'executed' => false,
                'preview' => is_array($decoded) ? ($decoded['preview'] ?? $decoded) : null,
                'notice' => $action !== null ? sprintf(self::VOICE_TAP_NOTICE, $action['reference'], $action['reference'], $action['reference']) : self::VOICE_WRITE_NOTICE,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        }

        return ['ok' => (bool) ($result['ok'] ?? false), 'output' => $content, 'write_preview' => $write && ($result['ok'] ?? false)]
            + ($action !== null ? ['action' => $action] : []);
    }

    /**
     * Save the server-rendered block as Mida's message in the conversation (with the
     * session's sources, like a spoken turn) and mark it presented: only a block that is
     * persisted and visible to its owner can be confirmed (MidaWriteGate::markPresented).
     * Null when it could not be saved or presented: the voice then says «peça por escrito».
     *
     * @return array{reference: string, message_id: int, content: string}|null
     */
    private function presentPreview(MidaConversation $conversation, User $user, string $sid, int $actionId, string $block): ?array
    {
        $message = $this->saveTurn($conversation, $user, $sid, 'assistant', $block, serverBlock: true);
        if ($message === null) {
            return null;
        }
        $delivered = app(MidaFragmentStore::class)->rendered((int) $message->getKey());
        $presented = app(MidaWriteGate::class)->markPresented([$actionId => $block], $delivered, (int) $message->getKey(), $user, (int) $conversation->id);
        if (! in_array($actionId, $presented, true) || ! preg_match('/\*\*Ação por confirmar \((M-[A-Z0-9]{4})\):/u', $block, $m)) {
            return null;
        }

        return ['reference' => $m[1], 'message_id' => (int) $message->getKey(), 'content' => $block];
    }

    // ------------------------------------------------------------ history --

    private const SOURCES = 'mida.realtime.sources.';

    /** The fragment store's message when a turn's source is no longer valid (MidaFragmentStore::emitValidated). */
    private const CONTEXT_GONE = 'O contexto da Mida deixou de estar disponível.';

    /** The fragment store's message when the conversation is no longer this person's (emitValidated). */
    private const CONVERSATION_GONE = 'A conversa já não está disponível.';

    /** Minimum life of one voice session's sources (refreshed at each tool call); see sourcesTtl(). */
    private const SOURCES_TTL = 7200;

    /** Title of a conversation that a voice session started (never the person's words: they may name a client). */
    public const VOICE_TITLE = 'Conversa de voz';

    /**
     * LF-101111 — the processes (with their lifecycle version) and the tool
     * receipts this person's voice tools touched since the session was minted.
     * A process seen at two versions keeps 0, so a turn depending on it is
     * refused instead of being linked to a version that no longer holds.
     */
    private function rememberSources(User $user, string $sid, string $name, #[SensitiveParameter] array $args, #[SensitiveParameter] array $result): void
    {
        $proposals = MidaToolRegistry::proposalsTouched($name, $args, $result);
        $receipts = (array) ($result['tool_evidence'] ?? []);
        if ($proposals === [] && $receipts === []) {
            return;
        }
        // Snapshot first (it takes the fragment store's own locks), then merge under a
        // lock: the model can run two function calls of one session at once, and an
        // unlocked read-modify-write would drop one call's links (t41 a2 LOW).
        $snapshot = app(MidaFragmentStore::class)->snapshot($proposals, $user);
        Cache::lock(self::sourcesKey($user, $sid).'.lock', 10)->block(5, function () use ($user, $sid, $proposals, $snapshot, $receipts): void {
            $sources = self::sources($user, $sid);
            foreach ($snapshot as $id => $version) {
                $sources['versions'][$id] = isset($sources['versions'][$id]) && $sources['versions'][$id] !== $version ? 0 : $version;
            }
            // A process the person can no longer read is not in the snapshot: keep it, at 0.
            foreach ($proposals as $id) {
                $sources['versions'][(int) $id] ??= 0;
            }
            if ($receipts !== []) {
                // Bound to every process this session has read so far, as the chat binds a turn's.
                $bound = app(MidaToolEvidence::class)->bindProcessContext($receipts, array_keys($sources['versions']));
                $sources['evidence'] = array_values(array_unique(array_merge($sources['evidence'], $bound)));
            }
            Cache::put(self::sourcesKey($user, $sid), $sources, self::sourcesTtl());
        });
        $this->relinkSavedTurns($user, $sid);
    }

    /**
     * Francisco's review 23/11 (#1586, RGPD): a spoken question is saved when its
     * transcript lands, usually BEFORE the tool that reads the process runs, so it
     * was stored with no link and a withdrawal left it intact. Every time the
     * session's sources grow, the turns it already saved are linked to them too
     * (the chat links its question to the whole turn's sources the same way).
     * Done under the fragment store's process locks and validation: if a source
     * stopped being valid meanwhile (withdrawn, revoked, role changed), those
     * turns are redacted as a withdrawal would have left them.
     */
    private function relinkSavedTurns(User $user, string $sid): void
    {
        ['versions' => $versions, 'evidence' => $evidence, 'messages' => $ids] = self::sources($user, $sid);
        if ($ids === [] || ($versions === [] && $evidence === [])) {
            return;
        }
        $receipts = app(MidaToolEvidence::class);
        $messages = MidaMessage::query()->whereIn('id', $ids)->get();
        foreach ($messages->groupBy('conversation_id') as $conversationId => $group) {
            $conversation = MidaConversation::query()->find($conversationId);
            if (! $conversation) {
                continue;
            }
            $groupIds = $group->map(fn (MidaMessage $m) => (int) $m->getKey())->all();
            try {
                app(MidaFragmentStore::class)->emitValidated($conversation, $user, $versions, [],
                    function () use ($user, $groupIds, $versions, $evidence, $receipts): void {
                        $fresh = $user->fresh();
                        if ($evidence !== [] && (! $fresh || ! $receipts->valid($evidence, $fresh))) {
                            throw new RuntimeException(self::CONTEXT_GONE);
                        }
                        foreach (MidaMessage::query()->whereIn('id', $groupIds)->where('content', '!=', 'Removido')->lockForUpdate()->get() as $message) {
                            foreach (array_keys($versions) as $id) {
                                DB::table('mida_message_proposals')->insertOrIgnore(['mida_message_id' => $message->getKey(), 'proposal_id' => (int) $id]);
                            }
                            $meta = (array) ($message->tool_calls ?? []);
                            $meta['tool_evidence'] = array_values(array_unique(array_merge((array) ($meta['tool_evidence'] ?? []), $evidence)));
                            $meta['tool_lead_ids'] = $receipts->leadIds($meta['tool_evidence']);
                            $meta['tool_real_estate_ids'] = $receipts->realEstateIds($meta['tool_evidence']);
                            $message->forceFill(['tool_calls' => $meta])->saveQuietly();
                        }
                    });
            } catch (RuntimeException $e) {
                // Fail closed (t43 a2, RGPD): a withdrawal holds the process lock while it
                // purges, so a relink racing it times out («lock unavailable») and the
                // purge never sees these turns. Unless the conversation itself is gone
                // (its turns go with it), turns that could not be linked are redacted:
                // losing the person's own words beats keeping a client's data unlinked.
                if ($e->getMessage() !== self::CONVERSATION_GONE) {
                    MidaMessage::query()->whereIn('id', $groupIds)->update(['content' => 'Removido', 'tool_calls' => null]);
                    Log::warning('Mida realtime: saved voice turns redacted, sources could not be linked', ['messages' => count($groupIds), 'error' => $e::class]);   // never the message: a QueryException's carries SQL
                }
            }
        }
    }

    /** Remember a turn this session saved, so later sources reach it (relinkSavedTurns). */
    private static function rememberSavedTurn(User $user, string $sid, int $messageId): void
    {
        Cache::lock(self::sourcesKey($user, $sid).'.lock', 10)->block(5, function () use ($user, $sid, $messageId): void {
            $sources = self::sources($user, $sid);
            $sources['messages'][] = $messageId;
            $sources['messages'] = array_values(array_unique(array_map('intval', $sources['messages'])));
            Cache::put(self::sourcesKey($user, $sid), $sources, self::sourcesTtl());
        });
    }

    /** @return array{versions: array<int, int>, evidence: list<string>, messages: list<int>} */
    public static function sources(User $user, string $sid): array
    {
        $sources = Cache::get(self::sourcesKey($user, $sid));

        return [
            'versions' => is_array($sources['versions'] ?? null) ? $sources['versions'] : [],
            'evidence' => is_array($sources['evidence'] ?? null) ? $sources['evidence'] : [],
            'messages' => is_array($sources['messages'] ?? null) ? $sources['messages'] : [],
        ];
    }

    /**
     * LF-101111 — one finished utterance of a voice session, saved in the
     * person's conversation like a typed turn. It is linked to every process,
     * lead and property the session's tools touched, so an RGPD erasure finds
     * it; Mida's side is untrusted (it never feeds a memory). Nothing is saved
     * when one of those sources is no longer valid for this person (withdrawn,
     * revoked, role changed): returns null.
     */
    public function saveTurn(MidaConversation $conversation, User $user, string $sid, string $role, #[SensitiveParameter] string $content, bool $serverBlock = false): ?MidaMessage
    {
        // LF-100947: only the server writes action blocks and executed notices. A voice
        // answer that imitates one would come back from the Histórico with a working
        // «Confirmar» button (a saved turn has a numeric id), so it is stripped here.
        // The server's own preview block (presentPreview, LF-1953) is the real thing.
        $content = trim($role === 'assistant' && ! $serverBlock ? MidaWriteGate::withoutLookalikes($content) : $content);
        if ($content === '' || ! in_array($role, ['user', 'assistant'], true) || ! self::knownSession($user, $sid)) {
            return null;
        }
        ['versions' => $versions, 'evidence' => $evidence] = self::sources($user, $sid);
        $receipts = app(MidaToolEvidence::class);

        try {
            $saved = app(MidaFragmentStore::class)->emitValidated($conversation, $user, $versions, [],
                function () use ($conversation, $user, $role, $content, $versions, $evidence, $receipts): MidaMessage {
                    $fresh = $user->fresh();
                    if ($evidence !== [] && (! $fresh || ! $receipts->valid($evidence, $fresh))) {
                        throw new RuntimeException('O contexto da Mida deixou de estar disponível.');
                    }
                    $message = $conversation->messages()->create([
                        'role' => $role, 'content' => $content, 'tokens_used' => 0,
                        'tool_calls' => [
                            'realtime' => true,
                            'source_role' => MidaProvenance::roleFingerprint($user),
                            // Mida's side is untrusted — a write preview block too, as typed (t44 a1 MED-1:
                            // write tools are not TRUSTED_TOOLS; the remember guard must see the same).
                            'untrusted_content' => $role === 'assistant',
                            'tool_evidence' => $evidence,
                            'tool_lead_ids' => $receipts->leadIds($evidence),
                            'tool_real_estate_ids' => $receipts->realEstateIds($evidence),
                            'memory_ids' => [], 'memory_versions' => [],
                        ],
                    ]);
                    foreach (array_keys($versions) as $id) {
                        DB::table('mida_message_proposals')->insertOrIgnore(['mida_message_id' => $message->id, 'proposal_id' => (int) $id]);
                    }
                    if (in_array($conversation->title, ['Nova conversa', 'New Conversation'], true)) {
                        $conversation->update(['title' => self::VOICE_TITLE]);
                    } else {
                        $conversation->touch();
                    }

                    return $message;
                });
            self::rememberSavedTurn($user, $sid, (int) $saved->getKey());

            return $saved;
        } catch (RuntimeException) {
            return null;
        }
    }
}

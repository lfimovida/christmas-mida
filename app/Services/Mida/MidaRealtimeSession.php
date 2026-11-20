<?php

namespace App\Services\Mida;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use SensitiveParameter;

/**
 * LF-1919 — Mida's voice through Azure OpenAI gpt-realtime, as a configuration
 * option (MIDA_VOICE_ENGINE=realtime). Off by default: `speech` keeps today's
 * chain (Azure Speech STT → the chat → Azure TTS + visemes) untouched.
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
 *    tool it might add to the session still has to pass realtimeTool()'s role check.
 */
final class MidaRealtimeSession
{
    public const ENGINE_SPEECH = 'speech';

    public const ENGINE_REALTIME = 'realtime';

    /** The voices André listened to (20/11); the first is the fallback. */
    public const VOICES = ['marin', 'cedar', 'coral', 'shimmer'];

    /**
     * Not offered by voice: memory (remember is refused whenever the prompt holds
     * process data, which a live voice session cannot track), navigation/page/browser
     * (they act on the chat's page, not on a voice call) and the process emails (the
     * chat never sends email bytes to a tool-enabled round-trip).
     */
    public const EXCLUDED_TOOLS = ['remember', 'forget', 'navigate_platform', 'open_page',
        'get_process_email_context',
        \App\Services\Mida\Browser\MidaBrowser::TOOL, \App\Services\Mida\Browser\MidaBrowser::SITE_TOOL];

    /** Assumed life of a client secret whose response carries no expiry: the shortest plausible. */
    public const ASSUMED_TTL = 60;

    /** Spoken to the model on every write: nothing ran, and how the person can do it. */
    public const VOICE_WRITE_NOTICE = 'Pré-visualização apenas: nada foi alterado. Por voz a Mida nunca executa ações. '
        .'Diga à pessoa, numa frase curta, o que ficaria feito e que, para o executar, deve pedi-lo por escrito na conversa da Mida, onde poderá confirmar.';

    public const EUROPEAN_PORTUGUESE_RULE = 'REGRA CRÍTICA — FALA EM PORTUGUÊS EUROPEU: está a FALAR em voz alta, com sotaque e vocabulário de Portugal (PT-PT), nunca do Brasil. '
        .'Diga «telemóvel» (nunca «celular»), «ecrã» (nunca «tela»), «utilizador» (nunca «usuário»), «ficheiro» (nunca «arquivo»), «equipa» (nunca «time»), «autocarro», «pequeno-almoço». '
        .'Use «estou a fazer», «estou a consultar» (nunca o gerúndio brasileiro «estou fazendo», «estou consultando»). '
        .'Trate a pessoa por «você» ou pelo nome, nunca por «a gente»; pronomes à portuguesa («diga-me», «envio-lhe»), nunca «me diga», «te envio». '
        .'Fale de forma natural e breve: no máximo três frases por resposta, sem listas, sem tabelas, sem markdown e sem ler URLs. Números e datas por extenso como se diz em Portugal. ';

    public function __construct(private readonly MidaToolRegistry $tools) {}

    /** `realtime` only when configured so; anything else (unset, "", a typo) is today's chain. */
    public static function engine(): string
    {
        $value = strtolower(trim((string) config('services.mida.voice_engine', self::ENGINE_SPEECH)));

        return $value === self::ENGINE_REALTIME ? self::ENGINE_REALTIME : self::ENGINE_SPEECH;
    }

    public static function enabled(): bool
    {
        return self::engine() === self::ENGINE_REALTIME;
    }

    /** The configured voice, or marin when it is not one of the listened ones. */
    public static function voice(): string
    {
        $value = strtolower(trim((string) config('services.mida.realtime.voice', '')));

        return in_array($value, self::VOICES, true) ? $value : self::VOICES[0];
    }

    /** Endpoint and key both present: the engine can mint sessions in this environment. */
    public static function configured(): bool
    {
        return self::endpoint() !== '' && (string) config('services.mida.realtime.api_key', '') !== '';
    }

    /** The resource base, without a trailing slash nor any path the env may carry. */
    public static function endpoint(): string
    {
        $raw = trim((string) config('services.mida.realtime.endpoint', ''));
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
     * Chat-completions function definitions → realtime session tools.
     * {type: function, function: {name, description, parameters}} → {type: function, name, description, parameters}.
     *
     * @param  list<array>  $definitions
     * @return list<array{type: string, name: string, description: string, parameters: array|object}>
     */
    public static function toRealtimeTools(array $definitions, array $excluded = self::EXCLUDED_TOOLS): array
    {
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

    /** The tools this user is offered by voice: the chat's role-scoped catalogue minus EXCLUDED_TOOLS. */
    public function toolsFor(User $user): array
    {
        return self::toRealtimeTools($this->tools->definitionsForUser($user));
    }

    /** Mida's system prompt for this user, spoken, in European Portuguese. */
    public function instructions(User $user): string
    {
        $writes = array_values(array_diff($this->tools->availableWriteTools($user), self::EXCLUDED_TOOLS));

        return self::EUROPEAN_PORTUGUESE_RULE
            .MidaSystemPrompt::build($user, $writes, '', false)
            .' VOZ: esta conversa é falada, em tempo real. '.($writes === [] ? '' : 'As ferramentas de escrita, por voz, só fazem a pré-visualização (dry_run=true) e NUNCA executam: '
                .'depois da pré-visualização diga numa frase o que ficaria feito e que, para o executar, a pessoa deve pedi-lo por escrito na conversa da Mida. Não peça «confirmo M-XXXX» por voz. ')
            .self::EUROPEAN_PORTUGUESE_RULE;
    }

    /** The session config sent to Azure with the client-secret request. */
    public function sessionConfig(User $user): array
    {
        $input = ['turn_detection' => ['type' => 'server_vad']];
        $transcription = trim((string) config('services.mida.realtime.transcription_model', ''));
        if ($transcription !== '') {
            $input['transcription'] = ['model' => $transcription, 'language' => 'pt'];
        }

        $session = [
            'type' => 'realtime',
            'model' => (string) config('services.mida.realtime.deployment'),
            'instructions' => $this->instructions($user),
            'output_modalities' => ['audio'],
            'audio' => [
                'input' => $input,
                'output' => ['voice' => self::voice(), 'format' => ['type' => 'audio/pcm', 'rate' => 24000]],
            ],
        ];
        $tools = $this->toolsFor($user);
        if ($tools !== []) {
            $session['tools'] = $tools;
            $session['tool_choice'] = 'auto';
        }

        return ['session' => $session];
    }

    /**
     * Mint an ephemeral client secret for this user's session.
     *
     * @return array{client_secret: string, expires_at: int, calls_url: string, voice: string}
     */
    public function mint(User $user): array
    {
        $response = Http::withHeaders(['api-key' => (string) config('services.mida.realtime.api_key')])
            ->acceptJson()->asJson()->timeout(10)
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
            'expires_at' => is_numeric($expiresAt) && (int) $expiresAt > $now ? (int) $expiresAt : $now + self::ASSUMED_TTL,
            'calls_url' => self::callsUrl(),
            'voice' => self::voice(),
        ];
    }

    /**
     * Run one function call of a voice session through the chat's registry path.
     * Returns what goes back to the model as the function_call_output.
     *
     * @return array{ok: bool, output: string, write_preview: bool}
     */
    public function runTool(string $name, #[SensitiveParameter] array $args, User $user): array
    {
        if (in_array($name, self::EXCLUDED_TOOLS, true) || ! $this->tools->mayUseTool($name, $user)) {
            // Same sentence as the registry's own refusal: the role is not offered this tool.
            return ['ok' => false, 'output' => json_encode(['error' => "Não tem permissão para usar a ferramenta '{$name}'."], JSON_UNESCAPED_UNICODE), 'write_preview' => false];
        }

        $write = $this->tools->isWriteTool($name);
        if ($write) {
            // Whatever the model sent: by voice a write is only ever previewed.
            $args['dry_run'] = true;
        }

        $this->tools->forConversation(null);
        // voice: the registry's write gate refuses any spoken confirmation (belt and braces:
        // dry_run above already keeps executeForChat on the preview path).
        $this->tools->forTurn(null, ['voice' => true]);

        $result = MidaProvenance::constrainResult($name, $this->tools->executeForChat($name, $args, $user));
        $content = (string) ($result['content'] ?? '');

        if ($write && ($result['ok'] ?? false)) {
            $decoded = json_decode($content, true);
            $content = json_encode([
                'dry_run' => true,
                'executed' => false,
                'preview' => is_array($decoded) ? ($decoded['preview'] ?? $decoded) : null,
                'notice' => self::VOICE_WRITE_NOTICE,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        }

        return ['ok' => (bool) ($result['ok'] ?? false), 'output' => $content, 'write_preview' => $write && ($result['ok'] ?? false)];
    }
}

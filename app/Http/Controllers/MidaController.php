<?php

namespace App\Http\Controllers;

use App\Models\GeneralSetting;
use App\Models\MidaConversation;
use App\Services\Mida\Attachments\MidaTurnAttachments;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaErrorReporter;
use App\Services\Mida\MidaRealtimeBreaker;
use App\Services\Mida\MidaRealtimeSession;
use App\Support\MidaAccess;
use App\Support\MidaDailyLimit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * HTTP surface for the Mida AI agent. Session-authenticated (web-api), every
 * action scoped to the current user's own conversations.
 */
class MidaController extends Controller
{
    public function __construct()
    {
        // The widget is only mounted for whoever may see her, but the API is
        // the real gate: MIDA_ENABLED alone is not enough since visibility
        // became a business setting (Definições Gerais → «Quem vê a Mida»).
        // Same answer as the shared midaEnabled prop, god mode included —
        // plus the trainee on the Academy training screen (LF-1511,
        // MidaAccess::academyForUser), whose inline panel uses this same API.
        if (! MidaAccess::chatForUser(request()->user(), request())) {
            abort(404);
        }
    }

    /** Cache partilhada por todos os separadores do token de voz do Azure. */
    private const SPEECH_TOKEN_CACHE = 'mida.speech.token';

    /**
     * Margem de segurança, em segundos: nunca entregamos — nem guardamos — um
     * token com menos vida do que isto. Dá folga para a viagem até ao browser e
     * para o handshake com o Azure.
     */
    private const SPEECH_TOKEN_SAFETY = 120;

    /**
     * Quanto assumir de validade quando o token não for um JWT legível. O mínimo
     * plausível, nunca o máximo: se não sabemos quando morre, pedimos outro cedo.
     */
    private const SPEECH_TOKEN_ASSUMED_TTL = 300;

    /**
     * Mint a short-lived Azure Speech authorization token for the browser.
     * The subscription key stays server-side.
     *
     * LF-100278 — a validade tem de vir do PRÓPRIO token, e ser dita ao browser.
     * Isto guardava o token numa cache de 9 minutos fixos «para um utilizador
     * conversador não martelar o STS», e o browser, do outro lado, assumia
     * «9 minutos a contar de agora». Só que a cache é PARTILHADA: quem abria a
     * página quando a entrada já tinha 8 minutos recebia um token com ~2 minutos
     * de vida real e acreditava nele durante 9. Nesse intervalo cada ligação ao
     * Azure levava 401 no upgrade do websocket — que o browser reporta como um
     * fecho 1006 sem razão nenhuma, sem SSML enviado e sem uma linha na consola.
     * A Mida emudecia durante minutos e voltava sozinha, que é exactamente o que
     * o cartão descreve: a cura era a renovação dos 9 minutos do lado do cliente.
     *
     * Agora a entrada guarda o `exp` do JWT, a cache nunca sobrevive ao token, e
     * a resposta leva `expires_at` absoluto para o cliente não ter de adivinhar.
     */
    public function speechToken(): JsonResponse
    {
        // The voice is a per-role capability (MIDA_VOICE_ROLES) on top of
        // seeing her; the widget hides the controls, this is the real gate.
        if (! MidaAccess::voiceForUser(request()->user(), request())) {
            abort(404);
        }

        $key = config('services.mida.speech.key');
        $region = config('services.mida.speech.region');
        if (! $key || ! $region) {
            return response()->json(['message' => 'Voz Azure não configurada neste ambiente.'], 404);
        }

        $now = now()->getTimestamp();
        $entry = Cache::get(self::SPEECH_TOKEN_CACHE);

        // A entrada em cache só serve enquanto sobrar mais do que a margem. Um
        // token guardado não é um token válido — foi essa a confusão do bug.
        if (! is_array($entry)
            || ! is_string($entry['token'] ?? null)
            || ! is_int($entry['expires_at'] ?? null)
            || $now >= $entry['expires_at'] - self::SPEECH_TOKEN_SAFETY) {
            $raw = $this->mintSpeechToken($key, $region);
            $entry = [
                'token' => $raw,
                'expires_at' => $this->jwtExpiry($raw) ?? ($now + self::SPEECH_TOKEN_ASSUMED_TTL),
            ];

            $ttl = $entry['expires_at'] - self::SPEECH_TOKEN_SAFETY - $now;
            if ($ttl > 0) {
                Cache::put(self::SPEECH_TOKEN_CACHE, $entry, $ttl);
            }
        }

        $token = $entry['token'];

        // The voice is a business setting (Definições Gerais), not a deploy-time constant. The
        // setting stores an OPTION id, because two options can be the same Azure voice with
        // different prosody; the env value is only a fallback for an environment that never set one.
        $voices = (array) config('services.mida.speech.voices', []);
        $option = (string) GeneralSetting::getValue('mida_speech_voice', '');

        if (! isset($voices[$option])) {
            // Tolerate a raw Azure voice name (what the setting held before options existed).
            $match = collect($voices)->search(fn ($meta) => ($meta['voice'] ?? null) === $option);
            $option = $match !== false ? $match : (string) array_key_first($voices);
        }

        $meta = $voices[$option] ?? [];
        $voice = $meta['voice'] ?? config('services.mida.speech.voice');
        $style = GeneralSetting::getValue('mida_speech_style', config('services.mida.speech.style'));
        if ($style !== null && $style !== '' && ! in_array($style, $meta['styles'] ?? [], true)) {
            $style = null;   // a style the chosen voice does not know would just be ignored
        }

        // Speaking speed is its own setting so it can be tuned by ear without touching the voice:
        // each catalogue option carries a base rate, and this overrides it when set.
        $rate = (string) GeneralSetting::getValue('mida_speech_rate', '');
        if (! preg_match('/^[+-]?\d{1,2}%$/', $rate)) {
            $rate = $meta['rate'] ?? '0%';
        }

        // LF-1919 option 1: the hybrid engine speaks with its own Azure voice when one is
        // set (MIDA_HYBRID_AZURE_VOICE); a raw voice name has no catalogue style or pitch.
        $hybridVoice = MidaRealtimeSession::engine() === MidaRealtimeSession::ENGINE_HYBRID ? MidaRealtimeSession::hybridAzureVoice() : '';
        if ($hybridVoice !== '') {
            $voice = $hybridVoice;
            $style = null;
            $meta = ['pitch' => '0%'];
            $rate = preg_match('/^[+-]?\d{1,2}%$/', (string) GeneralSetting::getValue('mida_speech_rate', '')) ? $rate : '0%';
        }

        return response()->json([
            'token' => $token,
            // Absoluto, em segundos unix, e vindo do próprio token: é isto que
            // impede o browser de confiar num token que o Azure já não aceita.
            'expires_at' => $entry['expires_at'],
            // E a MESMA coisa em relativo, porque o absoluto sozinho promoveria
            // o relógio do browser a terceiro árbitro: um portátil atrasado
            // calcularia vida positiva num token já recusado — o bug original de
            // volta, só para esse utilizador e ainda mais difícil de acreditar.
            // O cliente fica com o MÍNIMO dos dois, por isso nenhum relógio mal
            // acertado pode ALARGAR a validade; só encurtá-la.
            'expires_in' => max(0, $entry['expires_at'] - $now),
            'region' => $region,
            'voice' => $voice,
            'style' => $style ?: null,
            'rate' => $rate,
            'pitch' => $meta['pitch'] ?? '0%',
        ]);
    }

    /**
     * LF-1919 — an ephemeral Azure OpenAI gpt-realtime session for the browser
     * (MIDA_VOICE_ENGINE=realtime). Same gate as speechToken; 404 the same way
     * when the engine is not `realtime` or not configured here. The response
     * carries the ephemeral secret, its expiry, the WebRTC calls URL and the
     * voice — never the resource key (MidaRealtimeSession::mint).
     */
    public function realtimeSession(Request $request, MidaRealtimeSession $realtime): JsonResponse
    {
        if (! MidaAccess::voiceForUser($request->user(), $request)) {
            abort(404);
        }
        if (! MidaRealtimeSession::enabled() || ! MidaRealtimeSession::configured()) {
            return response()->json(['message' => 'Voz em tempo real não configurada neste ambiente.'], 404);
        }
        $unavailable = fn () => response()->json([
            'message' => 'A voz em tempo real não está disponível de momento.',
            // MIDA_REALTIME_FALLBACK: the browser falls back to today's speech chain, or not.
            'fallback' => MidaRealtimeSession::fallback(),
        ], 503);

        // The breaker is open (Azure failing): answer at once, without calling it
        // and without spending the person's daily limit.
        $breaker = app(MidaRealtimeBreaker::class);
        if (! $breaker->allowsAttempt()) {
            return $unavailable();
        }

        // LF-100651 — uma sessão de voz gasta do limite diário como uma mensagem.
        if (! MidaDailyLimit::consume($request->user())) {
            return response()->json(['message' => MidaDailyLimit::MESSAGE, 'limit_reached' => true], 429);
        }

        try {
            $session = $realtime->mint($request->user());
        } catch (RuntimeException|\Illuminate\Http\Client\ConnectionException) {
            $breaker->recordFailure();

            return $unavailable();
        }
        $breaker->recordSuccess();
        $sid = MidaRealtimeSession::markSession($request->user());

        $now = now()->getTimestamp();

        return response()->json([
            'client_secret' => $session['client_secret'],
            'expires_at' => $session['expires_at'],
            // Relative too, for the same reason as speechToken: a browser clock must
            // never be able to extend the secret's life, only shorten it.
            'expires_in' => max(0, $session['expires_at'] - $now),
            'calls_url' => $session['calls_url'],
            'voice' => $session['voice'],
            // LF-101111: this session's id; its tool calls and saved turns carry it.
            'session_id' => $sid,
            // The non-secret knobs the browser needs (MIDA_REALTIME_*): turn detection,
            // timeouts, fallback and lip-sync thresholds. Nothing else reaches it.
        ] + MidaRealtimeSession::clientConfig());
    }

    /**
     * LF-1919 — the usage of one realtime response, as the browser saw it in its
     * `response.done` (the audio goes browser → Azure, so the server never sees
     * the call). Clamped and recorded as client-reported (MidaRealtimeSession::
     * recordUsage). Only after this person minted a session; throttled per user.
     */
    public function realtimeUsage(Request $request, MidaRealtimeSession $realtime): JsonResponse
    {
        if (! MidaAccess::voiceForUser($request->user(), $request)) {
            abort(404);
        }
        if (! MidaRealtimeSession::enabled() || ! MidaRealtimeSession::hasRecentSession($request->user())) {
            return response()->json(['message' => 'Sem sessão de voz em tempo real.'], 404);
        }
        $validated = $request->validate(['usage' => 'required|array', 'kind' => 'sometimes|in:response,transcription']);

        return response()->json(['recorded' => $realtime->recordUsage($validated['usage'], $validated['kind'] ?? 'response')]);
    }

    /**
     * LF-1919 — the browser says WebRTC never came up after a successful mint.
     * Counts toward the breaker at most once per person per cooldown, only after
     * this person minted a session, and can never reset or close it.
     */
    public function realtimeReport(Request $request): JsonResponse
    {
        if (! MidaAccess::voiceForUser($request->user(), $request)) {
            abort(404);
        }
        if (! MidaRealtimeSession::enabled() || ! MidaRealtimeSession::hasRecentSession($request->user())) {
            return response()->json(['message' => 'Sem sessão de voz em tempo real.'], 404);
        }
        $validated = $request->validate([
            'kind' => 'required|string|in:webrtc_failed,transcription_failed',
            'code' => 'nullable|string|max:100',
            'message' => 'nullable|string|max:300',
        ]);

        // LF-1919 (t34 23/11): the person's words were not transcribed. Azure's code and
        // message say why (a missing deployment on DEV); they carry no audio and no words
        // of the person. Logged only: a transcription failure is not a broken session, so
        // it never counts toward the breaker that switches the realtime voice off.
        if ($validated['kind'] === 'transcription_failed') {
            Log::warning('Mida realtime transcription failed', [
                'code' => $validated['code'] ?? null,
                'message' => $validated['message'] ?? null,
            ]);

            return response()->json(['counted' => false]);
        }

        $counted = app(MidaRealtimeBreaker::class)->reportClientFailure((int) $request->user()->id);
        Log::info('Mida realtime client failure', ['kind' => 'webrtc_failed', 'counted' => $counted]);

        return response()->json(['counted' => $counted]);
    }

    /**
     * LF-1919 — one function call of a realtime voice session. Runs through the
     * chat's registry path with the same role scoping; a write tool only ever
     * returns its preview (MidaRealtimeSession::runTool). The output goes back to
     * the model as the function_call_output.
     */
    public function realtimeTool(Request $request, MidaRealtimeSession $realtime): JsonResponse
    {
        if (! MidaAccess::voiceForUser($request->user(), $request)) {
            abort(404);
        }
        if (! MidaRealtimeSession::enabled()) {
            return response()->json(['message' => 'Voz em tempo real não configurada neste ambiente.'], 404);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:100',
            // The model's JSON string, as the realtime event carries it (or already an object).
            'arguments' => 'nullable',
            'call_id' => 'required|string|max:200',
            // LF-101111: the minted session this call belongs to (its sources are recorded there).
            'session_id' => 'required|string|max:64',
            // LF-1953 part 3: the person's conversation, where a write preview is shown with «Confirmar».
            'conversation_id' => 'nullable|integer',
        ]);
        if (! MidaRealtimeSession::knownSession($request->user(), $validated['session_id'])) {
            return response()->json(['message' => 'Sessão de voz desconhecida ou expirada.'], 404);
        }
        // Someone else's conversation is refused before anything runs (403, as the realtime turns).
        $conversation = isset($validated['conversation_id']) ? $this->ownedConversation((int) $validated['conversation_id']) : null;
        $arguments = $validated['arguments'] ?? [];
        if (is_string($arguments)) {
            $arguments = trim($arguments) === '' ? [] : json_decode($arguments, true);
        }
        if (! is_array($arguments)) {
            return response()->json(['call_id' => $validated['call_id'], 'ok' => false,
                'output' => json_encode(['error' => 'Argumentos inválidos.'], JSON_UNESCAPED_UNICODE), 'write_preview' => false]);
        }

        if (! MidaDailyLimit::consume($request->user())) {
            return response()->json(['message' => MidaDailyLimit::MESSAGE, 'limit_reached' => true], 429);
        }

        $name = $validated['name'];
        $startedAt = microtime(true);
        try {
            $result = $realtime->runTool($name, $arguments, $request->user(), $validated['session_id'], $conversation);
        } catch (\Throwable $e) {
            app(MidaErrorReporter::class)->captureTurnFailure($e, $request->user(), null, 'realtime_tool');
            $result = ['ok' => false, 'output' => json_encode(['error' => 'Não foi possível consultar esta informação.'], JSON_UNESCAPED_UNICODE), 'write_preview' => false];
        }

        // The shape of the chat's turn telemetry for one tool call: never arguments nor results.
        Log::info('Mida realtime tool', [
            'name' => \App\Services\Mida\MidaToolRegistry::isKnownTool($name) ? $name : 'unknown',
            'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
            'result_bytes' => strlen($result['output']),
            'ok' => $result['ok'],
            'write_preview' => $result['write_preview'],
        ]);

        return response()->json(['call_id' => $validated['call_id']] + $result);
    }

    /**
     * LF-101111 — one finished utterance of a realtime voice session (the
     * person's transcript or Mida's spoken reply), saved in the person's own
     * conversation like a typed turn. Same voice gate, only after this person
     * minted a session; no model call, so no daily limit. `saved: false` when a
     * source the session read is no longer valid (MidaRealtimeSession::saveTurn).
     */
    public function realtimeTurn(Request $request, int $id, MidaRealtimeSession $realtime): JsonResponse
    {
        if (! MidaAccess::voiceForUser($request->user(), $request)) {
            abort(404);
        }
        if (! MidaRealtimeSession::enabled() || ! MidaRealtimeSession::hasRecentSession($request->user())) {
            return response()->json(['message' => 'Sem sessão de voz em tempo real.'], 404);
        }
        $validated = $request->validate([
            'role' => 'required|string|in:user,assistant',
            'content' => 'required|string|max:8000',
            'session_id' => 'required|string|max:64',
        ]);
        $conversation = $this->ownedConversation($id);
        // t41 a2: a turn is linked to the sources of the session it was spoken in, never another's.
        if (! MidaRealtimeSession::knownSession($request->user(), $validated['session_id'])) {
            return response()->json(['message' => 'Sessão de voz desconhecida ou expirada.', 'saved' => false], 404);
        }
        $message = $realtime->saveTurn($conversation, $request->user(), $validated['session_id'], $validated['role'], $validated['content']);

        return response()->json(['saved' => $message !== null, 'id' => $message?->id]);
    }

    /** Pede um token novo ao STS do Azure. Lança quando o Azure recusa. */
    private function mintSpeechToken(string $key, string $region): string
    {
        $response = Http::withHeaders([
            'Ocp-Apim-Subscription-Key' => $key,
            'Content-Length' => '0',
        ])->timeout(10)->post("https://{$region}.api.cognitive.microsoft.com/sts/v1.0/issueToken");

        if (! $response->successful()) {
            Log::warning('Mida speech token request failed', ['status' => $response->status()]);
            throw new RuntimeException('Azure Speech token request failed');
        }

        return $response->body();
    }

    /**
     * O `exp` do JWT que o STS devolve, em segundos unix.
     *
     * Lê-se em vez de se assumir «10 minutos»: o prazo é do Azure e pode mudar,
     * e foi precisamente uma constante nossa sobre um prazo deles que criou o
     * LF-100278. null quando o corpo não for um JWT que se consiga ler.
     */
    private function jwtExpiry(string $jwt): ?int
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }

        $b64 = strtr($parts[1], '-_', '+/');
        $payload = base64_decode($b64.str_repeat('=', (4 - strlen($b64) % 4) % 4), true);
        if ($payload === false) {
            return null;
        }

        $claims = json_decode($payload, true);
        $exp = is_array($claims) ? ($claims['exp'] ?? null) : null;

        return is_numeric($exp) ? (int) $exp : null;
    }

    public function index(): JsonResponse
    {
        $conversations = MidaConversation::where('user_id', Auth::id())
            ->select(['id', 'title', 'updated_at'])
            ->withTitleVisibility()
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();

        return response()->json(['conversations' => $conversations]);
    }

    public function store(): JsonResponse
    {
        $conversation = MidaConversation::create([
            'user_id' => Auth::id(),
            'title' => 'Nova conversa',
        ]);

        return response()->json([
            'conversation' => $conversation->only(['id', 'title', 'updated_at']),
        ], 201);
    }

    public function show(int $id): JsonResponse
    {
        $conversation = $this->ownedConversation($id);

        $messages = $conversation->messages()
            ->whereIn('role', ['user', 'assistant'])
            ->orderBy('created_at')->orderBy('id')
            ->get(['id', 'conversation_id', 'role', 'content', 'content_format', 'tool_calls', 'created_at']);
        // LF-1661 fatia B — os ficheiros de cada pergunta, para o histórico os
        // mostrar (descarregar, ligar um CC). Só com a flag e só os do dono.
        $attachments = \App\Http\Controllers\MidaAttachmentController::enabled()
            ? \App\Models\MidaAttachment::where('conversation_id', $conversation->id)->where('user_id', Auth::id())
                ->whereNotNull('message_id')->orderBy('id')->get()->groupBy('message_id')
            : collect();
        return app(\App\Services\Mida\MidaFragmentStore::class)->readMessages($messages, fn () => response()->json([
            'conversation' => $conversation->only(['id', 'title']),
            'messages' => $messages->map(fn ($message) => $message->only(['id', 'role', 'content', 'created_at'])
                + ($attachments->has($message->id) ? ['attachments' => $attachments[$message->id]
                    ->map(fn ($a) => \App\Http\Controllers\MidaAttachmentController::present($a))->values()] : [])),
        ]), Auth::user());
    }

    /**
     * shown_message_id: the assistant message the tab last showed (a bare «sim»
     * answers only that one). voice: the text came from speech recognition,
     * which never confirms a write (MidaWriteGate::authorize).
     */
    private const MESSAGE_RULES = [
        'message' => 'required|string|max:4000',
        'shown_message_id' => 'nullable|integer',
        'voice' => 'sometimes|boolean',
        // LF-1559 — the page the widget is on. Never trusted, and never a reason
        // to refuse the message: MidaPageContext types every piece itself,
        // resolves the route and re-checks the record for the user.
        'page' => 'sometimes|nullable|array',
        // LF-1661 — ficheiros carregados antes (MidaAttachmentController::store):
        // do mesmo utilizador, da mesma conversa e ainda não usados.
        'attachment_ids' => 'sometimes|array|max:'.\App\Support\MidaUploadLimit::PER_MESSAGE,
        'attachment_ids.*' => 'integer|distinct|min:1',
        // LF-100712 — what the repeat guard reads (MidaChatService::targetStillOpen):
        // the prefillable form open on screen, the month/year of the URL, and a
        // values-free flag for any other filter. Listed WITHOUT type rules: a
        // malformed key must never cost the user their message (422). client()
        // and MidaPageContext type and range them, and drop what is invalid
        // (the guard then fails open).
        // With nested rules, validated() keeps only the listed keys: path and
        // record are listed without constraints so they still pass untouched.
        'page.path' => 'sometimes|nullable',
        'page.record' => 'sometimes|nullable',
        'page.record.type' => 'sometimes|nullable',
        'page.record.id' => 'sometimes|nullable',
        'page.open_form' => 'sometimes|nullable',
        'page.query' => 'sometimes|nullable',
        'page.query.month' => 'sometimes|nullable',
        'page.query.year' => 'sometimes|nullable',
        'page.other_query' => 'sometimes|nullable',
    ];

    private static function client(array $validated): array
    {
        return [
            'shown_message_id' => isset($validated['shown_message_id']) ? (int) $validated['shown_message_id'] : null,
            'voice' => (bool) ($validated['voice'] ?? false),
            'page' => is_array($validated['page'] ?? null) ? [
                'path' => $validated['page']['path'] ?? null,
                'record' => is_array($validated['page']['record'] ?? null) ? [
                    'type' => $validated['page']['record']['type'] ?? null,
                    'id' => $validated['page']['record']['id'] ?? null,
                ] : null,
                'open_form' => $validated['page']['open_form'] ?? null,
                'query' => is_array($validated['page']['query'] ?? null) ? [
                    'month' => $validated['page']['query']['month'] ?? null,
                    'year' => $validated['page']['query']['year'] ?? null,
                ] : null,
                'other_query' => filter_var($validated['page']['other_query'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ] : null,
        ];
    }

    public function sendMessage(Request $request, int $id, MidaChatService $chat): JsonResponse
    {
        $conversation = $this->ownedConversation($id);

        $validated = $request->validate(self::MESSAGE_RULES);
        $attachmentIds = $this->requestedAttachments($validated, $conversation);

        // LF-100651 — limite diário por pessoa, gasto antes de chamar a IA. 429
        // com a mensagem: o widget mostra-a como resposta da Mida (⚠️ …).
        if (! MidaDailyLimit::consume(Auth::user())) {
            return response()->json(['message' => MidaDailyLimit::MESSAGE, 'limit_reached' => true], 429);
        }

        $turn = MidaTurnAttachments::claim($attachmentIds, $conversation, Auth::user());
        try {
            $assistant = $chat->send($conversation, Auth::user(), $validated['message'], $turn->client(self::client($validated)));
            $turn->attachTo($assistant);
        } catch (RuntimeException $e) {
            $turn->release();
            if (! $e instanceof \App\Services\Mida\MidaProviderException) {
                app(MidaErrorReporter::class)->captureTurnFailure($e, Auth::user(), $conversation->id, 'send');
            }

            return response()->json(['message' => \App\Services\Mida\MidaProviderException::publicFailure($e)], 503);
        } catch (\Throwable $e) {
            $turn->release();
            app(MidaErrorReporter::class)->captureTurnFailure($e, Auth::user(), $conversation->id, 'send');

            return response()->json([
                'message' => 'Ocorreu um erro ao processar o pedido. Tente novamente.',
            ], 500);
        }

        return response()->json([
            'message' => [
                'id' => $assistant->id,
                'role' => 'assistant',
                'content' => $assistant->content,
                'created_at' => $assistant->created_at,
                'navigation' => $assistant->navigation,
                // LF-1737 — os nomes que greet_guest pôs no palco (modo evento).
                'guests' => $assistant->guests ?? [],
                'scoreboard' => $assistant->scoreboard,
            ],
            'conversation' => $conversation->fresh()->only(['id', 'title']),
        ]);
    }

    /**
     * Streaming twin of sendMessage(): the same turn, the same persistence, but
     * the reply reaches the browser as it is generated instead of after the whole
     * agentic loop (several Azure round-trips) has finished. That wait was the
     * single biggest quality gap — seconds of silence with no sign of life.
     *
     * SSE contract (the frontend is written against exactly this):
     *   event: tool   data: {"name":"get_commission_summary","label":"A consultar as tuas comissões…"}
     *   event: delta  data: {"text":"…"}
     *   event: guest  data: {"name":"Ana","area":"Crédito"}   (LF-1737, só no modo evento)
 *   event: done   data: {"message_id":123,"content":"<texto final>","tokens":1234,"guests":[…],"scoreboard":{…}|null}
     *   event: error  data: {"message":"…"}            (PT-PT, user-facing)
     *
     * The stream ALWAYS ends after exactly one `done` or one `error`.
     *
     * Laravel 11 has no response()->eventStream() (that arrived in 12), so this
     * is a StreamedResponse with the headers a proxy needs to leave it alone:
     * text/event-stream, no-cache, and X-Accel-Buffering: no — without that last
     * one nginx buffers the whole body and the user waits exactly as long as
     * before, only now with more code.
     */
    public function streamMessage(Request $request, int $id, MidaChatService $chat): StreamedResponse
    {
        $conversation = $this->ownedConversation($id);

        $validated = $request->validate(self::MESSAGE_RULES);
        $attachmentIds = $this->requestedAttachments($validated, $conversation);

        $user = Auth::user();

        // LF-100651 — gasto já aqui, no pedido (e não dentro do stream), antes de
        // qualquer chamada à IA. A recusa vai como o `error` do contrato SSE com
        // status 200: um status de erro faria o widget repetir a pergunta pela
        // rota normal (o caminho alternativo de quando não há stream).
        $allowed = MidaDailyLimit::consume($user);
        // Reclamados aqui, no pedido: dois pedidos com os mesmos ids não passam ambos.
        $turn = $allowed ? MidaTurnAttachments::claim($attachmentIds, $conversation, $user) : MidaTurnAttachments::none();

        $response = new StreamedResponse(function () use ($chat, $conversation, $user, $validated, $allowed, $turn) {
            $emit = function (string $event, array $data): void {
                if (connection_aborted()) {
                    throw new RuntimeException('A conversa já não está disponível.');
                }
                echo 'event: '.$event."\n";
                // INVALID_UTF8_SUBSTITUTE: a delta can end mid-multibyte-character
                // on the wire, and json_encode returning false would silently ship
                // an empty `data:` line instead of the text.
                echo 'data: '.json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)."\n\n";
                $this->flush();
            };

            if (! $allowed) {
                $emit('error', ['message' => MidaDailyLimit::MESSAGE, 'limit_reached' => true]);

                return;
            }

            try {
                $assistant = $chat->stream($conversation, $user, $validated['message'], $emit, $turn->client(self::client($validated)));
                $turn->attachTo($assistant);

                app(\App\Services\Mida\MidaFragmentStore::class)->emitMessage($assistant, $user,
                    fn ($fresh) => $emit('done', [
                        'message_id' => $assistant->id,
                        'content' => (string) $fresh->content,
                        'tokens' => (int) ($assistant->tokens_used ?? 0),
                        'navigation' => $assistant->navigation,
                        'guests' => $assistant->guests ?? [],
                        'scoreboard' => $assistant->scoreboard,
                    ]));
            } catch (RuntimeException $e) {
                $turn->release();
                if (! $e instanceof \App\Services\Mida\MidaProviderException) {
                    app(MidaErrorReporter::class)->captureTurnFailure($e, $user, $conversation->id, 'stream');
                }
                $emit('error', ['message' => \App\Services\Mida\MidaProviderException::publicFailure($e)]);
            } catch (\Throwable $e) {
                $turn->release();
                app(MidaErrorReporter::class)->captureTurnFailure($e, $user, $conversation->id, 'stream');

                $emit('error', ['message' => 'Ocorreu um erro ao processar o pedido. Tente novamente.']);
            }
        });

        $response->headers->set('Content-Type', 'text/event-stream');
        $response->headers->set('Cache-Control', 'no-cache, no-transform');
        $response->headers->set('Connection', 'keep-alive');
        // nginx / Coolify's proxy: do not buffer this response.
        $response->headers->set('X-Accel-Buffering', 'no');

        return $response;
    }

    /**
     * Push whatever PHP is holding out to the client. Guarded because a test (or
     * a CLI server) runs with no output buffer at all, and ob_flush() on an empty
     * stack raises a notice that would land inside the SSE body.
     */
    private function flush(): void
    {
        if (ob_get_level() > 0) {
            @ob_flush();
        }

        @flush();
    }

    public function updateTitle(Request $request, int $id): JsonResponse
    {
        $conversation = $this->ownedConversation($id);

        $validated = $request->validate([
            'title' => 'required|string|max:120',
        ]);

        \App\Services\Mida\MidaPrivateQueries::run(fn () => $conversation->update(['title' => $validated['title']]));

        return response()->json(['conversation' => $conversation->only(['id', 'title'])]);
    }

    public function destroy(int $id): JsonResponse
    {
        $conversation = $this->ownedConversation($id);
        // As mensagens saem com a conversa (MidaConversation::booted). A
        // transacção só vale onde a tabela for InnoDB; em MyISAM a ordem
        // (mensagens primeiro) é o que evita texto órfão.
        app(\App\Services\Mida\MidaFragmentStore::class)->deleteConversation($conversation);

        return response()->json(['deleted' => true]);
    }

    /**
     * LF-1661 — os attachment_ids do pedido, verificados antes de gastar o
     * limite diário: a flag ligada, e cada id um anexo deste utilizador, desta
     * conversa e ainda não usado. Senão 422 e nada é gasto. A reclamação
     * atómica vem depois (MidaTurnAttachments::claim).
     *
     * @return list<int>
     */
    private function requestedAttachments(array $validated, MidaConversation $conversation): array
    {
        $ids = array_values(array_unique(array_map('intval', $validated['attachment_ids'] ?? [])));
        if ($ids === []) {
            return [];
        }
        if (! \App\Http\Controllers\MidaAttachmentController::enabled()) {
            abort(response()->json(['message' => 'O envio de ficheiros à Mida não está disponível.'], 422));
        }
        $usable = \App\Models\MidaAttachment::whereIn('id', $ids)
            ->where('user_id', Auth::id())
            ->where('conversation_id', $conversation->id)
            ->whereNull('sent_at')->whereNull('message_id')
            ->count();
        if ($usable !== count($ids)) {
            abort(response()->json(['message' => MidaTurnAttachments::INVALID], 422));
        }

        return $ids;
    }

    private function ownedConversation(int $id): MidaConversation
    {
        $conversation = MidaConversation::findOrFail($id);
        if ($conversation->user_id !== Auth::id()) {
            abort(403, 'Esta conversa não lhe pertence.');
        }

        return $conversation;
    }
}

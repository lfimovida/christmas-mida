<?php

namespace App\Http\Controllers;

use App\Models\GeneralSetting;
use App\Models\MidaConversation;
use App\Services\Mida\MidaChatService;
use App\Services\Mida\MidaErrorReporter;
use App\Support\MidaAccess;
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
        // Same answer as the shared midaEnabled prop, god mode included.
        if (! MidaAccess::forUser(request()->user(), request())) {
            abort(404);
        }
    }

    /**
     * Mint a short-lived Azure Speech authorization token for the browser.
     * The subscription key stays server-side; the token is valid for 10 minutes
     * and is cached for 9 so a chatty user does not hammer the STS endpoint.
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

        $token = Cache::remember('mida.speech.token', now()->addMinutes(9), function () use ($key, $region) {
            $response = Http::withHeaders([
                'Ocp-Apim-Subscription-Key' => $key,
                'Content-Length' => '0',
            ])->timeout(10)->post("https://{$region}.api.cognitive.microsoft.com/sts/v1.0/issueToken");

            if (! $response->successful()) {
                Log::warning('Mida speech token request failed', ['status' => $response->status(), 'body' => mb_substr($response->body(), 0, 300)]);
                throw new RuntimeException('Azure Speech token request failed');
            }

            return $response->body();
        });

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

        return response()->json([
            'token' => $token,
            'region' => $region,
            'voice' => $voice,
            'style' => $style ?: null,
            'rate' => $rate,
            'pitch' => $meta['pitch'] ?? '0%',
        ]);
    }

    public function index(): JsonResponse
    {
        $conversations = MidaConversation::where('user_id', Auth::id())
            ->orderByDesc('updated_at')
            ->limit(50)
            ->get(['id', 'title', 'updated_at']);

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
            ->get(['id', 'role', 'content', 'created_at']);

        return response()->json([
            'conversation' => $conversation->only(['id', 'title']),
            'messages' => $messages,
        ]);
    }

    public function sendMessage(Request $request, int $id, MidaChatService $chat): JsonResponse
    {
        $conversation = $this->ownedConversation($id);

        $validated = $request->validate([
            'message' => 'required|string|max:4000',
        ]);

        try {
            $assistant = $chat->send($conversation, Auth::user(), $validated['message']);
        } catch (RuntimeException $e) {
            // Expected, user-facing failures (timeout, provider down, etc.).
            return response()->json(['message' => $e->getMessage()], 503);
        } catch (\Throwable $e) {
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
     *   event: done   data: {"message_id":123,"content":"<texto final>","tokens":1234}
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

        $validated = $request->validate([
            'message' => 'required|string|max:4000',
        ]);

        $user = Auth::user();

        $response = new StreamedResponse(function () use ($chat, $conversation, $user, $validated) {
            $emit = function (string $event, array $data): void {
                echo 'event: ' . $event . "\n";
                // INVALID_UTF8_SUBSTITUTE: a delta can end mid-multibyte-character
                // on the wire, and json_encode returning false would silently ship
                // an empty `data:` line instead of the text.
                echo 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n\n";
                $this->flush();
            };

            try {
                $assistant = $chat->stream($conversation, $user, $validated['message'], $emit);

                $emit('done', [
                    'message_id' => $assistant->id,
                    'content' => (string) $assistant->content,
                    'tokens' => (int) ($assistant->tokens_used ?? 0),
                    'navigation' => $assistant->navigation,
                ]);
            } catch (RuntimeException $e) {
                // Expected, user-facing failures (timeout, provider down). Already
                // reported to GlitchTip by MidaChatService with the Azure status.
                $emit('error', ['message' => $e->getMessage()]);
            } catch (\Throwable $e) {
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

        $conversation->update(['title' => $validated['title']]);

        return response()->json(['conversation' => $conversation->only(['id', 'title'])]);
    }

    public function destroy(int $id): JsonResponse
    {
        $this->ownedConversation($id)->delete();

        return response()->json(['deleted' => true]);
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

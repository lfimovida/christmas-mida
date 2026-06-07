<?php

namespace App\Http\Controllers;

use App\Models\MidaConversation;
use App\Services\Mida\MidaChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * HTTP surface for the Mida AI agent. Session-authenticated (web-api), every
 * action scoped to the current user's own conversations.
 */
class MidaController extends Controller
{
    public function __construct()
    {
        // The widget is only mounted when enabled, but guard the API too.
        if (! config('services.mida.enabled')) {
            abort(404);
        }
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
            Log::error('Mida send failed', ['error' => $e->getMessage()]);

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
            ],
            'conversation' => $conversation->fresh()->only(['id', 'title']),
        ]);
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

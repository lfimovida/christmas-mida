<?php

namespace App\Http\Controllers;

use App\Services\Speech\SpeechTranscriptionException;
use App\Services\TranscriptionRefused;
use App\Services\WhatsAppTranscriptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class WhatsAppTranscriptionController extends Controller
{
    public function __invoke(Request $request, WhatsAppTranscriptionService $service, int $proposalId, int $messageId): JsonResponse
    {
        try {
            $user = $request->user();
            if (! $user) {
                throw new TranscriptionRefused('Recurso indisponível.', 404);
            }
            $result = $request->isMethod('GET')
                ? $service->authorizeAndStatus($user, $proposalId, $messageId)
                : $service->authorizeAndStart($user, $proposalId, $messageId, $request->boolean('retry'));

            return response()->json($result, ! $request->isMethod('GET') && $result['status'] === 'pending' ? 202 : 200)
                ->header('Cache-Control', 'private, no-store');
        } catch (TranscriptionRefused $e) {
            return response()->json(['message' => $e->getMessage()], $e->status)->header('Cache-Control', 'private, no-store');
        } catch (Throwable) {
            // Nunca passar QueryException/bindings/trace ao handler global.
            Log::warning('WhatsApp transcrição: pedido indisponível');

            return response()->json(['message' => SpeechTranscriptionException::MESSAGES['unavailable']], 503)
                ->header('Cache-Control', 'private, no-store');
        }
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Proposal;
use App\Models\WhatsAppMessage;
use App\Services\TranscriptionRefused;
use App\Services\WhatsAppTranscriptionService;
use App\Support\ProcessManagementAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * LF-1465 — «Transcrever» numa nota de voz da conversa WhatsApp do processo.
 *
 * Autorização: a do ficheiro da mensagem (canViewProposalDocuments), a mesma
 * que a rota process.whatsapp.media aplica ao áudio. Transcrever é ler o
 * conteúdo do áudio; quem não pode abrir o ficheiro (o Consultor, a rede
 * externa) também não pode pedir o texto — senão a transcrição seria a porta
 * lateral para o que a rota do ficheiro recusa.
 */
class WhatsAppTranscriptionController extends Controller
{
    public function __invoke(Request $request, WhatsAppTranscriptionService $service, $proposalId, $messageId): JsonResponse
    {
        $user = Auth::user();
        if (! $user || ! ProcessManagementAccess::allows($user)) {
            abort(404);
        }

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail($proposalId);
        if (! ProcessManagementAccess::canViewDocuments($user, $proposal)) {
            abort(403, 'Não tem permissão para ver os ficheiros deste processo.');
        }

        // Da mensagem DESTE processo: o id de outro processo é 404.
        $message = WhatsAppMessage::where('proposal_id', $proposal->id)->findOrFail($messageId);

        try {
            $result = $service->transcribe($message, $request->boolean('retry'));
        } catch (TranscriptionRefused $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }

        return response()->json([
            'transcription'  => $result['text'],
            'transcribed_at' => $result['transcribed_at']?->format('d-m-Y H:i'),
            'cached'         => $result['cached'],
            'no_speech'      => $result['no_speech'],
        ]);
    }
}

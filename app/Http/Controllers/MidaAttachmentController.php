<?php

namespace App\Http\Controllers;

use App\Models\AccountHolder;
use App\Models\MidaAttachment;
use App\Models\MidaConversation;
use App\Services\Mida\Attachments\MidaAttachmentCitizenCard;
use App\Services\Mida\Attachments\MidaAttachmentStore;
use App\Services\Mida\Attachments\MidaExtractionBudget;
use App\Services\Mida\MidaToolRegistry;
use App\Support\IdentityDocumentAccess;
use App\Support\MidaAccess;
use App\Support\MidaUploadLimit;
use App\Support\ProcessManagementAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * LF-1661 — anexos do chat da Mida (fatia A, só servidor): carregar, descarregar
 * (só o dono) e indicar o processo/titular de um Cartão de Cidadão (D5 b).
 *
 * Atrás de MIDA_CHAT_UPLOADS_ENABLED (desligada: 404) e da mesma visibilidade
 * da Mida que o MidaController. Cada anexo só existe para o seu dono: o anexo
 * de outra pessoa responde como um que não existe (404).
 */
class MidaAttachmentController extends Controller
{
    /**
     * Em cada ação, e não no construtor: o router reutiliza a instância do
     * controlador entre pedidos do mesmo processo (testes, Octane), e a flag ou
     * a visibilidade podem ter mudado entretanto.
     */
    private function gate(Request $request): void
    {
        if (! self::enabled() || ! MidaAccess::chatForUser($request->user(), $request)) {
            abort(404);
        }
    }

    public static function enabled(): bool
    {
        return filter_var(config('services.mida.chat_uploads_enabled', false), FILTER_VALIDATE_BOOLEAN);
    }

    /** POST /web-api/mida/conversations/{id}/attachments (multipart: files[]). */
    public function store(Request $request, int $id, MidaAttachmentStore $store): JsonResponse
    {
        $this->gate($request);
        $conversation = $this->ownedConversation($id);

        $request->validate([
            'files' => 'required|array|min:1|max:'.MidaUploadLimit::PER_MESSAGE,
            'files.*' => 'required|file',
        ], [
            'files.max' => 'Pode enviar até '.MidaUploadLimit::PER_MESSAGE.' ficheiros de cada vez.',
        ]);
        $files = array_values((array) $request->file('files'));

        // Tudo ou nada: um ficheiro recusado recusa o pedido, antes de gastar o limite.
        $errors = [];
        foreach ($files as $index => $file) {
            if (($reason = MidaAttachmentStore::refusal($file)) !== null) {
                $errors["files.{$index}"] = [$reason];
            }
        }
        if ($errors !== []) {
            return response()->json(['message' => reset($errors)[0], 'errors' => $errors], 422);
        }

        $user = Auth::user();
        if (! MidaUploadLimit::consume($user, count($files))) {
            return response()->json(['message' => MidaUploadLimit::MESSAGE, 'limit_reached' => true], 429);
        }

        $stored = [];
        // #996 C1: um orçamento de tempo e de chamadas à visão para o pedido todo.
        $budget = new MidaExtractionBudget;
        try {
            foreach ($files as $file) {
                $stored[] = $store->store($file, $conversation, $user, $budget);
            }
        } catch (\Throwable $e) {
            MidaUploadLimit::refund($user, count($files) - count($stored));
            Log::warning('Mida: falha ao guardar um anexo', ['conversation_id' => (int) $conversation->id, 'error_class' => $e::class]);

            return response()->json([
                'message' => 'Não foi possível guardar o ficheiro. Tente novamente.',
                'attachments' => array_map(fn ($a) => self::present($a), $stored),
            ], 500);
        }

        return response()->json(['attachments' => array_map(fn ($a) => self::present($a), $stored)], 201);
    }

    /** GET /web-api/mida/attachments/{attachment}/ficheiro — só o dono, só PDF/JPEG/PNG, inline. */
    public function show(Request $request, int $attachment): Response
    {
        $this->gate($request);
        $row = $this->ownedAttachment($attachment);
        $ext = MidaAttachmentStore::ALLOWED[$row->mime] ?? null;
        $bytes = $ext === null ? null : MidaAttachmentStore::contents($row);
        abort_if($bytes === null, 404);

        $name = rawurlencode(pathinfo((string) $row->original_name, PATHINFO_FILENAME).'.'.$ext);

        return response($bytes, 200, [
            'Content-Type' => $row->mime,
            'Content-Disposition' => "inline; filename=\"documento.{$ext}\"; filename*=UTF-8''{$name}",
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox",
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * POST /web-api/mida/attachments/{attachment}/titular — D5 b: o processo e
     * o titular de um anexo que parece um Cartão de Cidadão. Com o
     * consentimento desse titular assinado, o CC é lido e o texto guardado;
     * sem ele, recusa com a frase da regra do OCR e nada fica guardado.
     */
    public function linkCitizenCard(Request $request, int $attachment, MidaAttachmentCitizenCard $cc, MidaAttachmentStore $store): JsonResponse
    {
        $this->gate($request);
        $row = $this->ownedAttachment($attachment);
        $validated = $request->validate([
            'proposal_id' => 'required|integer|min:1',
            'account_holder_id' => 'required|integer|min:1',
        ]);
        if (! $row->cc_suspected) {
            return response()->json(['message' => 'Este ficheiro não parece um Cartão de Cidadão.'], 422);
        }

        // Um CC ligado não muda de processo: sair do alcance da retirada do
        // primeiro processo seria a forma de o guardar sem consentimento.
        if ($row->cc_unlocked_at !== null || $row->proposal_id !== null) {
            return response()->json(['message' => MidaAttachmentCitizenCard::ALREADY_LINKED, 'read' => false], 409);
        }
        $proposalId = (int) $validated['proposal_id'];
        $holderId = (int) $validated['account_holder_id'];
        [$refusal, $status] = $cc->refusal(Auth::user(), $proposalId, $holderId);
        if ($refusal !== null) {
            return response()->json(['message' => $refusal, 'read' => false], $status);
        }

        // M1: antes do Azure, o OCR local tem de mostrar que o cartão é deste
        // titular (NIF, ou data de nascimento + nome). Sem isso, nada sai e nada
        // fica guardado; não há forma de o confirmar à mão.
        $holder = AccountHolder::find($holderId);
        $matched = $holder ? array_values(array_filter($store->citizenCardPages($row), fn (string $page) => MidaAttachmentCitizenCard::matchesHolder($page, $holder))) : [];
        if ($matched === []) {
            Log::info('Mida: CC anexado não confirmado para o titular escolhido', ['attachment_id' => (int) $row->id]);

            return response()->json(['message' => MidaAttachmentCitizenCard::MISMATCH, 'read' => false], 422);
        }

        // A leitura (Azure, até 60 s) fica fora do lock; a regra volta a ser
        // verificada COM lock antes de guardar, e um consentimento retirado
        // entretanto deita o texto fora.
        $read = $store->readCitizenCard($row, $matched);
        // O que o Azure leu tem de mostrar o mesmo titular (e um só cartão): se
        // não, o texto é deitado fora e não chega ao modelo nem fica guardado.
        if (! MidaAttachmentCitizenCard::matchesHolder($read['text'], $holder)) {
            Log::info('Mida: CC anexado não confirmado para o titular escolhido (leitura)', ['attachment_id' => (int) $row->id]);

            return response()->json(['message' => MidaAttachmentCitizenCard::MISMATCH, 'read' => false], 422);
        }
        try {
            $outcome = DB::transaction(function () use ($row, $cc, $proposalId, $holderId, $read) {
                $locked = MidaAttachment::whereKey($row->id)->where('user_id', Auth::id())->lockForUpdate()->first();
                if (! $locked || $locked->cc_unlocked_at !== null || $locked->proposal_id !== null) {
                    return [MidaAttachmentCitizenCard::ALREADY_LINKED, 409];
                }
                [$refusal, $status] = $cc->refusal(Auth::user(), $proposalId, $holderId, lock: true);
                if ($refusal !== null) {
                    return [$refusal, $status];
                }

                return MidaAttachmentStore::saveCitizenCard($locked, $proposalId, $holderId, $read);
            });
        } catch (QueryException) {
            // MariaDB com snapshot isolation (1020): o consentimento mudou durante a leitura.
            return response()->json(['message' => 'O processo mudou entretanto. Tente novamente.', 'read' => false], 409);
        }
        if (is_array($outcome)) {
            return response()->json(['message' => $outcome[0], 'read' => false], $outcome[1]);
        }

        return response()->json(['attachment' => self::present($outcome), 'read' => true]);
    }

    /**
     * POST /web-api/mida/attachments/{attachment}/titulares (q) — fatia B: os
     * titulares que a pessoa pode indicar para um CC por ler (nome do titular
     * ou número do processo, 2+ caracteres, até 10). Só aparece o que o
     * /titular aceitaria antes do consentimento: processo de crédito que a Mida
     * lhe mostra (canReadProcess) e cujo CC ela pode abrir
     * (IdentityDocumentAccess). O consentimento fica para o /titular, que diz
     * a frase da regra à pessoa.
     */
    public function holders(Request $request, int $attachment, MidaToolRegistry $tools): JsonResponse
    {
        $this->gate($request);
        $row = $this->ownedAttachment($attachment);
        $q = trim((string) $request->input('q', ''));
        $user = Auth::user();
        if (! $row->ccLocked() || $row->proposal_id !== null || mb_strlen($q) < 2 || mb_strlen($q) > 100
            || ! ProcessManagementAccess::allows($user)) {
            return response()->json(['results' => []]);
        }

        $like = '%'.addcslashes($q, '%_\\').'%';
        $scope = ProcessManagementAccess::proposalsQuery($user)
            ->where('stage', '!=', 'Recusado RGPD')->select('proposals.id');
        // O âmbito vem ANTES do limit(30): sem ele, 30 titulares mais recentes
        // fora do alcance da pessoa escondiam os dela (o filtro abaixo é por linha).
        $holders = AccountHolder::query()
            ->whereHas('fundingProposal', fn ($f) => $f->whereIn('proposal_id', $scope))
            ->where(fn ($w) => $w->where('name', 'like', $like)
                ->orWhereHas('fundingProposal.proposal', fn ($p) => $p->where('number', 'like', $like)))
            ->with('fundingProposal.proposal')
            ->orderByDesc('id')->limit(30)->get();

        $allowed = [];
        $results = [];
        foreach ($holders as $holder) {
            $proposal = $holder->fundingProposal?->proposal;
            if (! $proposal) {
                continue;
            }
            $allowed[$proposal->id] ??= $tools->canReadProcess($user, (int) $proposal->id)
                && IdentityDocumentAccess::refusal($user, $proposal) === null;
            if (! $allowed[$proposal->id]) {
                continue;
            }
            $results[] = [
                'proposal_id' => (int) $proposal->id,
                'process_number' => $proposal->number,
                'account_holder_id' => (int) $holder->id,
                'name' => $holder->name,
                'first_holder' => (bool) $holder->first_holder,
            ];
            if (count($results) === 10) {
                break;
            }
        }

        return response()->json(['results' => $results]);
    }

    /** O que o browser recebe: nunca o caminho, o hash nem o texto. */
    public static function present(MidaAttachment $attachment): array
    {
        return [
            'id' => (int) $attachment->id,
            'name' => (string) $attachment->original_name,
            'mime' => $attachment->mime,
            'size' => (int) $attachment->size,
            'pages' => $attachment->page_count,
            'detected_type' => $attachment->detected_type,
            'cc_suspected' => (bool) $attachment->cc_suspected,
            'cc_locked' => $attachment->ccLocked(),
        ];
    }

    private function ownedConversation(int $id): MidaConversation
    {
        $conversation = MidaConversation::findOrFail($id);
        if ($conversation->user_id !== Auth::id()) {
            abort(403, 'Esta conversa não lhe pertence.');
        }

        return $conversation;
    }

    private function ownedAttachment(int $id): MidaAttachment
    {
        $attachment = MidaAttachment::whereKey($id)->where('user_id', Auth::id())->first();
        abort_if($attachment === null, 404);

        return $attachment;
    }
}

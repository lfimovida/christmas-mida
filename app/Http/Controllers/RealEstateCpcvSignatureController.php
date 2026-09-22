<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\RealEstateCpcvSignatureRequest;
use App\Services\DocumentStorageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A página pública onde chega o CPCV assinado — LF-100244.
 *
 * Decalque do [[RealEstateListingContractController]], e com a mesma regra no
 * centro: **o ficheiro que entra aqui não é o CPCV do processo**. Fica preso
 * ao pedido até o consultor o validar. Um PDF trocado por quem assinou não faz
 * o processo andar para a escritura.
 *
 * O CPCV é um **documento**, não uma fotografia: vai para o disco **privado**,
 * atrás de uma rota autenticada, como os documentos do imóvel. Nada do que
 * entra por aqui toca no disco público nem no ramo das fotografias.
 *
 * ## Quando é que este link deixa de abrir
 *
 * Três condições, e a terceira é nova (M3 da revisão):
 *
 *  - substituído (o consultor pediu de novo) ou já validado — colunas do
 *    pedido, factos sobre **este pedido**;
 *  - **o processo fechou** — perguntado à porta, como o link do comprador
 *    pergunta `advertises()` e o do proprietário pergunta `isCompleted()`.
 *    Sem isto, um token aceitava ficheiros num processo já **Recusado**: não
 *    é disco sem limite (cada envio substitui o anterior) mas é trabalho sem
 *    limite, no disco privado, a pedido de um anónimo.
 */
class RealEstateCpcvSignatureController extends Controller
{
    /** Os formatos que alguém consegue mesmo produzir: PDF ou foto. */
    public const UPLOAD_MIMES = 'pdf,jpg,jpeg,png';

    public const UPLOAD_MAX_KB = 16384;

    public function show(string $token): Response
    {
        $signatureRequest = RealEstateCpcvSignatureRequest::with(['process.house', 'document'])
            ->where('token', $token)
            ->firstOrFail();

        $process = $signatureRequest->process;

        $state = match (true) {
            ! $signatureRequest->isOpen() => 'expired',
            $this->processClosed($signatureRequest) => 'expired',
            $signatureRequest->document_id !== null => 'received',
            default => 'pending',
        };

        $house = $process?->resolvedHouse();

        return Inertia::render('Public/RealEstateCpcvSignature', [
            'state' => $state,
            'token' => $signatureRequest->token,
            'recipientName' => $state === 'expired' ? null : $signatureRequest->recipient_name,
            'propertyLabel' => $state === 'expired' ? null : $house?->location,
            'propertyCity' => $state === 'expired' ? null : $house?->city,
            'uploadedAt' => $signatureRequest->uploaded_at?->toIso8601String(),
            'uploadedName' => $signatureRequest->document?->name,
            'acceptedFormats' => self::UPLOAD_MIMES,
        ]);
    }

    /**
     * Envia (ou substitui) o exemplar assinado. Substituir é de propósito:
     * enquanto ninguém validou, reenviar é como se corrige um ficheiro errado.
     */
    public function upload(Request $request, string $token)
    {
        $signatureRequest = RealEstateCpcvSignatureRequest::with('process')
            ->where('token', $token)
            ->firstOrFail();

        if (! $signatureRequest->acceptsUpload() || $this->processClosed($signatureRequest)) {
            abort(404);
        }

        $request->validate([
            'file' => 'required|file|mimes:' . self::UPLOAD_MIMES . '|max:' . self::UPLOAD_MAX_KB,
        ], [
            'file.required' => 'Escolhe o ficheiro do CPCV assinado.',
            'file.mimes' => 'O CPCV tem de ser um PDF ou uma fotografia (JPG ou PNG).',
            'file.max' => 'O ficheiro não pode exceder 16MB.',
        ]);

        $process = $signatureRequest->process;
        $file = $request->file('file');

        // Escrito antes da transacção (o disco não faz rollback) e apagado se
        // a gravação falhar — o mesmo padrão do contrato de angariação.
        $path = DocumentStorageService::storePersonalFile(
            $file,
            'real-estate-processes/' . $process->id . '/cpcv'
        );

        try {
            $old = DB::transaction(function () use ($file, $path, $process, $signatureRequest) {
                // Só real_estate_process_id, NUNCA house_id: com house_id este
                // ficheiro entrava no ramo dos documentos do imóvel e ficava
                // legível por qualquer agente imobiliário (H1 do #298).
                $document = Document::create([
                    'name' => $file->getClientOriginalName(),
                    'path' => $path,
                    'size' => $file->getSize(),
                    'url' => '',
                    'is_public' => false,
                    'is_sensitive' => true,
                    'document_type' => 'cpcv_received',
                    'real_estate_process_id' => $process->id,
                    'created_by' => null, // foi quem assinou, que não é utilizador
                ]);

                $old = $signatureRequest->document;

                $signatureRequest->update([
                    'document_id' => $document->id,
                    'uploaded_at' => now(),
                    'uploaded_ip' => request()->ip(),
                    'uploaded_user_agent' => substr((string) request()->userAgent(), 0, 255),
                ]);

                return $old;
            });
        } catch (\Throwable $e) {
            DocumentStorageService::deleteFile($path);
            throw $e;
        }

        if ($old) {
            DocumentStorageService::deleteDocument($old);
        }

        return redirect()->route('public.real-estate-cpcv.show', ['token' => $token]);
    }

    /**
     * O processo já fechou? Um pedido sem processo também conta como fechado —
     * não há a que anexar o ficheiro.
     */
    private function processClosed(RealEstateCpcvSignatureRequest $signatureRequest): bool
    {
        $process = $signatureRequest->process;

        return ! $process || $process->isCompleted();
    }
}

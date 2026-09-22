<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\RealEstateListingContractRequest;
use App\Models\RealEstateProcess;
use App\Services\DocumentStorageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A página pública onde o proprietário revê as condições do contrato de
 * angariação e nos envia o exemplar assinado — o irmão do
 * [[RealEstateRgpdConsentController]], e pelas mesmas razões: o proprietário
 * não tem conta na plataforma, e o token de 64 caracteres é o que prova que o
 * link lhe chegou.
 *
 * **Só de leitura sobre as condições.** O consultor é quem regista tipo,
 * comissão e datas; aqui elas mostram-se para o proprietário saber o que está
 * a confirmar, e o único campo que ele preenche é o ficheiro. Deixá-lo editar
 * as condições faria desta página um sítio onde o contrato se negoceia, que é
 * exactamente o que ele não é.
 *
 * **O ficheiro que entra aqui NÃO é o contrato do processo.** Fica preso ao
 * pedido até o consultor o validar — ver [[RealEstateListingContractRequest]].
 */
class RealEstateListingContractController extends Controller
{
    /** Os formatos que um proprietário consegue mesmo produzir: PDF ou foto. */
    public const UPLOAD_MIMES = 'pdf,jpg,jpeg,png';

    public const UPLOAD_MAX_KB = 16384;

    public function show(string $token): Response
    {
        $contractRequest = RealEstateListingContractRequest::with(['process.house', 'document'])
            ->where('token', $token)
            ->firstOrFail();

        $process = $contractRequest->process;

        // Substituído (o consultor pediu de novo) ou já validado: o link está
        // na caixa errada ou o assunto está fechado. Em ambos os casos não se
        // mostram dados do proprietário nem do imóvel — lê-se como expirado.
        $state = match (true) {
            ! $contractRequest->isOpen() => 'expired',
            $contractRequest->document_id !== null => 'received',
            default => 'pending',
        };

        $house = $process?->resolvedHouse();

        return Inertia::render('Public/RealEstateListingContract', [
            'state' => $state,
            'token' => $contractRequest->token,
            'clientName' => $state === 'expired' ? null : $process?->owner_name,
            'propertyLabel' => $state === 'expired' ? null : $house?->location,
            'propertyCity' => $state === 'expired' ? null : $house?->city,
            // As condições que o consultor registou. Só de leitura.
            'terms' => $state === 'expired' ? null : [
                'type' => $process?->listing_contract_type,
                'commissionPct' => $process?->listing_commission_pct,
                'startsAt' => $process?->listing_contract_starts_at?->toIso8601String(),
                'endsAt' => $process?->listing_contract_ends_at?->toIso8601String(),
            ],
            'uploadedAt' => $contractRequest->uploaded_at?->toIso8601String(),
            'uploadedName' => $contractRequest->document?->name,
            'acceptedFormats' => self::UPLOAD_MIMES,
        ]);
    }

    /**
     * O proprietário envia (ou substitui) o ficheiro. Substituir é de propósito:
     * enquanto ninguém validou, reenviar é como ele corrige um PDF errado sem
     * ter de nos telefonar.
     */
    public function upload(Request $request, string $token)
    {
        $contractRequest = RealEstateListingContractRequest::with('process')
            ->where('token', $token)
            ->firstOrFail();

        if (! $contractRequest->acceptsUpload()) {
            abort(404);
        }

        $request->validate([
            'file' => 'required|file|mimes:' . self::UPLOAD_MIMES . '|max:' . self::UPLOAD_MAX_KB,
        ], [
            'file.required' => 'Escolhe o ficheiro do contrato assinado.',
            'file.mimes' => 'O contrato tem de ser um PDF ou uma fotografia (JPG ou PNG).',
            'file.max' => 'O ficheiro não pode exceder 16MB.',
        ]);

        $process = $contractRequest->process;
        $file = $request->file('file');

        // Escrito antes da transacção (o disco não faz rollback) e apagado se a
        // gravação falhar — o mesmo padrão do upload pelo consultor.
        $path = DocumentStorageService::storePersonalFile(
            $file,
            'real-estate-processes/' . $process->id . '/contract'
        );

        try {
            $old = DB::transaction(function () use ($file, $path, $process, $contractRequest) {
                // Só real_estate_process_id, NUNCA house_id: com house_id este
                // ficheiro entraria no ramo dos documentos do imóvel e ficaria
                // legível por qualquer agente imobiliário (H1 do #298).
                $document = Document::create([
                    'name' => $file->getClientOriginalName(),
                    'path' => $path,
                    'size' => $file->getSize(),
                    'url' => '',
                    'is_public' => false,
                    'is_sensitive' => true,
                    'document_type' => 'listing_contract_received',
                    'real_estate_process_id' => $process->id,
                    'created_by' => null, // foi o proprietário, que não é utilizador
                ]);

                $old = $contractRequest->document;

                $contractRequest->update([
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

        // O anterior sai depois de o novo estar gravado: um envio substitui o
        // outro, e não se acumulam PDFs do proprietário no disco privado.
        if ($old) {
            DocumentStorageService::deleteDocument($old);
        }

        return redirect()->route('public.real-estate-listing-contract.show', ['token' => $token]);
    }
}

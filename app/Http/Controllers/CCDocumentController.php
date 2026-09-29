<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\Proposal;
use App\Models\AccountHolder;
use App\Models\Policyholder;
use App\Models\InsuredPerson;
use App\Services\DocumentStorageService;
use App\Services\MockModeService;
use App\Enums\IdentityDocumentTypeEnum;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class CCDocumentController extends Controller
{
    /**
     * Upload identity document during proposal creation (session-based)
     */
    public function uploadDuringCreation(Request $request)
    {
        $validated = $request->validate([
            'file' => [
                'required',
                'file',
                'mimes:pdf,jpg,jpeg,png',
                'max:16384', // 16MB max
            ],
            'titular_type' => 'required|in:account_holder,policyholder,insured_person',
            'titular_index' => 'required|integer|min:0',
            'document_type' => 'required|in:' . implode(',', IdentityDocumentTypeEnum::values()),
            'side' => 'nullable|in:front,back,single',
        ], [
            'file.required' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'file.file' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'file.mimes' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'file.max' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'titular_type.required' => 'Tipo de titular é obrigatório.',
            'titular_type.in' => 'Tipo de titular inválido.',
            'titular_index.required' => 'Índice do titular é obrigatório.',
            'titular_index.integer' => 'Índice do titular deve ser um número.',
            'titular_index.min' => 'Índice do titular inválido.',
            'document_type.required' => 'Tipo de documento é obrigatório.',
            'document_type.in' => 'Tipo de documento inválido.',
            'side.in' => 'Lado do documento deve ser "frente", "verso" ou "single".',
        ]);

        // Validate side based on document type
        $docType = IdentityDocumentTypeEnum::from($validated['document_type']);
        if ($docType->requiresTwoSides()) {
            if (empty($validated['side']) || !in_array($validated['side'], ['front', 'back'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Este tipo de documento requer especificar "frente" ou "verso".'
                ], 422);
            }
        } else {
            // For single-side documents, default to 'single' if not provided
            $validated['side'] = $validated['side'] ?? 'single';
        }

        try {
            $proposal = session()->get('proposal');
            if (!$proposal) {
                // If Inertia request, return redirect with error
                if ($request->header('X-Inertia')) {
                    return redirect()->back()->withErrors([
                        'file' => 'Sessão de proposta não encontrada. Por favor, recarregue a página.'
                    ]);
                }
                return response()->json([
                    'success' => false,
                    'message' => 'No proposal session found'
                ], 400);
            }

            // Get titular data from session
            $titularData = $this->getTitularFromSession($validated['titular_type'], $validated['titular_index'], $proposal);
            
            if (!$titularData) {
                // If Inertia request, return redirect with error
                if ($request->header('X-Inertia')) {
                    return redirect()->back()->withErrors([
                        'file' => 'Titular não encontrado na sessão. Por favor, recarregue a página.'
                    ]);
                }
                return response()->json([
                    'success' => false,
                    'message' => 'Titular not found in session'
                ], 400);
            }

            $file = $request->file('file');
            $user = Auth::user();
            $user_role = $user->getRoleNames()->first();
            
            // For Trainee users in mock mode, don't store the file - just store metadata
            if ($user_role == 'Trainee' && MockModeService::isMockModeEnabled()) {
                // Don't store the file, just store metadata in session
                $tempPath = null; // No file storage for trainees
            } else {
                // Store file temporarily in session for real users
                $tempPath = $file->store('temp/identity-documents', 'local');
            }
            
            // Store metadata in session
            if (!isset($proposal['cc_documents'])) {
                $proposal['cc_documents'] = [];
            }

            $key = "{$validated['titular_type']}_{$validated['titular_index']}_{$validated['document_type']}_{$validated['side']}";
            $proposal['cc_documents'][$key] = [
                'temp_path' => $tempPath, // null for trainees
                'original_name' => $file->getClientOriginalName(),
                'size' => $file->getSize(),
                'mime_type' => $file->getMimeType(),
                'titular_type' => $validated['titular_type'],
                'titular_index' => $validated['titular_index'],
                'document_type' => $validated['document_type'],
                'side' => $validated['side'],
                'is_mock' => ($user_role == 'Trainee' && MockModeService::isMockModeEnabled()),
            ];

            session()->put('proposal', $proposal);

            // If Inertia request, return redirect back (preserves state)
            if ($request->header('X-Inertia')) {
                return redirect()->back();
            }

            // Otherwise return JSON (for API calls)
            return response()->json([
                'success' => true,
                'message' => 'Documento de identidade carregado com sucesso',
                'key' => $key,
                'file' => [
                    'name' => $file->getClientOriginalName(),
                    'size' => $file->getSize(),
                ]
            ]);

        } catch (\Exception $e) {
            Log::error('Identity document upload error: ' . $e->getMessage());
            
            // If Inertia request, return redirect with error
            if ($request->header('X-Inertia')) {
                return redirect()->back()->withErrors([
                    'file' => 'Erro ao carregar documento: ' . $e->getMessage()
                ]);
            }
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to upload CC document: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete identity document during proposal creation (session-based)
     */
    public function deleteDuringCreation(Request $request)
    {
        $validated = $request->validate([
            'titular_type' => 'required|in:account_holder,policyholder,insured_person',
            'titular_index' => 'required|integer|min:0',
            'document_type' => 'required|in:' . implode(',', IdentityDocumentTypeEnum::values()),
            'side' => 'required|in:front,back,single',
        ], [
            'titular_type.required' => 'Tipo de titular é obrigatório.',
            'titular_type.in' => 'Tipo de titular inválido.',
            'titular_index.required' => 'Índice do titular é obrigatório.',
            'titular_index.integer' => 'Índice do titular deve ser um número.',
            'titular_index.min' => 'Índice do titular inválido.',
            'document_type.required' => 'Tipo de documento é obrigatório.',
            'document_type.in' => 'Tipo de documento inválido.',
            'side.required' => 'Lado do documento é obrigatório.',
            'side.in' => 'Lado do documento deve ser "frente", "verso" ou "single".',
        ]);

        try {
            $proposal = session()->get('proposal');
            if (!$proposal) {
                if ($request->header('X-Inertia')) {
                    return redirect()->back()->withErrors([
                        'file' => 'Sessão de proposta não encontrada.'
                    ]);
                }
                return response()->json([
                    'success' => false,
                    'message' => 'No proposal session found'
                ], 400);
            }

            $key = "{$validated['titular_type']}_{$validated['titular_index']}_{$validated['document_type']}_{$validated['side']}";

            // Idempotent: if the document is already not in the session, treat as success.
            // Why: the Laravel session lock serializes concurrent requests, so a double-click
            // on "Substituir ficheiro" would otherwise make the second request fail after the
            // first already removed the entry. Delete should be a no-op when already absent.
            if (!isset($proposal['cc_documents']) || !isset($proposal['cc_documents'][$key])) {
                if ($request->header('X-Inertia')) {
                    return redirect()->back();
                }
                return response()->json([
                    'success' => true,
                    'message' => 'CC document already removed'
                ]);
            }

            // Delete temp file
            $ccData = $proposal['cc_documents'][$key];
            if (isset($ccData['temp_path'])) {
                Storage::disk('local')->delete($ccData['temp_path']);
            }

            // Remove from session
            unset($proposal['cc_documents'][$key]);
            session()->put('proposal', $proposal);

            if ($request->header('X-Inertia')) {
                return redirect()->back();
            }

            return response()->json([
                'success' => true,
                'message' => 'CC document deleted successfully'
            ]);

        } catch (\Exception $e) {
            Log::error('CC document deletion error: ' . $e->getMessage());
            
            if ($request->header('X-Inertia')) {
                return redirect()->back()->withErrors([
                    'file' => 'Erro ao eliminar documento: ' . $e->getMessage()
                ]);
            }
            
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete CC document: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * LF-249 — "Documento Importante" na emissão (session-based, single slot).
     *
     * Secção exclusiva na emissão de todos os produtos: um campo dedicado para
     * anexar UM documento importante ao processo. É um único slot — carregar de
     * novo substitui o anterior. Fica em sessão durante o wizard e é persistido
     * como Document (document_type='important') na submissão da proposta.
     */
    public function uploadImportantDuringCreation(Request $request)
    {
        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:16384'],
        ], [
            'file.required' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'file.file' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'file.mimes' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'file.max' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
        ]);

        try {
            $proposal = session()->get('proposal');
            if (!$proposal) {
                if ($request->header('X-Inertia')) {
                    return redirect()->back()->withErrors(['file' => 'Sessão de proposta não encontrada. Por favor, recarregue a página.']);
                }
                return response()->json(['success' => false, 'message' => 'No proposal session found'], 400);
            }

            $file = $request->file('file');
            $user = Auth::user();
            $isTrainee = $user->getRoleNames()->first() == 'Trainee' && MockModeService::isMockModeEnabled();

            // Single slot: replacing drops the previous temp file first.
            if (!empty($proposal['important_document']['temp_path'])) {
                Storage::disk('local')->delete($proposal['important_document']['temp_path']);
            }

            $tempPath = $isTrainee ? null : $file->store('temp/important-documents', 'local');

            $proposal['important_document'] = [
                'temp_path' => $tempPath,
                'original_name' => $file->getClientOriginalName(),
                'size' => $file->getSize(),
                'mime_type' => $file->getMimeType(),
                'is_mock' => $isTrainee,
            ];
            session()->put('proposal', $proposal);

            if ($request->header('X-Inertia')) {
                return redirect()->back();
            }
            return response()->json([
                'success' => true,
                'message' => 'Documento importante carregado com sucesso',
                'file' => ['name' => $file->getClientOriginalName(), 'size' => $file->getSize()],
            ]);
        } catch (\Exception $e) {
            Log::error('Important document upload error: ' . $e->getMessage());
            if ($request->header('X-Inertia')) {
                return redirect()->back()->withErrors(['file' => 'Erro ao carregar documento: ' . $e->getMessage()]);
            }
            return response()->json(['success' => false, 'message' => 'Failed to upload important document: ' . $e->getMessage()], 500);
        }
    }

    /**
     * LF-249 — remover o "Documento Importante" da sessão (idempotente).
     */
    public function deleteImportantDuringCreation(Request $request)
    {
        try {
            $proposal = session()->get('proposal');
            if (!$proposal) {
                if ($request->header('X-Inertia')) {
                    return redirect()->back()->withErrors(['file' => 'Sessão de proposta não encontrada.']);
                }
                return response()->json(['success' => false, 'message' => 'No proposal session found'], 400);
            }

            if (!empty($proposal['important_document']['temp_path'])) {
                Storage::disk('local')->delete($proposal['important_document']['temp_path']);
            }
            unset($proposal['important_document']);
            session()->put('proposal', $proposal);

            if ($request->header('X-Inertia')) {
                return redirect()->back();
            }
            return response()->json(['success' => true, 'message' => 'Documento importante removido']);
        } catch (\Exception $e) {
            Log::error('Important document deletion error: ' . $e->getMessage());
            if ($request->header('X-Inertia')) {
                return redirect()->back()->withErrors(['file' => 'Erro ao eliminar documento: ' . $e->getMessage()]);
            }
            return response()->json(['success' => false, 'message' => 'Failed to delete important document: ' . $e->getMessage()], 500);
        }
    }

    /**
     * LF-249 — persistir o "Documento Importante" da sessão como Document do
     * processo (document_type='important'). Chamado na submissão de qualquer
     * produto (funding/insurance). Best-effort: nunca faz falhar a emissão.
     */
    public static function persistImportantDocumentFromSession(Proposal $proposal, array $proposalSession): void
    {
        if (MockModeService::isMockModeEnabled()) {
            return;
        }
        $data = $proposalSession['important_document'] ?? null;
        if (!$data || empty($data['temp_path'])) {
            return;
        }
        if (!Storage::disk('local')->exists($data['temp_path'])) {
            return;
        }

        try {
            // Guardado CIFRADO no disco PRIVADO (como os restantes documentos do
            // processo) — nunca no disco público, para não ficar acessível por URL
            // sem autenticação. É servido via documents.view/documents.download
            // (ramo do disco privado, que desencripta), com controlo de acesso.
            $tempFullPath = Storage::disk('local')->path($data['temp_path']);
            $contents = file_get_contents($tempFullPath);
            $ext = strtolower(pathinfo($data['original_name'] ?? 'documento', PATHINFO_EXTENSION)) ?: 'dat';
            $path = "proposals/{$proposal->id}/important/" . now()->format('YmdHis') . '_' . \Illuminate\Support\Str::random(8) . '.' . $ext;

            // Mesma razão do upload público (LF-100146): o disco 'private' tem
            // 'throw' => false, por isso uma escrita falhada devolve false em vez
            // de lançar e o catch abaixo nunca dispararia — ficava um "Documento
            // Importante" listado no processo sem bytes nenhuns por trás.
            if (Storage::disk('private')->put($path, \Illuminate\Support\Facades\Crypt::encrypt($contents)) === false) {
                throw new \RuntimeException("Failed to write important document to the private disk at {$path}");
            }
            if (!@chmod(Storage::disk('private')->path($path), 0600)) {
                Log::warning('Stored important document but could not restrict its permissions to 0600', [
                    'proposal_id' => $proposal->id,
                    'path'        => $path,
                ]);
            }

            Document::create([
                'name' => $data['original_name'] ?? 'Documento Importante',
                'path' => $path,
                'size' => $data['size'] ?? strlen($contents),
                'url' => null, // documento privado — sem URL pública
                'proposal_id' => $proposal->id,
                'created_by' => Auth::id(),
                // Marca-o como o documento importante do processo — secção
                // exclusiva pedida na emissão (LF-249).
                'document_type' => 'important',
                'encrypted' => true,
            ]);

            Storage::disk('local')->delete($data['temp_path']);
        } catch (\Throwable $e) {
            Log::error('Failed to persist important document: ' . $e->getMessage());
        }
    }

    /**
     * Upload identity document for existing proposal
     */
    public function uploadForExistingProposal(Request $request, $proposalId)
    {
        $validated = $request->validate([
            'file' => [
                'required',
                'file',
                'mimes:pdf,jpg,jpeg,png',
                'max:16384', // 16MB max
            ],
            'titular_type' => 'required|in:account_holder,policyholder,insured_person',
            'titular_id' => 'required|integer|min:1',
            'document_type' => 'required|in:' . implode(',', IdentityDocumentTypeEnum::values()),
            'side' => 'nullable|in:front,back,single',
        ], [
            'file.required' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'file.file' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'file.mimes' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'file.max' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'titular_type.required' => 'Tipo de titular é obrigatório.',
            'titular_type.in' => 'Tipo de titular inválido.',
            'titular_id.required' => 'ID do titular é obrigatório.',
            'titular_id.integer' => 'ID do titular deve ser um número.',
            'titular_id.min' => 'ID do titular inválido.',
            'document_type.required' => 'Tipo de documento é obrigatório.',
            'document_type.in' => 'Tipo de documento inválido.',
            'side.in' => 'Lado do documento deve ser "frente", "verso" ou "single".',
        ]);

        // Validate side based on document type
        $docType = IdentityDocumentTypeEnum::from($validated['document_type']);
        if ($docType->requiresTwoSides()) {
            if (empty($validated['side']) || !in_array($validated['side'], ['front', 'back'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Este tipo de documento requer especificar "frente" ou "verso".'
                ], 422);
            }
        } else {
            // For single-side documents, default to 'single' if not provided
            $validated['side'] = $validated['side'] ?? 'single';
        }

        try {
            $proposal = Proposal::findOrFail($proposalId);

            // Check access
            $this->checkProposalAccess($proposal);
            $this->checkCreditDocumentsAccess($proposal);

            // Get titular
            $titular = $this->getTitularFromDatabase($validated['titular_type'], $validated['titular_id'], $proposal);
            
            if (!$titular) {
                return response()->json([
                    'success' => false,
                    'message' => 'Titular not found'
                ], 404);
            }

            // Check if document already exists
            $existingDocument = DocumentStorageService::getExistingIdentityDocument(
                $proposal,
                $titular,
                $validated['titular_type'],
                $validated['document_type'],
                $validated['side']
            );

            $file = $request->file('file');

            // LF-100200: o mesmo bloqueio e a mesma releitura da etapa que o
            // uploadDocument — um CC carregado num processo já expurgado por
            // retirada de consentimento não teria expurgo nenhum à frente.
            [$document, $message] = \Illuminate\Support\Facades\DB::transaction(function () use ($proposal, $existingDocument, $file, $titular, $validated) {
                if (Proposal::whereKey($proposal->id)->lockForUpdate()->value('stage') === 'Recusado RGPD') {
                    abort(403, 'O titular retirou o consentimento RGPD: este processo já não aceita dados novos do cliente.', ['X-Refusal-Reason' => '1']);
                }

                if ($existingDocument) {
                    // Replace existing document
                    return [DocumentStorageService::replaceIdentityDocument($existingDocument, $file), 'Documento de identidade substituído com sucesso'];
                }

                // Create new document
                return [DocumentStorageService::storeIdentityDocument(
                    $file,
                    $proposal,
                    $titular,
                    $validated['titular_type'],
                    $validated['document_type'],
                    $validated['side']
                ), 'Documento de identidade carregado com sucesso'];
            });

            // Return Inertia-compatible response with document data
            if ($request->header('X-Inertia')) {
                // Redirect back and let frontend reload the page data
                // The document is already saved to database, so reload will show it
                return redirect()->back()->with([
                    'success' => $message,
                    'document' => [
                        'id' => $document->id,
                        'name' => $document->name,
                        'side' => $document->document_side ?? $document->cc_side,
                        'size' => $document->size,
                        'view_url' => route('documents.cc.view', $document->id),
                        'download_url' => route('documents.cc.download', $document->id),
                    ]
                ]);
            }
            
            return response()->json([
                'success' => true,
                'message' => $message,
                'document' => [
                    'id' => $document->id,
                    'name' => $document->name,
                    'side' => $document->document_side ?? $document->cc_side,
                    'size' => $document->size,
                ]
            ]);

        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            // Deixa passar 403/404 genuínos (ex.: checkCreditDocumentsAccess) em
            // vez de os mascarar como 500 (e evita ruído no GlitchTip). Mesmo
            // padrão do DocumentsController::view.
            throw $e;
        } catch (\Exception $e) {
            Log::error('Identity document upload error: ' . $e->getMessage());

            // Return Inertia-compatible response
            if ($request->header('X-Inertia')) {
                return redirect()->back()->withErrors([
                    'file' => 'Erro ao carregar documento: ' . $e->getMessage()
                ]);
            }

            return response()->json([
                'success' => false,
                'message' => 'Falha ao carregar documento de identidade: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete identity document
     */
    public function delete(Request $request, $documentId)
    {
        try {
            $document = Document::findOrFail($documentId);

            // Check access
            $this->checkProposalAccess($document->proposal);
            $this->checkCreditDocumentsAccess($document->proposal);

            // Only allow deletion of identity documents (cc or other identity types)
            $isIdentityDoc = ($document->document_type === 'cc' || 
                            ($document->identity_document_type && in_array($document->identity_document_type, IdentityDocumentTypeEnum::values())));
            if (!$isIdentityDoc || !$document->is_sensitive) {
                if ($request->header('X-Inertia')) {
                    return redirect()->back()->withErrors([
                        'file' => 'Este endpoint é apenas para documentos de identidade'
                    ]);
                }
                return response()->json([
                    'success' => false,
                    'message' => 'Este endpoint é apenas para documentos de identidade'
                ], 400);
            }

            DocumentStorageService::deleteDocument($document);

            // If this is an Inertia request, redirect back to reload the page
            if ($request->header('X-Inertia')) {
                return redirect()->back();
            }

            // Otherwise return JSON (for API calls)
            return response()->json([
                'success' => true,
                'message' => 'Documento de identidade eliminado com sucesso'
            ]);

        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            // Um 403/404 dos guards de acesso é uma decisão, não uma avaria:
            // mascará-lo como 500 escondia a recusa de quem a devia ver (e do
            // GlitchTip). Mesmo padrão de uploadForExistingProposal().
            throw $e;
        } catch (\Exception $e) {
            Log::error('Identity document deletion error: ' . $e->getMessage());

            if ($request->header('X-Inertia')) {
                return redirect()->back()->withErrors([
                    'file' => 'Erro ao eliminar documento: ' . $e->getMessage()
                ]);
            }
            
            return response()->json([
                'success' => false,
                'message' => 'Falha ao eliminar documento de identidade: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get titular from session data
     */
    private function getTitularFromSession(string $titularType, int $index, array $proposal): ?array
    {
        $steps = $proposal['steps'] ?? [];

        switch ($titularType) {
            case 'account_holder':
                if ($index === 0) {
                    return $steps['proposal.first-holder'] ?? null;
                } else {
                    return $steps['proposal.second-holder'] ?? null;
                }
            
            case 'policyholder':
                // Check if policyholder is first insured
                $isPolicyholderFirstInsured = $steps['proposal.policyholder-question']['is_first_insured'] ?? false;
                if ($isPolicyholderFirstInsured) {
                    // Policyholder is the first insured person
                    return $steps['proposal.first-insured-person'] ?? null;
                } else {
                    // Policyholder is separate
                    return $steps['proposal.policyholder'] ?? null;
                }
            
            case 'insured_person':
                // Check if policyholder is first insured (if so, skip first-insured-person)
                $isPolicyholderFirstInsured = $steps['proposal.policyholder-question']['is_first_insured'] ?? false;
                
                $keys = array_filter(array_keys($steps), function($key) use ($isPolicyholderFirstInsured) {
                    if (strpos($key, 'insured-person') === false) {
                        return false;
                    }
                    // If policyholder is first insured, skip first-insured-person
                    if ($isPolicyholderFirstInsured && $key === 'proposal.first-insured-person') {
                        return false;
                    }
                    return true;
                });
                
                $sortedKeys = array_values($keys);
                
                // When policyholder is first insured, frontend assigns insured persons starting at index 1
                // but our filtered array starts at index 0, so we need to adjust
                $adjustedIndex = $isPolicyholderFirstInsured ? $index - 1 : $index;
                
                $selectedKey = $sortedKeys[$adjustedIndex] ?? '';
                return $steps[$selectedKey] ?? null;
        }

        return null;
    }

    /**
     * Get titular from database
     */
    private function getTitularFromDatabase(string $titularType, int $titularId, Proposal $proposal)
    {
        switch ($titularType) {
            case 'account_holder':
                return AccountHolder::where('id', $titularId)
                    ->whereHas('fundingProposal', function($q) use ($proposal) {
                        $q->where('proposal_id', $proposal->id);
                    })
                    ->first();
            
            case 'policyholder':
                return Policyholder::where('id', $titularId)
                    ->whereHas('insuranceProposal', function($q) use ($proposal) {
                        $q->where('proposal_id', $proposal->id);
                    })
                    ->first();
            
            case 'insured_person':
                return InsuredPerson::where('id', $titularId)
                    ->whereHas('insuranceProposal', function($q) use ($proposal) {
                        $q->where('proposal_id', $proposal->id);
                    })
                    ->first();
        }

        return null;
    }

    /**
     * View identity document (inline)
     */
    public function view($documentId)
    {
        try {
            // Check if this is a mock document ID
            if (str_starts_with($documentId, 'mock_cc_')) {
                // Verify user is a Trainee in mock mode
                $user = Auth::user();
                if (!MockModeService::isMockModeEnabled() || $user->getRoleNames()->first() != 'Trainee') {
                    abort(404, 'Document not found');
                }

                // Generate placeholder PDF
                $pdfContent = $this->generatePlaceholderPDF($documentId);
                $fileName = 'Cartão de Cidadão (Modo de Treino).pdf';

                return response()->stream(function() use ($pdfContent) {
                    echo $pdfContent;
                }, 200, [
                    'Content-Type' => 'application/pdf',
                    'Content-Length' => strlen($pdfContent),
                    'Content-Disposition' => 'inline; filename="' . addslashes($fileName) . '"',
                    'X-Content-Type-Options' => 'nosniff',
                    'Cache-Control' => 'private, no-cache, no-store, must-revalidate',
                ]);
            }

            $document = Document::findOrFail($documentId);

            // Check access
            $this->checkProposalAccess($document->proposal);
            $this->checkCreditDocumentsAccess($document->proposal);

            // Only allow viewing identity documents
            $isIdentityDoc = ($document->document_type === 'cc' ||
                            ($document->identity_document_type && in_array($document->identity_document_type, IdentityDocumentTypeEnum::values())));
            if (!$isIdentityDoc || !$document->is_sensitive) {
                abort(404, 'Document not found');
            }

            $fileData = DocumentStorageService::getFileStream($document);

            // Return binary response for proper file display (PDFs and images)
            // Use stream() for inline viewing to properly handle binary data
            return response()->stream(function() use ($fileData) {
                // Output binary data directly
                echo $fileData['contents'];
            }, 200, [
                'Content-Type' => $fileData['mime_type'],
                'Content-Length' => strlen($fileData['contents']),
                'Content-Disposition' => 'inline; filename="' . addslashes($document->name) . '"',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-cache, no-store, must-revalidate',
            ]);

        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            // Um 403/404 dos guards de acesso é uma decisão, não uma avaria:
            // mascará-lo escondia a recusa. Mesmo padrão do upload/delete.
            throw $e;
        } catch (\Exception $e) {
            Log::error('Identity document view error: ' . $e->getMessage());
            abort(404, 'Document not found');
        }
    }

    /**
     * Download identity document
     */
    public function download($documentId)
    {
        try {
            // Check if this is a mock document ID
            if (str_starts_with($documentId, 'mock_cc_')) {
                // Verify user is a Trainee in mock mode
                $user = Auth::user();
                if (!MockModeService::isMockModeEnabled() || $user->getRoleNames()->first() != 'Trainee') {
                    abort(404, 'Document not found');
                }

                // Generate placeholder PDF
                $pdfContent = $this->generatePlaceholderPDF($documentId);
                $fileName = 'Cartão de Cidadão (Modo de Treino).pdf';

                return response()->streamDownload(function() use ($pdfContent) {
                    echo $pdfContent;
                }, $fileName, [
                    'Content-Type' => 'application/pdf',
                    'Content-Length' => strlen($pdfContent),
                    'X-Content-Type-Options' => 'nosniff',
                    'Cache-Control' => 'private, no-cache, no-store, must-revalidate',
                ]);
            }

            $document = Document::findOrFail($documentId);

            // Check access
            $this->checkProposalAccess($document->proposal);
            $this->checkCreditDocumentsAccess($document->proposal);

            // Only allow downloading identity documents
            $isIdentityDoc = ($document->document_type === 'cc' || 
                            ($document->identity_document_type && in_array($document->identity_document_type, IdentityDocumentTypeEnum::values())));
            if (!$isIdentityDoc || !$document->is_sensitive) {
                abort(404, 'Document not found');
            }

            $fileData = DocumentStorageService::getFileStream($document);
            
            // Return binary response for proper file download (PDFs and images)
            // Use streamDownload for proper binary handling
            return response()->streamDownload(function() use ($fileData) {
                // Output binary data directly
                echo $fileData['contents'];
            }, $document->name, [
                'Content-Type' => $fileData['mime_type'],
                'Content-Length' => strlen($fileData['contents']),
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-cache, no-store, must-revalidate',
            ]);

        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            // Um 403/404 dos guards de acesso é uma decisão, não uma avaria:
            // mascará-lo escondia a recusa. Mesmo padrão do upload/delete.
            throw $e;
        } catch (\Exception $e) {
            Log::error('Identity document download error: ' . $e->getMessage());
            abort(404, 'Document not found');
        }
    }

    /**
     * Generate a placeholder PDF for mock documents
     */
    private function generatePlaceholderPDF(string $documentId): string
    {
        // Create a minimal valid PDF with placeholder text
        // Using a simple, reliable PDF structure
        $pdf = "%PDF-1.4\n";
        
        // Catalog object
        $catalogObj = "1 0 obj\n<<\n/Type /Catalog\n/Pages 2 0 R\n>>\nendobj\n";
        
        // Pages object
        $pagesObj = "2 0 obj\n<<\n/Type /Pages\n/Kids [3 0 R]\n/Count 1\n>>\nendobj\n";
        
        // Page object
        $pageObj = "3 0 obj\n<<\n/Type /Page\n/Parent 2 0 R\n/MediaBox [0 0 612 792]\n/Contents 4 0 R\n/Resources <<\n/Font <<\n/F1 5 0 R\n>>\n>>\n>>\nendobj\n";
        
        // Content stream
        $content = "BT\n/F1 24 Tf\n100 700 Td\n(CARTAO DE CIDADAO) Tj\n0 -30 Td\n/F1 16 Tf\n(Modo de Treino) Tj\n0 -40 Td\n/F1 12 Tf\n(Documento de exemplo para formacao) Tj\n0 -30 Td\n(Este e um documento simulado) Tj\n0 -30 Td\n(Nao contem dados reais) Tj\nET\n";
        $contentObj = "4 0 obj\n<<\n/Length " . strlen($content) . "\n>>\nstream\n" . $content . "endstream\nendobj\n";
        
        // Font object
        $fontObj = "5 0 obj\n<<\n/Type /Font\n/Subtype /Type1\n/BaseFont /Helvetica\n>>\nendobj\n";
        
        // Calculate offsets
        $offset1 = strlen($pdf);
        $offset2 = $offset1 + strlen($catalogObj);
        $offset3 = $offset2 + strlen($pagesObj);
        $offset4 = $offset3 + strlen($pageObj);
        $offset5 = $offset4 + strlen($contentObj);
        
        // Build PDF
        $pdf .= $catalogObj;
        $pdf .= $pagesObj;
        $pdf .= $pageObj;
        $pdf .= $contentObj;
        $pdf .= $fontObj;
        
        // Xref table
        $xrefStart = strlen($pdf);
        $pdf .= "xref\n";
        $pdf .= "0 6\n";
        $pdf .= sprintf("%010d %05d f \n", 0, 65535);
        $pdf .= sprintf("%010d %05d n \n", $offset1, 0);
        $pdf .= sprintf("%010d %05d n \n", $offset2, 0);
        $pdf .= sprintf("%010d %05d n \n", $offset3, 0);
        $pdf .= sprintf("%010d %05d n \n", $offset4, 0);
        $pdf .= sprintf("%010d %05d n \n", $offset5, 0);
        
        // Trailer
        $trailerStart = strlen($pdf);
        $pdf .= "trailer\n";
        $pdf .= "<<\n";
        $pdf .= "/Size 6\n";
        $pdf .= "/Root 1 0 R\n";
        $pdf .= ">>\n";
        $pdf .= "startxref\n";
        $pdf .= $xrefStart . "\n";
        $pdf .= "%%EOF\n";
        
        return $pdf;
    }

    /**
     * Check if user has access to the proposal.
     *
     * ESTA função é uma allow-list, não uma lista de exceções. Antes terminava
     * sem qualquer abort(): três `if`, e um cargo que não caísse em nenhum deles
     * saía por baixo — autorizado. Como checkCreditDocumentsAccess() abaixo é um
     * no-op para business_sector_id != 2, isto era, nos processos de SEGUROS, a
     * decisão de acesso completa: qualquer utilizador autenticado com um cargo
     * fora das três listas (OperationsDirector, MarketingDirector,
     * RealEstateAgent, Trainee, ...) podia carregar — e
     * APAGAR — o Cartão de Cidadão de qualquer proposta, por id, através de
     * proposals.cc-documents.upload / .delete (rotas só com `web` +
     * Authenticate, e o alvo é lido sem scope com findOrFail).
     *
     * Passa a fechar por omissão com abort(404), como
     * ProcessManagementController::checkAccess(): a um cargo sem nada que fazer
     * aqui não se confirma sequer que o recurso existe.
     *
     * LF-100123: o abort(404) do fim é a decisão, não um resto. Quem lhe mexer
     * corre tests/Feature/CcDocumentAccessMatrixTest — a matriz cobre os QUATRO
     * chamadores (upload, delete, view, download), nos dois setores, e inclui o
     * utilizador sem cargo nenhum (getRoleNames()->first() === null, que não é
     * apanhado por nenhum in_array()/=== acima). Removê-lo faz cair 39 casos.
     *
     * LF-100123 / LF-100191, decisão do André de 05/09/2026: a pergunta que o
     * default-deny deixou em aberto era se algum cargo legítimo tinha perdido
     * acesso. Resposta: sim — FinancialDirector e CreditTeamManager DEVEM ver
     * os Cartões de Cidadão, e o acesso transversal da direção financeira e da
     * equipa de crédito é intencional. Estão agora na allow-list de topo,
     * explicitamente e com o mesmo alcance do CEO. Nenhum outro cargo foi
     * alargado: OperationsDirector, MarketingDirector, AcademyDirector,
     * Trainer, NorthCoordinator, SouthCoordinator, RealEstateAgent e Trainee
     * continuam recusados, e quem quiser acrescentar um cargo acrescenta-o
     * aqui e na matriz — não por omissão.
     *
     * LF-100123, revisão adversarial de 06/09/2026: o parâmetro é ?Proposal e
     * não Proposal. Os chamadores de leitura e de apagar passam
     * $document->proposal, que é null num Document que não pertence a nenhuma
     * proposta — o CC de um candidato da Academia (candidate_id), um documento
     * de um imóvel, uma peça da biblioteca. Com o tipo não-nulável isso era um
     * TypeError, que não é uma Exception e escapava ao catch(\Exception) dos
     * chamadores: saía 500, os guards nunca corriam e o 500 distinguia «id
     * existe mas não é de proposta» de «id não existe» — exatamente o oráculo
     * de existência que o 404 do default-deny se dá ao trabalho de não dar.
     */
    private function checkProposalAccess(?Proposal $proposal): void
    {
        // Sem proposta não há nada aqui para autorizar: estas rotas servem
        // documentos de identidade DE PROPOSTAS. Mesma recusa por omissão do
        // fim da função.
        if (!$proposal) {
            abort(404);
        }

        $user = Auth::user();
        $userRole = $user->getRoleNames()->first();

        // CEO and managers can access all proposals. SuperAdmin sees everything
        // everywhere else in the app; the first default-deny version of this
        // list silently locked it out.
        //
        // FinancialDirector e CreditTeamManager entraram aqui por decisão do
        // André (05/09/2026, LF-100191): a direção financeira e a equipa de
        // crédito veem os documentos de identidade de forma transversal, em
        // qualquer setor. É o mesmo alcance que DocumentsController
        // ::userCanSeeProposal() já dá ao FinancialDirector; a GC é ali mais
        // estreita (só os processos dela) e aqui não é — a diferença é
        // deliberada e está registada no LF-100123.
        //
        // No crédito o checkCreditDocumentsAccess() corre a seguir e continua a
        // aplicar o seu próprio scope (atribuição da GC, interno/externo); esta
        // lista não o dispensa.
        if (in_array($userRole, [
            'SuperAdmin',
            'CEO',
            'CreditManager',
            'AdministrativeCoordinator',
            'FinancialDirector',
            'CreditTeamManager',
        ])) {
            return;
        }

        // Consultant can only access their own proposals (created or assigned)
        // Use loose comparison (!=) instead of strict (!==) to handle type differences (string vs integer)
        if ($userRole === 'Consultant') {
            if ($proposal->creator_id != $user->id && $proposal->assigned_id != $user->id) {
                abort(403, 'You can only access your own proposals');
            }

            return;
        }

        // Team roles can access their team's proposals
        if (in_array($userRole, ['TeamDirector', 'JuniorDistrictDirector', 'Coordinator', 'NationalCoordinator'])) {
            $teamMemberIds = $user->getTeamMembers()->pluck('id')->toArray();
            $teamMemberIds[] = $user->id;

            if (!in_array($proposal->creator_id, $teamMemberIds) && !in_array($proposal->assigned_id, $teamMemberIds)) {
                abort(403, 'You can only access proposals from your team');
            }

            return;
        }

        // Default-deny: nenhum cargo não listado acima tem que ver, carregar ou
        // apagar documentos de identidade de clientes.
        abort(404);
    }

    /**
     * For credit proposals (business_sector_id = 2), block CC document access for
     * external users (rede comercial). Only CEO/CreditManager/FinancialDirector
     * or internal users (is_interno) may view/manage client identity documents.
     * No-op for non-credit proposals to preserve insurance-side behavior.
     *
     * LF-100191: o ramo da CreditTeamManager fica como está. Atribuída ao
     * processo passa pelo scope da LF-148; fora da atribuição passa pelo
     * fallback genérico is_interno — que o André confirmou em 05/09 como
     * deliberado (o que ficou por decidir ali é só o registo de auditoria).
     * Não a pusemos à frente do portão is_interno como o FinancialDirector
     * porque isso daria a uma GC marcada como EXTERNA o CC de qualquer
     * processo de crédito, e isso ninguém pediu.
     */
    private function checkCreditDocumentsAccess(?Proposal $proposal): void
    {
        // Ver checkProposalAccess(): um Document sem proposta não chega aqui
        // autorizado por omissão.
        if (!$proposal) {
            abort(404);
        }

        if ((int) $proposal->business_sector_id !== 2) {
            return;
        }

        $user = Auth::user();
        $userRole = $user->getRoleNames()->first();

        // FinancialDirector à frente do portão is_interno de propósito, pelo
        // mesmo motivo que DocumentsController::userCanSeeProposal() a põe lá:
        // is_interno entrou com ->default(false) e nunca foi preenchido para
        // trás, por isso uma direção financeira a quem a caixa nunca foi
        // ticada perderia o acesso que o André acabou de confirmar (LF-100191).
        // Este cargo é interno por definição; não depende de uma coluna que
        // ninguém manteve.
        // SuperAdmin acrescentado na revisão adversarial de 06/09/2026, pelo
        // mesmo argumento e pela mesma razão: está na allow-list de topo do
        // checkProposalAccess() («SuperAdmin sees everything everywhere else in
        // the app»), mas aqui não estava — e com is_interno por ticar, que é o
        // estado real das linhas antigas, levava abort(403) em qualquer CC de
        // um processo de crédito. A matriz não o apanhava porque o helper de
        // teste cria os utilizadores com is_interno = true, distribuição que
        // produção não tem. Coberto por
        // test_cross_sector_role_reads_a_credit_cc_with_the_production_default_of_is_interno.
        if (in_array($userRole, ['SuperAdmin', 'CEO', 'CreditManager', 'FinancialDirector'])) {
            return;
        }

        // Gestor(a) de Crédito manages her assigned processes end-to-end —
        // identity documents included (same assignment-based scoping as the GC
        // branches in ProcessManagementController, LF-148). Outside her
        // assignments she falls back to the generic internal/external rule.
        if ($userRole === 'CreditTeamManager') {
            if ((int) $proposal->credit_manager_id === (int) $user->id
                || (int) $proposal->creator_id === (int) $user->id
                || ($proposal->assigned_id && (int) $proposal->assigned_id === (int) $user->id)) {
                return;
            }
        }

        if (!$user->is_interno) {
            abort(403);
        }
    }
}


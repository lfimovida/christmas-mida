<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\Proposal;
use App\Models\AccountHolder;
use App\Models\Policyholder;
use App\Models\InsuredPerson;
use App\Services\DocumentStorageService;
use App\Services\MockModeService;
use App\Support\IdentityDocumentAccess;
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
            'titular_token' => 'nullable|string|max:128',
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

            // LF-100554 — an insurance upload names the person the page showed
            // (titular_token). If the session holds someone else in that slot
            // now (another tab changed the people), refuse instead of filing
            // the file on whoever sits there.
            if ($stale = $this->staleTitularResponse($request, $validated, $proposal)) {
                return $stale;
            }
            $titularStep = self::titularStep($validated['titular_type'], (int) $validated['titular_index'], $proposal['steps'] ?? []);

            $file = $request->file('file');
            $user = Auth::user();
            $user_role = $user->getRoleNames()->first();
            
            // For Trainee users in mock mode, don't store the file - just store metadata
            if ($user_role == 'Trainee' && MockModeService::isMockModeEnabled()) {
                // Don't store the file, just store metadata in session
                $tempPath = null; // No file storage for trainees
            } else {
                // Store file temporarily in session for real users, in this
                // session's own folder (see ownedTempPath()).
                $tempPath = $file->store(self::sessionTempDir(self::CC_TEMP_DIR), 'local');
            }
            
            // Store metadata in session
            if (!isset($proposal['cc_documents'])) {
                $proposal['cc_documents'] = [];
            }

            $key = "{$validated['titular_type']}_{$validated['titular_index']}_{$validated['document_type']}_{$validated['side']}";

            // Re-uploading the same slot replaces the file: drop the old temp
            // copy instead of leaving it orphaned on disk (LF-100554).
            $previousPath = $proposal['cc_documents'][$key]['temp_path'] ?? null;
            if ($previousPath && $previousPath !== $tempPath) {
                self::deleteOwnedTemp($previousPath, 'cc-upload-replace');
            }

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

            // LF-100554 — insurance slots move when «o tomador é a primeira
            // pessoa segura» changes: remember who the file was uploaded for,
            // so reconcileInsuranceSessionDocuments() can follow that person.
            // LF-100556 — the funding holders too, so a holder replaced by
            // someone else in the same step does not inherit the file
            // (reconcileFundingSessionDocuments()).
            if ($titularStep !== null) {
                $proposal['cc_documents'][$key] += [
                    'titular_step' => $titularStep,
                    'titular_fingerprint' => self::titularToken($titularStep, $titularData),
                    'titular_name' => $titularData['name'] ?? null,
                ];
            }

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
            'titular_token' => 'nullable|string|max:128',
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

            // LF-100561 — same rule as the upload: «Remover ficheiro» on a page
            // that still shows someone else in this slot must not remove the
            // file of the person who sits there now.
            if ($stale = $this->staleTitularResponse($request, $validated, $proposal, 'delete')) {
                return $stale;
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
                self::deleteOwnedTemp($ccData['temp_path'], 'cc-delete');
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
                self::deleteOwnedTemp($proposal['important_document']['temp_path'], 'important-replace', self::IMPORTANT_TEMP_DIR);
            }

            $tempPath = $isTrainee ? null : $file->store(self::sessionTempDir(self::IMPORTANT_TEMP_DIR), 'local');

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
                self::deleteOwnedTemp($proposal['important_document']['temp_path'], 'important-delete', self::IMPORTANT_TEMP_DIR);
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
        $tempPath = self::ownedTempPath($data['temp_path'], self::IMPORTANT_TEMP_DIR, 'important-submit');
        if ($tempPath === null || !Storage::disk('local')->exists($tempPath)) {
            return;
        }

        try {
            // Guardado CIFRADO no disco PRIVADO (como os restantes documentos do
            // processo) — nunca no disco público, para não ficar acessível por URL
            // sem autenticação. É servido via documents.view/documents.download
            // (ramo do disco privado, que desencripta), com controlo de acesso.
            $tempFullPath = Storage::disk('local')->path($tempPath);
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

            self::deleteOwnedTemp($tempPath, 'important-submit', self::IMPORTANT_TEMP_DIR);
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
            // Deixa passar 403/404 genuínos (ex.: checkProposalAccess) em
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
    /**
     * The 409 for an insurance upload/delete whose titular_token is not the
     * person now in that slot (a page left open while the people changed), or
     * null when the request may go on. Funding holder slots carry one too
     * since LF-100556.
     */
    private function staleTitularResponse(Request $request, array $validated, array $proposal, string $action = 'upload')
    {
        $steps = $proposal['steps'] ?? [];
        $titularStep = self::titularStep($validated['titular_type'], (int) $validated['titular_index'], $steps);
        if ($titularStep === null) {
            return null;
        }

        $expected = self::titularToken($titularStep, $steps[$titularStep] ?? null);
        if (hash_equals($expected, (string) ($validated['titular_token'] ?? ''))) {
            return null;
        }

        $message = 'A página está desatualizada: as pessoas da proposta mudaram. ' . ($action === 'delete'
            ? 'Recarregue a página antes de remover o documento.'
            : 'Recarregue a página e carregue o documento de novo.');
        if ($request->header('X-Inertia')) {
            return redirect()->back()->withErrors(['file' => $message]);
        }

        return response()->json(['success' => false, 'message' => $message], 409);
    }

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
            case 'insured_person':
                $step = self::insuranceTitularStep($titularType, $index, $steps);
                return $step !== null ? ($steps[$step] ?? null) : null;
        }

        return null;
    }

    /**
     * The wizard step holding the person behind a CC upload slot, in either
     * wizard: the funding holders (account_holder 0/1) or the insurance
     * people (insuranceTitularStep()). Null when that step is not filled.
     */
    public static function titularStep(string $titularType, int $index, array $steps): ?string
    {
        if ($titularType === 'account_holder') {
            $step = self::fundingTitularStep($index);
            return $step !== null && isset($steps[$step]) ? $step : null;
        }

        return self::insuranceTitularStep($titularType, $index, $steps);
    }

    /** The funding wizard step of holder $index (0 = first, 1 = second). */
    public static function fundingTitularStep(int $index): ?string
    {
        return match ($index) {
            0 => 'proposal.first-holder',
            1 => 'proposal.second-holder',
            default => null,
        };
    }

    /** titularToken() for the step's own wizard. */
    public static function titularToken(string $step, ?array $stepData): string
    {
        return in_array($step, ['proposal.first-holder', 'proposal.second-holder'], true)
            ? self::fundingTitularToken($step, $stepData)
            : self::insuranceTitularToken($step, $stepData);
    }

    /**
     * LF-100556 — the funding counterpart of insuranceTitularToken(). The
     * holder form asks for no document number or NIF, so the person is who
     * the form names: name (case and spacing ignored), birth date and email.
     * The phone is left out on purpose: correcting it is not a new person.
     */
    public static function fundingTitularToken(string $step, ?array $stepData): string
    {
        $name = preg_replace('/\s+/u', ' ', trim((string) ($stepData['name'] ?? '')));

        return hash_hmac('sha256', json_encode([
            $step,
            mb_strtolower((string) $name),
            (string) ($stepData['birth_date'] ?? ''),
            mb_strtolower(trim((string) ($stepData['email'] ?? ''))),
        ]), (string) config('app.key'));
    }

    /**
     * The insurance wizard step holding the person behind a CC upload slot,
     * numbered the way the CC upload page numbers them: the policyholder is
     * policyholder/0 (the first insured person's step when «o tomador é a
     * primeira pessoa segura»), and the insured people start at 1 in that
     * case, at 0 otherwise.
     */
    public static function insuranceTitularStep(string $titularType, int $index, array $steps): ?string
    {
        $isPolicyholderFirstInsured = (bool) ($steps['proposal.policyholder-question']['is_first_insured'] ?? false);

        if ($titularType === 'policyholder') {
            $step = $isPolicyholderFirstInsured ? 'proposal.first-insured-person' : 'proposal.policyholder';
            return isset($steps[$step]) ? $step : null;
        }

        if ($titularType !== 'insured_person') {
            return null;
        }

        $keys = array_values(array_filter(array_keys($steps), function ($key) use ($isPolicyholderFirstInsured) {
            if (strpos($key, 'insured-person') === false) {
                return false;
            }
            // If policyholder is first insured, skip first-insured-person
            return !($isPolicyholderFirstInsured && $key === 'proposal.first-insured-person');
        }));

        // When policyholder is first insured, frontend assigns insured persons starting at index 1
        // but our filtered array starts at index 0, so we need to adjust
        $adjustedIndex = $isPolicyholderFirstInsured ? $index - 1 : $index;

        return $keys[$adjustedIndex] ?? null;
    }

    /**
     * Who a step describes, for telling "the same person" from "someone else
     * filled into the same step" — and the token the CC upload page renders
     * for each titular and posts back. Keyed with the app key: the page can
     * carry it without exposing the document number or NIF behind it.
     */
    public static function insuranceTitularToken(string $step, ?array $stepData): string
    {
        return hash_hmac('sha256', json_encode([
            $step,
            (string) ($stepData['identity_document_type'] ?? 'cc'),
            (string) ($stepData['citizen_card'] ?? ''),
            (string) ($stepData['taxpayer_number'] ?? ''),
        ]), (string) config('app.key'));
    }

    public const CC_TEMP_DIR = 'temp/identity-documents';
    public const IMPORTANT_TEMP_DIR = 'temp/important-documents';
    private const TEMP_OWNER_SESSION_KEY = 'emission_temp_owner';

    /**
     * LF-100554 — temp_path comes back from the session, and the session's
     * proposal can be restored from a client-side draft (restoreDraft), so it
     * is client input. Every consumer that deletes or copies a temp file goes
     * through here: the path must sit in THIS session's own folder
     * ("{dir}/{owner}/{file}", owner = a random id kept outside 'proposal'),
     * one plain file name, no "..", no backslashes. Anything else is refused
     * and logged (ids only).
     */
    public static function ownedTempPath(mixed $path, string $dir = self::CC_TEMP_DIR, string $context = 'temp'): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        $owner = session()->get(self::TEMP_OWNER_SESSION_KEY);
        $ok = is_string($path)
            && is_string($owner) && preg_match('/^[A-Za-z0-9]{40}$/', $owner)
            && preg_match('#^' . preg_quote("{$dir}/{$owner}/", '#') . '([A-Za-z0-9_-][A-Za-z0-9._-]*)$#', $path, $m)
            && !str_contains($m[1], '..');

        if (!$ok) {
            Log::warning('LF-100554: temp file path refused', [
                'context' => $context,
                'user_id' => Auth::id(),
            ]);
            return null;
        }

        return $path;
    }

    /** Delete a session temp file, only when ownedTempPath() accepts it. */
    public static function deleteOwnedTemp(mixed $path, string $context, string $dir = self::CC_TEMP_DIR): bool
    {
        $safe = self::ownedTempPath($path, $dir, $context);
        if ($safe === null) {
            return false;
        }
        if (!Storage::disk('local')->delete($safe)) {
            Log::warning('LF-100554: temp file delete failed', [
                'context' => $context,
                'user_id' => Auth::id(),
            ]);
            return false;
        }

        return true;
    }

    /** This session's temp folder under $dir, creating its owner id once. */
    public static function sessionTempDir(string $dir): string
    {
        $owner = session()->get(self::TEMP_OWNER_SESSION_KEY);
        if (!is_string($owner) || !preg_match('/^[A-Za-z0-9]{40}$/', $owner)) {
            $owner = \Illuminate\Support\Str::random(40);
            session()->put(self::TEMP_OWNER_SESSION_KEY, $owner);
        }

        return "{$dir}/{$owner}";
    }

    /**
     * A session CC entry whose file this session really uploaded: its temp
     * file is in this session's folder, or — only while mock mode is on,
     * where trainees upload no bytes — it has none. An entry with no file
     * outside mock mode (e.g. «is_mock» planted through a draft) is not.
     */
    private static function sessionFileIsOurs(array $entry, string $context): bool
    {
        if (empty($entry['temp_path'])) {
            return MockModeService::isMockModeEnabled();
        }

        return self::ownedTempPath($entry['temp_path'], self::CC_TEMP_DIR, $context) !== null;
    }

    /**
     * LF-100554 — the funding wizard's counterpart of
     * reconcileInsuranceSessionDocuments(): an account_holder entry whose file
     * this session did not upload (foreign or forged path, old layout, no file
     * outside mock mode) is dropped, so the page shows it as missing and the
     * mandatory check counts it as missing. Nothing is deleted then: the file
     * is not ours.
     *
     * LF-100556 — and an entry uploaded for someone else than the holder the
     * step names now (the holder was replaced after the upload, the second
     * holder was removed, or the entry predates the fingerprint) is dropped
     * the same way, its temp copy deleted, and the name it was uploaded for
     * returned so the page and the submit say whose file went.
     *
     * @return array{0: array, 1: list<string>}
     */
    public static function reconcileFundingSessionDocuments(array $proposal): array
    {
        $steps = $proposal['steps'] ?? [];
        $kept = [];
        $discarded = [];
        foreach ($proposal['cc_documents'] ?? [] as $key => $entry) {
            if (is_array($entry) && ($entry['titular_type'] ?? null) !== 'account_holder') {
                $kept[$key] = $entry;
                continue;
            }
            $index = is_array($entry) ? (int) ($entry['titular_index'] ?? 0) : 0;
            $step = self::fundingTitularStep($index);
            $fileIsOurs = is_array($entry) && self::sessionFileIsOurs($entry, 'funding-reconcile');
            $samePerson = $fileIsOurs
                && $step !== null
                && isset($steps[$step])
                && ($entry['titular_step'] ?? null) === $step
                && hash_equals((string) ($entry['titular_fingerprint'] ?? ''), self::fundingTitularToken($step, $steps[$step]));
            if ($samePerson) {
                $kept[$key] = $entry;
                continue;
            }
            if ($fileIsOurs && !empty($entry['temp_path'])) {
                self::deleteOwnedTemp($entry['temp_path'], 'funding-reconcile');
            }
            // The person the file was uploaded for, when the entry says so;
            // else whoever the step names now.
            $name = is_array($entry) && is_string($entry['titular_name'] ?? null) && $entry['titular_name'] !== ''
                ? $entry['titular_name']
                : ($step !== null ? ($steps[$step]['name'] ?? null) : null);
            $name = is_string($name) && $name !== '' ? $name : 'Titular ' . ($index + 1);
            if (!in_array($name, $discarded, true)) {
                $discarded[] = $name;
            }
        }

        if (isset($proposal['cc_documents'])) {
            $proposal['cc_documents'] = $kept;
        }

        return [$proposal, $discarded];
    }

    public const IMPORTANT_DOCUMENT_DISCARDED_MESSAGE = 'O documento importante carregado foi removido porque já não pertence a esta proposta. Carregue-o de novo.';

    /**
     * LF-100554 — the «Documento Importante» counterpart of the CC reconcile:
     * a session entry whose file this session did not upload (another
     * session's, an old layout from before the deploy, a forged path, or no
     * file outside mock mode) is dropped, so the page no longer lists it and
     * the submit never skips it silently. Nothing is deleted.
     *
     * @return array{0: array, 1: bool} the proposal session, and whether it was dropped
     */
    public static function reconcileImportantDocument(array $proposal): array
    {
        if (!isset($proposal['important_document'])) {
            return [$proposal, false];
        }

        $doc = $proposal['important_document'];
        $ours = is_array($doc) && (empty($doc['temp_path'])
            ? MockModeService::isMockModeEnabled()
            : self::ownedTempPath($doc['temp_path'], self::IMPORTANT_TEMP_DIR, 'important-reconcile') !== null);
        if ($ours) {
            return [$proposal, false];
        }

        unset($proposal['important_document']);

        return [$proposal, true];
    }

    /** What the user reads when reconcileInsuranceSessionDocuments() discarded files. */
    public static function discardedIdentityDocumentsMessage(array $names): string
    {
        return 'Os documentos de identificação carregados para ' . implode(', ', $names)
            . ' foram removidos porque já não correspondem às pessoas desta proposta. Carregue-os de novo.';
    }

    /**
     * LF-100554 — make the insurance identity documents in the session match
     * the people the wizard holds NOW. A file follows the person it was
     * uploaded for to that person's current slot (the slot moves when «o
     * tomador é a primeira pessoa segura» changes). When that person is no
     * longer a titular, was replaced by someone else in the same step, or now
     * hands in another kind of document, the file is discarded: temp copy
     * deleted, the person's name returned so the page can ask for a new one.
     *
     * Entries without 'titular_step' (uploaded before this change, or from an
     * old localStorage draft) are discarded too, as is any entry whose file is
     * not in this session's temp folder. The funding wizard's account_holder
     * entries are left as they are.
     *
     * @return array{0: array, 1: list<string>} the proposal session, and the
     *         names whose documents were discarded
     */
    public static function reconcileInsuranceSessionDocuments(array $proposal): array
    {
        $documents = $proposal['cc_documents'] ?? [];
        if (empty($documents)) {
            return [$proposal, []];
        }

        $steps = $proposal['steps'] ?? [];
        $slotByStep = self::insuranceSlotByStep($steps);

        $kept = [];
        $discarded = [];
        foreach ($documents as $key => $entry) {
            if (!is_array($entry) || !in_array($entry['titular_type'] ?? null, ['policyholder', 'insured_person'], true)) {
                $kept[$key] = $entry;
                continue;
            }

            $step = is_string($entry['titular_step'] ?? null) ? $entry['titular_step'] : null;
            $slot = $step !== null ? ($slotByStep[$step] ?? null) : null;
            $fileIsOurs = self::sessionFileIsOurs($entry, 'cc-reconcile');
            $samePerson = $slot !== null
                && $fileIsOurs
                && hash_equals((string) ($entry['titular_fingerprint'] ?? ''), self::insuranceTitularToken($step, $steps[$step] ?? null))
                && ($steps[$step]['identity_document_type'] ?? 'cc') === ($entry['document_type'] ?? 'cc');

            if ($samePerson) {
                [$titularType, $titularIndex] = $slot;
                $newKey = "{$titularType}_{$titularIndex}_{$entry['document_type']}_{$entry['side']}";
                if (isset($kept[$newKey])) {
                    // The same side of the same person twice: one is enough.
                    if (!empty($entry['temp_path']) && $entry['temp_path'] !== ($kept[$newKey]['temp_path'] ?? null)) {
                        self::deleteOwnedTemp($entry['temp_path'], 'cc-reconcile');
                    }
                    continue;
                }
                $kept[$newKey] = ['titular_type' => $titularType, 'titular_index' => $titularIndex] + $entry;
                continue;
            }

            if ($fileIsOurs && !empty($entry['temp_path'])) {
                self::deleteOwnedTemp($entry['temp_path'], 'cc-reconcile');
            }
            $name = is_string($entry['titular_name'] ?? null) ? $entry['titular_name'] : null;
            $name = $name ?: ($entry['titular_type'] === 'policyholder' ? 'Tomador' : 'Pessoa Segura');
            if (!in_array($name, $discarded, true)) {
                $discarded[] = $name;
            }
        }

        $proposal['cc_documents'] = $kept;

        return [$proposal, $discarded];
    }

    /**
     * The current CC upload slot ([titular_type, titular_index]) of every
     * insurance step that hands in an identity document — the numbering of
     * insuranceTitularStep(). A company policyholder hands in none.
     *
     * @return array<string, array{0: string, 1: int}>
     */
    public static function insuranceSlotByStep(array $steps): array
    {
        $slotByStep = [];
        $policyholderStep = self::insuranceTitularStep('policyholder', 0, $steps);
        $policyholderIsCompany = $policyholderStep === 'proposal.policyholder'
            && ($steps['proposal.policyholder']['entity_type'] ?? null) === 'company';
        if ($policyholderStep !== null && !$policyholderIsCompany) {
            $slotByStep[$policyholderStep] = ['policyholder', 0];
        }
        for ($index = 0; $index <= count($steps); $index++) {
            $step = self::insuranceTitularStep('insured_person', $index, $steps);
            if ($step !== null && !isset($slotByStep[$step])) {
                $slotByStep[$step] = ['insured_person', $index];
            }
        }

        return $slotByStep;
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
     * Quem pode carregar, ver, descarregar e apagar o documento de identidade
     * de uma proposta. A regra vive em App\Support\IdentityDocumentAccess
     * desde a LF-100415 (decisão do André de 29/09/2026): é a MESMA que o
     * DocumentsController aplica ao mesmo ficheiro em /documentos/{id}/ver, e
     * mudá-la aqui sem a mudar lá voltava a abrir duas portas com duas regras.
     *
     * Continua a ser uma allow-list que fecha por omissão com 404 (LF-100123):
     * o cargo não listado, o utilizador sem cargo e o Document sem proposta
     * (o CC de um candidato da Academia, um documento de um imóvel) nunca
     * passam. A matriz está em tests/Feature/CcDocumentAccessMatrixTest e em
     * tests/Feature/IdentityDocumentOneRuleTest.
     */
    private function checkProposalAccess(?Proposal $proposal): void
    {
        $refusal = IdentityDocumentAccess::refusal(Auth::user(), $proposal);

        if ($refusal !== null) {
            abort($refusal);
        }
    }
}


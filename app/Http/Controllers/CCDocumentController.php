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
                'max:5120', // 5MB max
            ],
            'titular_type' => 'required|in:account_holder,policyholder,insured_person',
            'titular_index' => 'required|integer|min:0',
            'document_type' => 'required|in:' . implode(',', IdentityDocumentTypeEnum::values()),
            'side' => 'nullable|in:front,back,single',
        ], [
            'file.required' => 'Por favor, selecione um ficheiro.',
            'file.file' => 'O ficheiro enviado não é válido.',
            'file.mimes' => 'O ficheiro deve ser do tipo PDF, JPG, JPEG ou PNG.',
            'file.max' => 'O tamanho máximo do ficheiro é 5MB.',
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
            
            if (!isset($proposal['cc_documents']) || !isset($proposal['cc_documents'][$key])) {
                if ($request->header('X-Inertia')) {
                    return redirect()->back()->withErrors([
                        'file' => 'Documento não encontrado na sessão.'
                    ]);
                }
                return response()->json([
                    'success' => false,
                    'message' => 'Document not found in session'
                ], 404);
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
     * Upload identity document for existing proposal
     */
    public function uploadForExistingProposal(Request $request, $proposalId)
    {
        $validated = $request->validate([
            'file' => [
                'required',
                'file',
                'mimes:pdf,jpg,jpeg,png',
                'max:5120', // 5MB max
            ],
            'titular_type' => 'required|in:account_holder,policyholder,insured_person',
            'titular_id' => 'required|integer|min:1',
            'document_type' => 'required|in:' . implode(',', IdentityDocumentTypeEnum::values()),
            'side' => 'nullable|in:front,back,single',
        ], [
            'file.required' => 'Por favor, selecione um ficheiro.',
            'file.file' => 'O ficheiro enviado não é válido.',
            'file.mimes' => 'O ficheiro deve ser do tipo PDF, JPG, JPEG ou PNG.',
            'file.max' => 'O tamanho máximo do ficheiro é 5MB.',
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
            
            // Debug log before access check
            \Log::info('DEBUG: uploadForExistingProposal - Before access check', [
                'proposal_id' => $proposalId,
                'proposal_creator_id' => $proposal->creator_id,
                'user_id' => Auth::id(),
            ]);
            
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

            if ($existingDocument) {
                // Replace existing document
                $document = DocumentStorageService::replaceIdentityDocument($existingDocument, $file);
                $message = 'Documento de identidade substituído com sucesso';
            } else {
                // Create new document
                $document = DocumentStorageService::storeIdentityDocument(
                    $file,
                    $proposal,
                    $titular,
                    $validated['titular_type'],
                    $validated['document_type'],
                    $validated['side']
                );
                $message = 'Documento de identidade carregado com sucesso';
            }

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

        } catch (\Exception $e) {
            Log::error('Identity document download error: ' . $e->getMessage());
            abort(404, 'Document not found');
        }
    }

    /**
     * Check if user has access to the proposal
     */
    private function checkProposalAccess(Proposal $proposal): void
    {
        $user = Auth::user();
        $userRole = $user->getRoleNames()->first();

        // Debug log to check access control
        \Log::info('DEBUG: CCDocumentController checkProposalAccess', [
            'user_id' => $user->id,
            'user_id_type' => gettype($user->id),
            'proposal_id' => $proposal->id,
            'proposal_creator_id' => $proposal->creator_id,
            'proposal_creator_id_type' => gettype($proposal->creator_id),
            'user_role' => $userRole,
            'ids_equal' => $proposal->creator_id == $user->id,
            'ids_strict_equal' => $proposal->creator_id === $user->id,
            'ids_string_comparison' => (string)$proposal->creator_id === (string)$user->id,
        ]);

        // CEO and managers can access all proposals
        if (in_array($userRole, ['CEO', 'CreditManager', 'AdministrativeCoordinator'])) {
            \Log::info('DEBUG: Access granted - CEO/Manager role');
            return;
        }

        // Consultant can only access their own proposals
        if ($userRole === 'Consultant') {
            \Log::info('DEBUG: Consultant role - checking creator_id match', [
                'creator_id' => $proposal->creator_id,
                'user_id' => $user->id,
                'match' => $proposal->creator_id == $user->id,
            ]);
            
            if ($proposal->creator_id != $user->id) {
                \Log::warning('DEBUG: Access denied - Consultant trying to access proposal they did not create', [
                    'proposal_creator_id' => $proposal->creator_id,
                    'user_id' => $user->id,
                ]);
                abort(403, 'You can only access your own proposals');
            }
            \Log::info('DEBUG: Access granted - Consultant owns proposal');
            return;
        }

        // Team roles can access their team's proposals
        if (in_array($userRole, ['TeamDirector', 'JuniorDistrictDirector', 'Coordinator', 'NationalCoordinator'])) {
            $teamMemberIds = $user->getTeamMembers()->pluck('id')->toArray();
            $teamMemberIds[] = $user->id;

            \Log::info('DEBUG: Team role - checking team membership', [
                'team_member_ids' => $teamMemberIds,
                'proposal_creator_id' => $proposal->creator_id,
                'creator_in_team' => in_array($proposal->creator_id, $teamMemberIds),
            ]);

            if (!in_array($proposal->creator_id, $teamMemberIds)) {
                \Log::warning('DEBUG: Access denied - Team role trying to access proposal from outside team');
                abort(403, 'You can only access proposals from your team');
            }
            \Log::info('DEBUG: Access granted - Team member');
            return;
        }

        \Log::warning('DEBUG: Access denied - No matching role or condition');
    }
}


<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\User;
use App\Services\PdfCompressionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\HeaderUtils;

class DocumentsController extends Controller
{
    /**
     * Display a listing of documents accessible by the current user
     */
    public function index(Request $request)
    {
        $user = Auth::user();

        // Check if user is admin (can manage documents)
        $isAdmin = $user->hasAnyRole(['CEO', 'SuperAdmin', 'OperationsDirector', 'AdministrativeCoordinator']);

        if ($isAdmin) {
            // Admins see all LIBRARY documents. This "Documentos" area is the
            // document library, NOT a window into every file in the system: a
            // client-submitted funding document or an identity document is tied
            // to a proposal / holder / policyholder and must never surface here —
            // the flat search (LF-251) would otherwise make each one findable by
            // name in a single keystroke. Client docs live behind the process
            // detail and #191's private-disk streaming, not this listing.
            $query = self::libraryDocumentsQuery();

            // Filter by user if requested
            if ($request->has('user_id') && $request->user_id) {
                $query->whereHas('assignedUsers', function ($q) use ($request) {
                    $q->where('users.id', $request->user_id);
                });
            }

            $documents = $query->orderBy('created_at', 'desc')->get();
        } else {
            // Regular users see only public/assigned LIBRARY documents.
            $documents = self::libraryDocumentsQuery(Document::accessibleBy($user->id))
                ->orderBy('created_at', 'desc')
                ->get();
        }

        // Format documents for frontend
        $formattedDocuments = $documents->map(function ($doc) {
            return [
                'id' => $doc->id,
                'name' => $doc->name,
                'path' => $doc->path,
                'size' => $doc->size,
                'url' => $doc->url,
                'is_public' => $doc->is_public,
                'created_at' => $doc->created_at->format('Y-m-d H:i:s'),
                'updated_at' => $doc->updated_at->format('Y-m-d H:i:s'),
                'creator' => $doc->creator ? $doc->creator->name : null,
                'assigned_users' => $doc->assignedUsers->map(function ($user) {
                    return [
                        'id' => $user->id,
                        'name' => $user->name,
                    ];
                }),
            ];
        });

        return Inertia::render('Documents/DocumentsDisplay', [
            'documents' => $formattedDocuments,
        ]);
    }

    /**
     * The document LIBRARY: standalone documents uploaded through this controller
     * (is_public / assigned to roles or users), never a file tied to a client
     * record. Excludes anything linked to a proposal, holder, policyholder,
     * insured person or commission receipt — those are client/process documents
     * that belong behind their own screens, not in the flat, name-searchable
     * "Documentos" area (LF-251 security).
     */
    private static function libraryDocumentsQuery($query = null)
    {
        $query = $query ?: Document::query();

        return $query->with(['creator', 'assignedUsers'])
            ->whereNull('proposal_id')
            ->whereNull('account_holder_id')
            ->whereNull('policyholder_id')
            ->whereNull('insured_person_id')
            ->whereNull('funding_required_document_id')
            ->whereNull('commission_id');
    }

    /**
     * Resolve whether the given authenticated user can access this document.
     * Layered rules so the same endpoint serves library docs, proposal-attached
     * docs, and holder-attached docs without needing context-specific routes.
     */
    private function canAccessDocument(Document $document, ?\App\Models\User $user): bool
    {
        if ($document->is_public) return true;
        if (!$user) return false;

        $isAdmin = $user->hasAnyRole(['CEO', 'SuperAdmin', 'OperationsDirector', 'AdministrativeCoordinator']);
        if ($isAdmin) return true;

        if ($document->assignedUsers->contains('id', $user->id)) return true;

        // Documents attached to a Proposal (insurance or funding) — anyone who
        // can see the proposal can see its docs.
        $proposal = $document->proposal_id ? \App\Models\Proposal::find($document->proposal_id) : null;
        if (!$proposal && $document->account_holder_id) {
            $holder = \App\Models\AccountHolder::find($document->account_holder_id);
            $proposal = $holder?->fundingProposal?->proposal;
        }
        if (!$proposal && $document->policyholder_id) {
            $holder = \App\Models\Policyholder::find($document->policyholder_id);
            $proposal = $holder?->insuranceProposal?->proposal;
        }
        if ($proposal && $this->userCanSeeProposal($proposal, $user)) return true;

        return false;
    }

    private function userCanSeeProposal(\App\Models\Proposal $proposal, \App\Models\User $user): bool
    {
        // Mirrors ProcessManagementController::getFilteredProposalsQuery:
        // these roles see every proposal in the system, so they can see the
        // documents attached to them too.
        if ($user->hasAnyRole(['CreditManager', 'CEO', 'OperationsDirector', 'FinancialDirector'])) {
            return true;
        }
        if ($proposal->creator_id === $user->id || $proposal->assigned_id === $user->id) {
            return true;
        }
        $teamMemberIds = $user->getTeamMembers()->pluck('id')->toArray();
        return in_array($proposal->creator_id, $teamMemberIds, true)
            || in_array($proposal->assigned_id, $teamMemberIds, true);
    }

    /**
     * View a document inline (for preview)
     */
    public function view($id)
    {
        try {
            $user = Auth::user();
            $document = Document::with('assignedUsers')->findOrFail($id);

            if (!$this->canAccessDocument($document, $user)) {
                abort(403, 'Não tem permissão para visualizar este documento.');
            }

            // Plaintext documents live on the public disk.
            if ($document->path && Storage::disk('public')->exists($document->path)) {
                $filePath = Storage::disk('public')->path($document->path);
                $mimeType = Storage::disk('public')->mimeType($document->path);

                // Return inline response for preview. Filename includes the
                // extension so a "Save As" from the browser preview keeps it,
                // and the UTF-8 fallback covers accented names.
                return response()->file($filePath, [
                    'Content-Type' => $mimeType,
                    'Content-Disposition' => $this->inlineDisposition($document),
                ]);
            }

            // Sensitive documents (identity docs + client-submitted required
            // documents) live encrypted on the private disk — decrypt and stream
            // them inline.
            if ($document->path && Storage::disk('private')->exists($document->path)) {
                $fileData = \App\Services\DocumentStorageService::getFileStream($document);
                return response()->stream(function () use ($fileData) {
                    echo $fileData['contents'];
                }, 200, [
                    'Content-Type' => $fileData['mime_type'],
                    'Content-Length' => strlen($fileData['contents']),
                    'Content-Disposition' => $this->inlineDisposition($document),
                    'X-Content-Type-Options' => 'nosniff',
                    'Cache-Control' => 'private, no-cache, no-store, must-revalidate',
                ]);
            }

            abort(404, 'Ficheiro não encontrado.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            // Let genuine 403/404 responses through instead of masking them as 500.
            throw $e;
        } catch (\Exception $e) {
            Log::error('Document view error: ' . $e->getMessage(), [
                'document_id' => $id,
                'user_id' => Auth::id(),
                'trace' => $e->getTraceAsString()
            ]);
            abort(500, 'Erro ao visualizar o documento. Por favor, tente novamente.');
        }
    }

    /**
     * Download a document
     */
    public function download($id)
    {
        try {
            $user = Auth::user();
            $document = Document::with('assignedUsers')->findOrFail($id);

            if (!$this->canAccessDocument($document, $user)) {
                abort(403, 'Não tem permissão para descarregar este documento.');
            }

            // Plaintext documents live on the public disk.
            if ($document->path && Storage::disk('public')->exists($document->path)) {
                return Storage::disk('public')->download($document->path, $this->friendlyDownloadName($document));
            }

            // Sensitive documents live encrypted on the private disk — decrypt
            // and stream them as a download.
            if ($document->path && Storage::disk('private')->exists($document->path)) {
                $fileData = \App\Services\DocumentStorageService::getFileStream($document);
                return response()->streamDownload(function () use ($fileData) {
                    echo $fileData['contents'];
                }, $this->friendlyDownloadName($document), [
                    'Content-Type' => $fileData['mime_type'],
                ]);
            }

            abort(404, 'Ficheiro não encontrado.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Document download error: ' . $e->getMessage(), [
                'document_id' => $id,
                'user_id' => Auth::id(),
                'trace' => $e->getTraceAsString()
            ]);
            abort(500, 'Erro ao descarregar o documento. Por favor, tente novamente.');
        }
    }

    /**
     * Display a listing of all documents for management (admin only)
     */
    public function manage(Request $request)
    {
        $query = Document::with(['creator', 'assignedUsers']);

        // Filter by user if requested
        if ($request->has('user_id') && $request->user_id) {
            $query->whereHas('assignedUsers', function ($q) use ($request) {
                $q->where('users.id', $request->user_id);
            });
        }

        $documents = $query->orderBy('created_at', 'desc')->get();

        // Get all users for filter dropdown
        $users = User::orderBy('name')->get(['id', 'name']);

        $formattedDocuments = $documents->map(function ($doc) {
            return [
                'id' => $doc->id,
                'name' => $doc->name,
                'path' => $doc->path,
                'size' => $doc->size,
                'url' => $doc->url,
                'is_public' => $doc->is_public,
                'assigned_role' => $doc->assigned_role,
                'created_at' => $doc->created_at->format('Y-m-d H:i:s'),
                'updated_at' => $doc->updated_at->format('Y-m-d H:i:s'),
                'creator' => $doc->creator ? $doc->creator->name : null,
                'assigned_users' => $doc->assignedUsers->map(function ($user) {
                    return [
                        'id' => $user->id,
                        'name' => $user->name,
                    ];
                }),
            ];
        });

        return Inertia::render('Documents/Index', [
            'documents' => $formattedDocuments,
            'users' => $users,
        ]);
    }

    /**
     * Show the form for creating a new document
     */
    public function create()
    {
        $users = User::orderBy('name')->get(['id', 'name']);

        // Get available roles for assignment (excluding some system roles)
        $excludedRoles = ['SuperAdmin'];
        $roles = Role::whereNotIn('name', $excludedRoles)
            ->orderBy('display_name')
            ->get(['id', 'name', 'display_name']);

        return Inertia::render('Documents/Create', [
            'users' => $users,
            'roles' => $roles,
        ]);
    }

    /**
     * Store a newly created document
     */
    public function store(Request $request)
    {
        // Check for PHP upload errors before validation
        if ($request->hasFile('file')) {
            $uploadError = $request->file('file')->getError();
            if ($uploadError !== UPLOAD_ERR_OK) {
                $errorMessages = [
                    UPLOAD_ERR_INI_SIZE => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
                    UPLOAD_ERR_FORM_SIZE => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
                    UPLOAD_ERR_PARTIAL => 'O ficheiro foi apenas parcialmente carregado. Por favor, tente novamente.',
                    UPLOAD_ERR_NO_FILE => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
                    UPLOAD_ERR_NO_TMP_DIR => 'Ocorreu um erro no servidor. Por favor, tente novamente mais tarde ou contacte o suporte.',
                    UPLOAD_ERR_CANT_WRITE => 'Ocorreu um erro ao guardar o ficheiro. Por favor, tente novamente.',
                    UPLOAD_ERR_EXTENSION => 'Ocorreu um erro no servidor. Por favor, tente novamente mais tarde ou contacte o suporte.',
                ];

                return redirect()->back()->withErrors([
                    'file' => $errorMessages[$uploadError] ?? 'Ocorreu um erro ao carregar o ficheiro. Por favor, tente novamente.'
                ]);
            }
        }

        $validated = $request->validate([
            'file' => 'required|file|max:16384', // 16MB max
            'name' => 'nullable|string|max:255',
            'is_public' => 'boolean',
            'assigned_role' => 'nullable|string',
            'assigned_user_ids' => 'nullable|array',
            'assigned_user_ids.*' => 'exists:users,id',
        ], [
            'file.required' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'file.file' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'file.max' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'name.max' => 'O nome do documento não pode exceder 255 caracteres.',
            'assigned_user_ids.array' => 'Os utilizadores atribuídos devem ser uma lista válida.',
            'assigned_user_ids.*.exists' => 'Um ou mais utilizadores selecionados são inválidos.',
        ]);

        $file = $request->file('file');
        $fileSize = $file->getSize();

        // Compress PDF server-side if applicable
        if (strtolower($file->getClientOriginalExtension()) === 'pdf') {
            $pdfService = app(PdfCompressionService::class);
            if ($pdfService->isAvailable()) {
                $result = $pdfService->compress($file->getRealPath());
                if ($result['compressed']) {
                    $fileSize = $result['compressedSize'];
                }
            }
        }

        $path = $file->store('documents', 'public');
        $url = asset('storage/' . $path);

        $document = Document::create([
            'name' => $validated['name'] ?? $file->getClientOriginalName(),
            'path' => $path,
            'size' => $fileSize,
            'url' => $url,
            'is_public' => $validated['is_public'] ?? false,
            'assigned_role' => $validated['assigned_role'] ?? null,
            'created_by' => Auth::id(),
        ]);

        // Assign users if provided
        if (isset($validated['assigned_user_ids']) && !empty($validated['assigned_user_ids'])) {
            $document->assignedUsers()->sync($validated['assigned_user_ids']);
        } elseif (!empty($validated['assigned_role'])) {
            // Assign to all users with the role
            $users = User::role($validated['assigned_role'])->get();
            $document->assignedUsers()->sync($users->pluck('id'));
        }

        // Don't redirect immediately - let frontend handle it with toast notification
        return redirect()->back()->with('success', 'Documento criado com sucesso.');
    }

    /**
     * Show the form for editing the specified document
     */
    public function edit($id)
    {
        $document = Document::with('assignedUsers')->findOrFail($id);
        $users = User::orderBy('name')->get(['id', 'name']);

        // Get available roles for assignment (excluding some system roles)
        $excludedRoles = ['SuperAdmin'];
        $roles = Role::whereNotIn('name', $excludedRoles)
            ->orderBy('display_name')
            ->get(['id', 'name', 'display_name']);

        return Inertia::render('Documents/Edit', [
            'document' => [
                'id' => $document->id,
                'name' => $document->name,
                'is_public' => $document->is_public,
                'assigned_role' => $document->assigned_role,
                'assigned_user_ids' => $document->assignedUsers->pluck('id')->toArray(),
                'url' => $document->url,
                'path' => $document->path,
            ],
            'users' => $users,
            'roles' => $roles,
        ]);
    }

    /**
     * Update the specified document
     */
    public function update(Request $request, $id)
    {
        $document = Document::findOrFail($id);

        $validated = $request->validate([
            'name' => 'nullable|string|max:255',
            'is_public' => 'boolean',
            'assigned_role' => 'nullable|string',
            'assigned_user_ids' => 'nullable|array',
            'assigned_user_ids.*' => 'exists:users,id',
            'file' => 'nullable|file|max:16384',
        ]);

        // Update file if provided
        if ($request->hasFile('file')) {
            // Delete old file
            if ($document->path && Storage::disk('public')->exists($document->path)) {
                Storage::disk('public')->delete($document->path);
            }

            $file = $request->file('file');
            $fileSize = $file->getSize();

            // Compress PDF server-side if applicable
            if (strtolower($file->getClientOriginalExtension()) === 'pdf') {
                $pdfService = app(PdfCompressionService::class);
                if ($pdfService->isAvailable()) {
                    $result = $pdfService->compress($file->getRealPath());
                    if ($result['compressed']) {
                        $fileSize = $result['compressedSize'];
                    }
                }
            }

            $path = $file->store('documents', 'public');
            $url = asset('storage/' . $path);

            $document->path = $path;
            $document->url = $url;
            $document->size = $fileSize;
        }

        // Update other fields
        if (isset($validated['name'])) {
            $document->name = $validated['name'];
        }
        // Ensure is_public is properly converted to boolean
        $isPublic = filter_var($validated['is_public'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $document->is_public = $isPublic;

        // If document is public, clear role and user assignments
        if ($isPublic) {
            $document->assigned_role = null;
            $document->assignedUsers()->detach();
        } else {
            $document->assigned_role = $validated['assigned_role'] ?? null;

            // Update user assignments only if document is not public
            if (isset($validated['assigned_user_ids']) && !empty($validated['assigned_user_ids'])) {
                $document->assignedUsers()->sync($validated['assigned_user_ids']);
            } elseif (!empty($validated['assigned_role'])) {
                // Assign to all users with the role
                $users = User::role($validated['assigned_role'])->get();
                $document->assignedUsers()->sync($users->pluck('id'));
            } else {
                $document->assignedUsers()->detach();
            }
        }

        $document->save();

        return redirect()->route('documents.manage')->with('success', 'Documento atualizado com sucesso.');
    }

    /**
     * Remove the specified document
     */
    public function destroy($id)
    {
        $document = Document::findOrFail($id);

        // Delete file
        if ($document->path && Storage::disk('public')->exists($document->path)) {
            Storage::disk('public')->delete($document->path);
        }

        // Detach all user assignments
        $document->assignedUsers()->detach();

        $document->delete();

        return redirect()->route('documents.manage')->with('success', 'Documento eliminado com sucesso.');
    }

    /**
     * Assign users to a document
     */
    public function assignUsers(Request $request, $id)
    {
        $document = Document::findOrFail($id);

        $validated = $request->validate([
            'user_ids' => 'required|array',
            'user_ids.*' => 'exists:users,id',
        ]);

        $document->assignedUsers()->sync($validated['user_ids']);

        return redirect()->back()->with('success', 'Utilizadores atribuídos com sucesso.');
    }

    /**
     * View a publicly-flagged document inline. No auth required, but only
     * documents marked is_public=true are served — anything else 404s.
     */
    public function publicView($id)
    {
        $document = Document::findOrFail($id);
        if (!$document->is_public) {
            abort(404);
        }
        if (!$document->path || !Storage::disk('public')->exists($document->path)) {
            abort(404, 'Ficheiro não encontrado.');
        }
        $filePath = Storage::disk('public')->path($document->path);
        $mimeType = Storage::disk('public')->mimeType($document->path);
        return response()->file($filePath, [
            'Content-Type' => $mimeType,
            'Content-Disposition' => $this->inlineDisposition($document),
        ]);
    }

    /**
     * Force-download a publicly-flagged document with the friendly name.
     */
    public function publicDownload($id)
    {
        $document = Document::findOrFail($id);
        if (!$document->is_public) {
            abort(404);
        }
        if (!$document->path || !Storage::disk('public')->exists($document->path)) {
            abort(404, 'Ficheiro não encontrado.');
        }
        return Storage::disk('public')->download($document->path, $this->friendlyDownloadName($document));
    }

    /**
     * Build an inline Content-Disposition header for previews. Uses the
     * friendly name plus an ASCII fallback (so accented names don't blow up
     * Symfony's strict ASCII check on the `filename=` parameter).
     */
    private function inlineDisposition(Document $document): string
    {
        $name = $this->friendlyDownloadName($document);
        return HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_INLINE,
            $name,
            str_replace('%', '', Str::ascii($name))
        );
    }

    /**
     * Build the user-facing filename. For documents submitted into a system
     * slot this is the field name (e.g. "Comprovativo de Morada.pdf"), not the
     * filename the client picked; otherwise the original filename. Extension is
     * always appended. See Document::presentationFilename().
     */
    private function friendlyDownloadName(Document $document): string
    {
        return $document->presentationFilename();
    }
}

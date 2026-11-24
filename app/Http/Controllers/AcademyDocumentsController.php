<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\User;
use App\Models\AcademyTrainee;
use App\Models\AcademyTrainer;
use App\Models\AcademyClass;
use App\Services\DocumentStorageService;
use App\Services\PdfCompressionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\HeaderUtils;

class AcademyDocumentsController extends Controller
{
    protected $categories = [
        'Formações',
        'Formação de Diretor',
        'Marketing',
        'Carrosseis',
        'Acompanhamento',
        'Diverso',
        'Campanhas Ativas',
        'Formulários',
        'Documento Orientador',
        'Diplomas',
    ];

    /**
     * LF-100412: o autor e os utilizadores atribuídos só com id e nome — é o
     * que os ecrãs lêem. Sem colunas, o registo inteiro (IBAN, NIF, telefone,
     * data de nascimento) de formandos e de quem carregou o documento ia nas
     * props, até para o próprio formando.
     */
    private static function listRelations(): array
    {
        return ['creator:id,name', 'assignedUsers' => self::assignedUserColumns()];
    }

    private static function assignedUserColumns(): \Closure
    {
        return fn ($query) => $query->select('users.id', 'users.name');
    }

    public function index(Request $request)
    {
        $user = Auth::user();

        // Only list "library" documents; exclude candidate-specific documents (they are shown on the candidate page)
        $query = Document::where('academy_specific', true)
            ->whereNull('candidate_id')
            ->with(self::listRelations());

        // Academy Director (without top management roles) only sees: documents assigned to them + documents of formandos/formadores + "visible to all academy" (assigned_role null)
        $isAcademyDirectorOnly = $user->hasRole('AcademyDirector')
            && !$user->hasAnyRole(['CEO', 'SuperAdmin', 'OperationsDirector', 'NationalCoordinator', 'Coordinator', 'AdministrativeCoordinator']);

        if ($isAcademyDirectorOnly) {
            $traineeUserIds = AcademyTrainee::pluck('user_id')->toArray();
            $trainerUserIds = AcademyTrainer::pluck('user_id')->toArray();

            $query->where(function ($q) use ($user, $traineeUserIds, $trainerUserIds) {
                // Assigned to the director
                $q->whereHas('assignedUsers', function ($subQ) use ($user) {
                    $subQ->where('users.id', $user->id);
                })
                // Or visible to all academy (Visível para todos da academia - assigned_role null)
                // LF-100495 (auditoria #12): null só é «todos» sem utilizadores atribuídos.
                ->orWhere(fn ($all) => self::visibleToAllAcademy($all))
                // Or visible to Trainee role (documentos dos formandos)
                ->orWhere('assigned_role', 'Trainee')
                // Or visible to Trainer role (documentos dos formadores)
                ->orWhere('assigned_role', 'Trainer')
                // Or visible to Academy Director role (documentos dos diretores da academia)
                ->orWhere('assigned_role', 'AcademyDirector')
                // Or assigned to at least one trainee
                ->orWhereHas('assignedUsers', function ($subQ) use ($traineeUserIds) {
                    $subQ->whereIn('users.id', $traineeUserIds);
                })
                // Or assigned to at least one trainer
                ->orWhereHas('assignedUsers', function ($subQ) use ($trainerUserIds) {
                    $subQ->whereIn('users.id', $trainerUserIds);
                });
            });
        }

        // Filter by category
        if ($request->has('category') && $request->category) {
            $query->where('category', $request->category);
        }

        // Filter by assigned role
        if ($request->has('assigned_role') && $request->assigned_role) {
            $query->where('assigned_role', $request->assigned_role);
        }

        // Filter by assigned user
        if ($request->has('assigned_user') && $request->assigned_user) {
            $query->whereHas('assignedUsers', function ($q) use ($request) {
                $q->where('users.id', $request->assigned_user);
            });
        }

        $documents = $query->orderBy('created_at', 'desc')->get();

        // Get trainees and trainers for user filter
        $academyUsers = $this->getAcademyUsers();

        return Inertia::render('Academy/Documents/Index', [
            'documents' => $documents,
            'categories' => $this->categories,
            'filters' => $request->only(['category', 'assigned_role', 'assigned_user']),
            'academyUsers' => $academyUsers,
        ]);
    }

    public function create()
    {
        $academyUsers = $this->getAcademyUsers();

        return Inertia::render('Academy/Documents/Create', [
            'categories' => $this->categories,
            'academyUsers' => $academyUsers,
        ]);
    }

    public function edit($id)
    {
        $user = Auth::user();
        // LF-100129: candidate files are encrypted and live on the candidate page; not editable here.
        $document = Document::where('academy_specific', true)->whereNull('candidate_id')->with(['assignedUsers' => self::assignedUserColumns()])->findOrFail($id);

        // Check permissions: AcademyDirector/top management OR Trainer who created the document
        $isAcademyDirector = $user->hasRole(['AcademyDirector', 'CEO', 'SuperAdmin']);
        $isTrainer = $user->hasRole('Trainer');
        $isCreator = $document->created_by === $user->id;

        if (!$isAcademyDirector && !($isTrainer && $isCreator)) {
            abort(403, 'Não tem permissão para editar este documento.');
        }

        $academyUsers = $this->getAcademyUsers();

        return Inertia::render('Academy/Documents/Edit', [
            'document' => $document,
            'categories' => $this->categories,
            'academyUsers' => $academyUsers,
            'isTrainer' => $isTrainer && !$isAcademyDirector, // Only true if trainer and not AcademyDirector
        ]);
    }

    /**
     * Check if Academy Director (without top management roles) can access this document.
     * Director can only access: documents assigned to them + documents of formandos/formadores.
     */
    protected function academyDirectorCanAccessDocument(Document $document, User $user): bool
    {
        if (!$user->hasRole('AcademyDirector') || $user->hasAnyRole(['CEO', 'SuperAdmin', 'OperationsDirector', 'NationalCoordinator', 'Coordinator', 'AdministrativeCoordinator'])) {
            return false;
        }

        if ($document->assignedUsers->contains('id', $user->id)) {
            return true;
        }
        // Visible to all academy (Visível para todos da academia)
        if (self::isVisibleToAllAcademy($document)) {
            return true;
        }
        if (in_array($document->assigned_role, ['Trainee', 'Trainer', 'AcademyDirector'], true)) {
            return true;
        }
        $traineeUserIds = AcademyTrainee::pluck('user_id')->toArray();
        $trainerUserIds = AcademyTrainer::pluck('user_id')->toArray();
        $assignedIds = $document->assignedUsers->pluck('id')->toArray();
        if (array_intersect($assignedIds, $traineeUserIds) || array_intersect($assignedIds, $trainerUserIds)) {
            return true;
        }
        return false;
    }

    protected function getAcademyUsers()
    {
        $trainees = AcademyTrainee::with('user')->get()->map(function ($trainee) {
            return [
                'id' => $trainee->user_id,
                'name' => $trainee->user?->name ?? 'N/A',
                'type' => 'trainee',
            ];
        });

        $trainers = AcademyTrainer::with('user')->where('is_active', true)->get()->map(function ($trainer) {
            return [
                'id' => $trainer->user_id,
                'name' => $trainer->user?->name ?? 'N/A',
                'type' => 'trainer',
            ];
        });

        // map() sobre uma Eloquent\Collection vazia devolve uma Eloquent\Collection, e o
        // merge() dela chama getKey() em cada array: passar a coleção base.
        return $trainees->toBase()->merge($trainers->toBase())->unique('id')->values();
    }

    public function store(Request $request)
    {
        $uploadFile = $request->input('upload_file') === '1';

        if ($uploadFile) {
            // Validate file upload
            $validated = $request->validate([
                'file' => 'required|file|max:16384',
                'name' => 'nullable|string|max:255',
                'category' => 'required|in:Formações,Acompanhamento,Diverso,Campanhas Ativas,Formulários,Documento Orientador,Diplomas',
                'assigned_role' => 'nullable|string',
                'assigned_user_ids' => 'nullable|array',
                'assigned_user_ids.*' => 'exists:users,id',
                'document_type' => 'nullable|string',
            ], [
                'file.required' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
                'file.file' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
                'file.max' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
                'category.required' => 'Por favor, selecione uma categoria.',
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

            // Private disk (LF-100089): academy documents carry names, diplomas
            // and follow-up notes on identified people, and on the public disk
            // every one was readable at /storage/academy/documents/... with no
            // login. Reads go through academy.documents.view/download, which
            // authorize first.
            $path = DocumentStorageService::storePersonalFile($file, 'academy/documents');

            $document = Document::create([
                'name' => $validated['name'] ?? $file->getClientOriginalName(),
                'path' => $path,
                'size' => $fileSize,
                // Only external-link rows keep a url; a file-backed row has none.
                'url' => null,
                'is_public' => false,
                'academy_specific' => true,
                'category' => $validated['category'],
                'assigned_role' => $validated['assigned_role'] ?? null,
                'document_type' => $validated['document_type'] ?? null,
                'created_by' => Auth::id(),
            ]);
        } else {
            // Validate URL
            $validated = $request->validate([
                // LF-100495 (auditoria #39): só http(s); o link vai para um href.
                'url' => 'required|url:http,https|max:2048',
                'name' => 'required|string|max:255',
                'category' => 'required|in:Formações,Acompanhamento,Diverso,Campanhas Ativas,Formulários,Documento Orientador,Diplomas',
                'assigned_role' => 'nullable|string',
                'assigned_user_ids' => 'nullable|array',
                'assigned_user_ids.*' => 'exists:users,id',
                'document_type' => 'nullable|string',
            ]);

            $document = Document::create([
                'name' => $validated['name'],
                'path' => null, // No file path for external links
                'size' => null, // No file size for external links
                'url' => $validated['url'],
                'is_public' => false,
                'academy_specific' => true,
                'category' => $validated['category'],
                'assigned_role' => $validated['assigned_role'] ?? null,
                'document_type' => $validated['document_type'] ?? null,
                'created_by' => Auth::id(),
            ]);
        }

        // Assign to specific users if provided, otherwise clear assignments
        // When assigned_role is set, visibility is determined by role — no need to sync individual users
        if (!empty($validated['assigned_user_ids'])) {
            $document->assignedUsers()->sync($validated['assigned_user_ids']);
        } else {
            $document->assignedUsers()->sync([]);
        }

        // Check if request came from trainer route
        $isTrainerRoute = $request->route()->getName() === 'academy.trainer.documents.store';
        $redirectRoute = $isTrainerRoute ? 'academy.trainer.documents.index' : 'academy.documents.index';

        return redirect()->route($redirectRoute)->with('success', 'Documento carregado com sucesso.');
    }

    public function update(Request $request, $id)
    {
        $user = Auth::user();
        $document = Document::where('academy_specific', true)->whereNull('candidate_id')->findOrFail($id);

        // Check permissions: AcademyDirector/top management OR Trainer who created the document
        $isAcademyDirector = $user->hasRole(['AcademyDirector', 'CEO', 'SuperAdmin']);
        $isTrainer = $user->hasRole('Trainer');
        $isCreator = $document->created_by === $user->id;

        if (!$isAcademyDirector && !($isTrainer && $isCreator)) {
            abort(403, 'Não tem permissão para editar este documento.');
        }

        $isTrainerContext = $isTrainer && !$isAcademyDirector;
        $uploadFile = $request->input('upload_file') === '1';

        if ($uploadFile) {
            // Validate file upload
            $validated = $request->validate([
                'file' => 'nullable|file|max:16384',
                'name' => 'nullable|string|max:255',
                'category' => 'required|in:Formações,Acompanhamento,Diverso,Campanhas Ativas,Formulários,Documento Orientador,Diplomas',
                'assigned_role' => 'nullable|string',
                'assigned_user_ids' => 'nullable|array',
                'assigned_user_ids.*' => 'exists:users,id',
                'document_type' => 'nullable|string',
            ]);

            // If new file is uploaded, replace the old one
            if ($request->hasFile('file')) {
                // Delete old file if exists (either disk — legacy rows are public)
                DocumentStorageService::deleteFile($document->path);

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

                $document->update([
                    'name' => $validated['name'] ?? $document->name ?? $file->getClientOriginalName(),
                    'path' => DocumentStorageService::storePersonalFile($file, 'academy/documents'),
                    'size' => $fileSize,
                    'url' => null,
                ]);
            } else {
                // Update only other fields if no new file
                if (isset($validated['name'])) {
                    $document->name = $validated['name'];
                }
            }

            $document->category = $validated['category'];
            $document->assigned_role = $validated['assigned_role'] ?? null;
            $document->document_type = $validated['document_type'] ?? null;
            $document->save();
        } else {
            // Validate URL
            $validated = $request->validate([
                // LF-100495 (auditoria #39): só http(s); o link vai para um href.
                'url' => 'required|url:http,https|max:2048',
                'name' => 'required|string|max:255',
                'category' => 'required|in:Formações,Acompanhamento,Diverso,Campanhas Ativas,Formulários,Documento Orientador,Diplomas',
                'assigned_role' => 'nullable|string',
                'assigned_user_ids' => 'nullable|array',
                'assigned_user_ids.*' => 'exists:users,id',
                'document_type' => 'nullable|string',
            ]);

            // Delete old file if exists (switching from file to URL)
            DocumentStorageService::deleteFile($document->path);

            $document->update([
                'name' => $validated['name'],
                'path' => null,
                'size' => null,
                'url' => $validated['url'],
                'category' => $validated['category'],
                'assigned_role' => $validated['assigned_role'] ?? null,
                'document_type' => $validated['document_type'] ?? null,
            ]);
        }

        // Update assigned users — only sync specific users, not role-based ones
        // When assigned_role is set, visibility is determined by role — no need to sync individual users
        if (!empty($validated['assigned_user_ids'])) {
            $document->assignedUsers()->sync($validated['assigned_user_ids']);
        } else {
            $document->assignedUsers()->sync([]);
        }

        $redirectRoute = $isTrainerContext ? 'academy.trainer.documents.index' : 'academy.documents.index';
        return redirect()->route($redirectRoute)->with('success', 'Documento atualizado com sucesso.');
    }

    /**
     * View a document inline (for preview)
     */
    public function view($id)
    {
        try {
            $user = Auth::user();
            $document = Document::where('academy_specific', true)
                ->with('assignedUsers')
                ->findOrFail($id);

            // Candidate identity documents (CC, certidão de registo criminal…) also
            // carry academy_specific=true but are NOT academy training material.
            // They are served only through the scoped documents.view path
            // (DocumentsController → AcademyCandidatePolicy::viewDocuments); refusing
            // them here keeps this route from becoming a policy-free back door for
            // the "top management" tier below — and for a formando guessing ids
            // (AcademyTraineeDocumentAccessTest expects 403, same as the
            // traineeCanAccessDocument() scope). Mirrors index()/traineeDocuments().
            if ($document->candidate_id !== null) {
                abort(403, 'Não tem permissão para visualizar este documento.');
            }

            // Check access: top management sees all; Academy Director only sees assigned + formandos/formadores; others only if assigned
            $isTopManagement = $user->hasAnyRole(['CEO', 'SuperAdmin', 'OperationsDirector', 'NationalCoordinator', 'Coordinator', 'NorthCoordinator', 'SouthCoordinator', 'AdministrativeCoordinator']);
            $isAcademyDirectorOnly = $user->hasRole('AcademyDirector') && !$isTopManagement;
            $hasAccess = $isTopManagement
                || ($isAcademyDirectorOnly && $this->academyDirectorCanAccessDocument($document, $user))
                || $document->assignedUsers->contains('id', $user->id)
                || ($user->hasRole('Trainee') && $this->traineeCanAccessDocument($document));

            if (!$hasAccess) {
                abort(403, 'Não tem permissão para visualizar este documento.');
            }

            // If it's an external link, redirect to the URL
            // LF-100495 (auditoria #39): só para http(s); linhas antigas com outro
            // esquema (javascript:, data:…) não são servidas.
            if (!$document->path && $document->url) {
                abort_unless(self::isWebUrl($document->url), 404, 'Documento não encontrado.');
                return redirect($document->url);
            }

            // Serve from whichever disk holds it — private since LF-100089,
            // public for rows documents:move-to-private has not reached. The
            // access check above is what gates the bytes.
            $filePath = DocumentStorageService::absolutePath($document);
            if (!$filePath) {
                abort(404, 'Ficheiro não encontrado.');
            }

            // Return inline response for preview. Filename includes the
            // extension when missing, plus the UTF-8 fallback for accents.
            $friendly = $this->friendlyDownloadName($document);
            // LF-101035 — the constructor's Cache-Control below loses to the
            // `public` that response()->file() sets afterwards; NoStore wins.
            return \App\Support\NoStore::apply(response()->file($filePath, [
                'Content-Type' => DocumentStorageService::mimeFor($document),
                // Only the previewable types render inline; anything else is
                // forced to attachment, so an uploaded .html/.svg cannot execute
                // on our origin with the viewer's session.
                'Content-Disposition' => HeaderUtils::makeDisposition(
                    DocumentStorageService::isInlineSafe($document->path)
                        ? HeaderUtils::DISPOSITION_INLINE
                        : HeaderUtils::DISPOSITION_ATTACHMENT,
                    $friendly,
                    str_replace('%', '', Str::ascii($friendly))
                ),
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-cache, no-store, must-revalidate',
            ]));
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            // No such academy document — a genuine 404, not a server error.
            abort(404, 'Documento não encontrado.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            // Let genuine 403/404 responses through instead of masking them as 500.
            throw $e;
        } catch (\Exception $e) {
            \Log::error('Academy document view error: ' . $e->getMessage(), [
                'document_id' => $id,
                'user_id' => Auth::id(),
                'trace' => $e->getTraceAsString()
            ]);
            abort(500, 'Erro ao visualizar o documento. Por favor, tente novamente.');
        }
    }

    public function download($id)
    {
        $user = Auth::user();
        $document = Document::where('academy_specific', true)
            ->with('assignedUsers')
            ->findOrFail($id);

        // See view(): candidate identity documents are refused here so they are
        // served only through the scoped documents.download path, never this one.
        if ($document->candidate_id !== null) {
            abort(403, 'Não tem permissão para descarregar este documento.');
        }

        // Check access: top management sees all; Academy Director only sees assigned + formandos/formadores; others only if assigned
        $isTopManagement = $user->hasAnyRole(['CEO', 'SuperAdmin', 'OperationsDirector', 'NationalCoordinator', 'Coordinator', 'NorthCoordinator', 'SouthCoordinator', 'AdministrativeCoordinator']);
        $isAcademyDirectorOnly = $user->hasRole('AcademyDirector') && !$isTopManagement;
        $hasAccess = $isTopManagement
            || ($isAcademyDirectorOnly && $this->academyDirectorCanAccessDocument($document, $user))
            || $document->assignedUsers->contains('id', $user->id)
            || ($user->hasRole('Trainee') && $this->traineeCanAccessDocument($document));

        if (!$hasAccess) {
            abort(403, 'Não tem permissão para descarregar este documento.');
        }

        // If it's an external link, redirect to the URL
        // LF-100495 (auditoria #39): só para http(s), como no view().
        if (!$document->path && $document->url) {
            abort_unless(self::isWebUrl($document->url), 404, 'Documento não encontrado.');
            return redirect($document->url);
        }

        $disk = DocumentStorageService::diskFor($document->path);
        if (!$disk) {
            abort(404, 'Documento não encontrado.');
        }

        return \App\Support\NoStore::apply(Storage::disk($disk)->download($document->path, $this->friendlyDownloadName($document)));
    }

    /**
     * Documento de biblioteca visível a qualquer formando: pertence à
     * biblioteca da academia (não é de um candidato) e é para o perfil
     * "Trainee" ou para "Todos" (assigned_role null). Documentos atribuídos
     * diretamente ao utilizador já passam pelo check de assignedUsers.
     */
    private function traineeCanAccessDocument(Document $document): bool
    {
        return $document->candidate_id === null
            && ($document->assigned_role === 'Trainee' || self::isVisibleToAllAcademy($document));
    }

    /**
     * LF-100495 (auditoria #12): assigned_role null tem dois sentidos. Os
     * formulários limpam o «Visível para» quando se escolhem utilizadores, e o
     * null passa a querer dizer «só os escolhidos». Por isso null só é «Todos da
     * Academia» quando o documento não tem utilizadores atribuídos.
     */
    private static function isVisibleToAllAcademy(Document $document): bool
    {
        return $document->assigned_role === null && $document->assignedUsers->isEmpty();
    }

    /** LF-100495: o mesmo predicado, em query. */
    private static function visibleToAllAcademy($query)
    {
        return $query->whereNull('assigned_role')->whereDoesntHave('assignedUsers');
    }

    /** LF-100495 (auditoria #39): um link externo só é servido se for http(s). */
    private static function isWebUrl(?string $url): bool
    {
        return is_string($url) && preg_match('#^https?://#i', $url) === 1;
    }

    /**
     * Build the user-facing filename: `$document->name` plus the on-disk
     * extension if the name doesn't already carry one.
     */
    private function friendlyDownloadName(Document $document): string
    {
        $extension = pathinfo($document->path, PATHINFO_EXTENSION);
        $name = $document->name ?: pathinfo($document->path, PATHINFO_FILENAME);
        if ($extension && !str_ends_with(strtolower($name), '.' . strtolower($extension))) {
            $name .= '.' . $extension;
        }
        return $name;
    }

    public function destroy($id)
    {
        $user = Auth::user();
        $document = Document::where('academy_specific', true)->findOrFail($id);

        // Check permissions: AcademyDirector/top management OR Trainer who created the document
        $isAcademyDirector = $user->hasRole(['AcademyDirector', 'CEO', 'SuperAdmin']);
        $isTrainer = $user->hasRole('Trainer');
        $isCreator = $document->created_by === $user->id;

        if (!$isAcademyDirector && !($isTrainer && $isCreator)) {
            abort(403, 'Não tem permissão para eliminar este documento.');
        }

        $isTrainerContext = $isTrainer && !$isAcademyDirector;

        // Delete the file from storage (either disk — legacy rows are public)
        DocumentStorageService::deleteFile($document->path);

        // Remove user associations
        $document->assignedUsers()->detach();

        // Delete the document record
        $document->delete();

        // Redirect to appropriate index based on context
        $redirectRoute = $isTrainerContext ? 'academy.trainer.documents.index' : 'academy.documents.index';
        return redirect()->route($redirectRoute)->with('success', 'Documento eliminado com sucesso.');
    }

    /**
     * "Documentos" da Área do Formando — biblioteca por categoria (XD:
     * Formações / Formação de Diretor / Marketing / Carrosseis / …).
     *
     * Visíveis para o formando: documentos da biblioteca da academia
     * (candidate_id null) com perfil "Trainee" ou "Todos" (assigned_role
     * null), mais os documentos atribuídos diretamente a ele (ex.: diplomas).
     */
    public function traineeDocuments()
    {
        $user = Auth::user();

        $documents = Document::where('academy_specific', true)
            ->where(function ($q) use ($user) {
                $q->whereHas('assignedUsers', function ($subQ) use ($user) {
                    $subQ->where('users.id', $user->id);
                })
                ->orWhere(function ($subQ) {
                    $subQ->whereNull('candidate_id')
                        ->where(function ($roleQ) {
                            $roleQ->where('assigned_role', 'Trainee')
                                // LF-100495 (auditoria #12): null sem utilizadores atribuídos.
                                ->orWhere(fn ($all) => self::visibleToAllAcademy($all));
                        });
                });
            })
            ->with('creator:id,name')
            ->orderBy('created_at', 'desc')
            ->get();

        return Inertia::render('Academy/Trainee/Documents', [
            'documents' => $documents,
            'categories' => $this->categories,
        ]);
    }

    /**
     * Trainer index - shows documents for their classes
     */
    public function trainerIndex(Request $request)
    {
        $user = Auth::user();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();

        if (!$trainer) {
            return redirect()->route('homepage')->with('error', 'Não é formador.');
        }

        $trainerClassIds = AcademyClass::forTrainer($trainer->id)->pluck('id')->toArray();

        // Get trainees in trainer's classes
        $traineeUserIds = AcademyTrainee::whereHas('enrollments', function ($q) use ($trainerClassIds) {
            $q->active()->whereIn('class_id', $trainerClassIds);
        })->pluck('user_id')->toArray();

        // Only list "library" documents; exclude candidate-specific documents
        $query = Document::where('academy_specific', true)
            ->whereNull('candidate_id')
            ->where(function ($q) use ($user, $traineeUserIds) {
                // Documents assigned to trainer or to trainees in their classes
                $q->whereHas('assignedUsers', function ($subQ) use ($user, $traineeUserIds) {
                    $subQ->whereIn('users.id', array_merge([$user->id], $traineeUserIds));
                })
                // Or documents for Trainer role
                ->orWhere('assigned_role', 'Trainer')
                // Or documents visible to "Todos" (assigned_role is NULL)
                // LF-100495 (auditoria #12): só sem utilizadores atribuídos.
                ->orWhere(fn ($all) => self::visibleToAllAcademy($all));
            })
            ->with(self::listRelations());

        // Filter by category
        if ($request->has('category') && $request->category) {
            $query->where('category', $request->category);
        }

        // Filter by assigned role (Visível para)
        if ($request->has('assigned_role') && $request->assigned_role) {
            $query->where('assigned_role', $request->assigned_role);
        }

        // Filter by assigned user
        if ($request->has('assigned_user') && $request->assigned_user) {
            $query->whereHas('assignedUsers', function ($q) use ($request) {
                $q->where('users.id', $request->assigned_user);
            });
        }

        $documents = $query->orderBy('created_at', 'desc')->get();

        // Get only trainees in their classes
        $academyUsers = AcademyTrainee::whereHas('enrollments', function ($q) use ($trainerClassIds) {
            $q->active()->whereIn('class_id', $trainerClassIds);
        })->with('user')->get()->map(function ($trainee) {
            return [
                'id' => $trainee->user_id,
                'name' => $trainee->user?->name ?? 'N/A',
                'type' => 'trainee',
            ];
        })->values();

        return Inertia::render('Academy/Documents/Index', [
            'documents' => $documents,
            'categories' => $this->categories,
            'filters' => $request->only(['category', 'assigned_role', 'assigned_user']),
            'academyUsers' => $academyUsers,
            'isTrainer' => true,
        ]);
    }

    /**
     * Trainer create page
     */
    public function trainerCreate()
    {
        $user = Auth::user();
        $trainer = AcademyTrainer::where('user_id', $user->id)->first();

        if (!$trainer) {
            return redirect()->route('homepage')->with('error', 'Não é formador.');
        }

        $trainerClassIds = AcademyClass::forTrainer($trainer->id)->pluck('id')->toArray();

        $academyUsers = AcademyTrainee::whereHas('enrollments', function ($q) use ($trainerClassIds) {
            $q->active()->whereIn('class_id', $trainerClassIds);
        })->with('user')->get()->map(function ($trainee) {
            return [
                'id' => $trainee->user_id,
                'name' => $trainee->user?->name ?? 'N/A',
                'type' => 'trainee',
            ];
        })->values();

        return Inertia::render('Academy/Documents/Create', [
            'categories' => $this->categories,
            'academyUsers' => $academyUsers,
            'isTrainer' => true,
        ]);
    }
}

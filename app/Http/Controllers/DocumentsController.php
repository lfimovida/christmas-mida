<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\User;
use App\Services\DocumentStorageService;
use App\Support\IdentityDocumentAccess;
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
    private const MISSING_FILE_MESSAGE = 'Este documento já não tem ficheiro disponível. Contacte o suporte.';

    private const PURGED_FILE_MESSAGE = 'Este documento foi removido ao abrigo do RGPD.';

    // Same wording as AcademyConsultantContractService's unreadable-file error.
    private const UNREADABLE_FILE_MESSAGE = 'Não foi possível abrir o ficheiro neste momento. Foi registado um erro; tente novamente mais tarde ou contacte o suporte.';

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
                'url' => $doc->viewUrl(),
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
     * insured person, commission receipt, candidate, trainee or salary payment,
     * and anything flagged sensitive — those are personal documents that belong
     * behind their own screens, not in the flat, name-searchable "Documentos"
     * area (LF-251 security). Same person-tied set findPubliclyServableDocument()
     * refuses.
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
            ->whereNull('commission_id')
            ->whereNull('candidate_id')
            ->whereNull('trainee_id')
            ->whereNull('salary_payment_id')
            // Os ficheiros de um processo imobiliário (o marketing não é
            // sensível) também vivem no ecrã do processo, não na biblioteca.
            ->whereNull('real_estate_process_id')
            ->where('is_sensitive', false);
    }

    /**
     * Resolve whether the given authenticated user can access this document.
     * Layered rules so the same endpoint serves library docs, proposal-attached
     * docs, and holder-attached docs without needing context-specific routes.
     */
    private function canAccessDocument(Document $document, ?\App\Models\User $user): bool
    {
        // LF-100415: o Cartão de Cidadão de um cliente abre-se também pelo
        // CCDocumentController, e as duas portas passaram a ter UMA regra
        // (decisão do André, 29/09/2026): a de IdentityDocumentAccess, e só
        // ela. Os atalhos de baixo não a alargam (is_public, $isAdmin,
        // assignedUsers — por eles o Diretor de Operações lia o CC que a outra
        // porta lhe recusava) nem a apertam (o is_interno do
        // userCanSeeProposal — a caixa do pagamento de salário deixou de
        // decidir o acesso ao CC; é por cargo).
        if ($this->isClientIdentityDocument($document)) {
            return $user !== null
                && IdentityDocumentAccess::allows($user, $this->documentProposal($document));
        }

        // LF-1482 (revisão do #816): o CC e a Ficha BCFT dos intervenientes de
        // um processo de imobiliário seguem a regra do PROCESSO, e só ela, como
        // o CC do crédito acima. Os atalhos de baixo ($isAdmin, assignedUsers,
        // is_public) davam-nos ao Coordenador Administrativo que não vê o
        // processo (OWN_ONLY_ROLES no imobiliário).
        if ($this->isRealEstateClientDocument($document)) {
            return $user !== null && $this->userSeesRealEstateProcess($user, (int) $document->real_estate_process_id);
        }

        return $this->canAccessDocumentByItsOwnRules($document, $user);
    }

    /** Um documento de um interveniente de um processo de imobiliário (LF-1482). */
    private function isRealEstateClientDocument(Document $document): bool
    {
        return $document->real_estate_process_id !== null
            && \App\Models\RealEstateProcess::clientDocumentKind($document->document_type) !== null;
    }

    /** O mesmo âmbito das listas e do detalhe dos processos de imobiliário. */
    private function userSeesRealEstateProcess(\App\Models\User $user, int $processId): bool
    {
        return $user->hasAnyRole(\App\Models\RealEstateProcess::allowedRoles())
            && \App\Models\RealEstateProcess::query()->visibleTo($user)->whereKey($processId)->exists();
    }

    /**
     * Um documento de identidade de um cliente de uma proposta — o que o
     * CCDocumentController também serve. O CC de um candidato da Academia
     * (candidate_id) não é: esse segue as regras próprias desta porta.
     */
    /** LF-100733: recibos de comissões e de vencimentos (vivem nos seus pagamentos). */
    private const PAY_RECEIPT_TYPES = ['commission_receipt', 'salary_receipt'];

    private function isPayReceiptDocument(Document $document): bool
    {
        // O tipo e a ligação nascem juntos (DocumentStorageService); a ligação
        // cobre uma linha que tenha perdido o tipo.
        return in_array($document->document_type, self::PAY_RECEIPT_TYPES, true)
            || $document->commission_id !== null
            || $document->salary_payment_id !== null;
    }

    private function isClientIdentityDocument(Document $document): bool
    {
        return IdentityDocumentAccess::isIdentityDocument($document)
            // insured_person_id conta para o predicado mas não resolve
            // proposta (nunca resolveu nesta porta): um CC só com esse vínculo
            // fica recusado, como no CCDocumentController.
            && ($document->proposal_id
                || $document->account_holder_id
                || $document->policyholder_id
                || $document->insured_person_id);
    }

    /** A proposta do documento: diretamente ou através do titular. */
    private function documentProposal(Document $document): ?\App\Models\Proposal
    {
        $proposal = $document->proposal_id ? \App\Models\Proposal::find($document->proposal_id) : null;
        if (!$proposal && $document->account_holder_id) {
            $holder = \App\Models\AccountHolder::find($document->account_holder_id);
            $proposal = $holder?->fundingProposal?->proposal;
        }
        if (!$proposal && $document->policyholder_id) {
            $holder = \App\Models\Policyholder::find($document->policyholder_id);
            $proposal = $holder?->insuranceProposal?->proposal;
        }

        return $proposal;
    }

    private function canAccessDocumentByItsOwnRules(Document $document, ?\App\Models\User $user): bool
    {
        if ($document->is_public) return true;
        if (!$user) return false;

        $isAdmin = $user->hasAnyRole(['CEO', 'SuperAdmin', 'OperationsDirector', 'AdministrativeCoordinator']);
        if ($isAdmin) return true;

        if ($document->assignedUsers->contains('id', $user->id)) return true;

        // A house's own documents (caderneta, certidões) belong to whoever
        // manages imóveis — the same roles HousingManagementAccess lets into
        // /admin/imoveis, where Houses/Edit.jsx already links at this route.
        // Until now they reached those files through /storage/; with the public
        // disk gone this branch is the only way in.
        // LF-100348: a gestão vê os de todas as casas; um Agente Imobiliário
        // só os das SUAS casas (a mesma regra da HousePolicy). Antes qualquer
        // agente lia a caderneta da casa de outro agente pelo id.
        if ($document->house_id) {
            if (\App\Policies\HousePolicy::isManager($user)) return true;

            $house = $document->house()->withTrashed()->first();
            if ($house && \App\Policies\HousePolicy::isOwningAgent($user, $house)) return true;
        }

        // O contrato de angariação (e, mais tarde, os documentos do imóvel) de
        // um processo de imobiliário (LF-1166): quem vê o processo vê o
        // ficheiro — o mesmo scope que serve as listas e o detalhe.
        if ($document->real_estate_process_id) {
            return $user->hasAnyRole(\App\Models\RealEstateProcess::allowedRoles())
                && \App\Models\RealEstateProcess::query()->visibleTo($user)
                    ->whereKey($document->real_estate_process_id)
                    ->exists();
        }

        // Documents attached to an academy candidate (CC, certidão de registo
        // criminal, IBAN…). These moved to the private disk (LF-100089 / Package
        // U), so this endpoint is now the only way to read them. Gated on the
        // SCOPED `viewDocuments` ability — NOT the all-candidates list `view` —
        // so a director-tier user can only read the documents of a candidate they
        // actually have a relationship to (manager, owner, or scoped director),
        // never anyone's certidão de registo criminal by enumerating ids. The
        // ability covers AcademyDirector/CEO/SuperAdmin unscoped, so it is a
        // superset of the role check main used here.
        if ($document->candidate_id) {
            $candidate = \App\Models\AcademyCandidate::find($document->candidate_id);
            if ($candidate && $user->can('viewDocuments', $candidate)) return true;
        }

        // Documents attached to a Proposal (insurance or funding) — anyone who
        // can see the proposal can see its docs.
        $proposal = $this->documentProposal($document);
        if ($proposal && $this->userCanSeeProposal($proposal, $user)) return true;

        return false;
    }

    /**
     * Os documentos (não-identidade) de uma proposta, pela porta genérica.
     *
     * LF-100446: num processo de CRÉDITO a regra é a do detalhe, e só ela —
     * ProcessManagementAccess::canViewDocuments, por cargo e relação ao
     * processo, sem o is_interno (decisão do André de 05/10/2026, a extensão
     * da decisão 3 da LF-100415). Antes esta porta tinha a sua própria versão
     * (is_interno + criador/responsável/equipa) e as duas discordavam: um
     * TeamDirector interno abria aqui os recibos do processo de um consultor
     * seu, que o detalhe e o CC lhe recusam.
     *
     * Nos SEGUROS fica a regra de sempre (LF-253) — fora do âmbito da
     * LF-100446, que é o processo de crédito.
     */
    private function userCanSeeProposal(\App\Models\Proposal $proposal, \App\Models\User $user): bool
    {
        if ((int) $proposal->business_sector_id === \App\Support\IdentityDocumentAccess::CREDIT_SECTOR_ID) {
            return \App\Support\ProcessManagementAccess::canViewDocuments($user, $proposal);
        }

        // These two see every proposal in the system.
        if ($user->hasAnyRole(['CreditManager', 'CEO'])) {
            return true;
        }

        // Gestor(a) de Crédito, strictly on a process of hers.
        if ($user->hasRole('CreditTeamManager') && $this->proposalAssignedToGc($proposal, $user)) {
            return true;
        }

        // Ahead of the is_interno gate on purpose (#191 review, MEDIUM-1).
        // `is_interno` was added with ->default(false) and never backfilled, so
        // an OD/FD whose box was never ticked would lose every process document
        // on deploy — including the commission-receipt flow.
        if ($user->hasAnyRole(['OperationsDirector', 'FinancialDirector'])) {
            return true;
        }

        // LF-253: client documentation is internal-only.
        if (!$user->is_interno) {
            return false;
        }

        // Internal still needs a relationship to this proposal.
        if ($proposal->creator_id === $user->id || $proposal->assigned_id === $user->id) {
            return true;
        }
        // LF-100264: só serve view() e download() — é VER, com a equipa de ver.
        $teamMemberIds = $user->getTeamViewScope()->pluck('id')->toArray();
        return in_array($proposal->creator_id, $teamMemberIds, true)
            || in_array($proposal->assigned_id, $teamMemberIds, true);
    }

    /**
     * Same assignment rule as ProcessManagementController::proposalAssignedToGc
     * (LF-148): assigned to her as case manager, or one of her own.
     */
    private function proposalAssignedToGc(\App\Models\Proposal $proposal, \App\Models\User $gc): bool
    {
        return (int) $proposal->credit_manager_id === (int) $gc->id
            || (int) $proposal->creator_id === (int) $gc->id
            || ($proposal->assigned_id && (int) $proposal->assigned_id === (int) $gc->id);
    }

    /**
     * View a document inline (for preview)
     */
    public function view($id)
    {
        // Fora do try: um id que já não existe (contrato substituído, documento
        // apagado) é um 404, não o 500 em que o catch genérico o transformava.
        $document = Document::with('assignedUsers')->findOrFail($id);

        try {
            $user = Auth::user();

            if (!$this->canAccessDocument($document, $user)) {
                abort(403, 'Não tem permissão para visualizar este documento.');
            }

            if ($this->fileIsUnreadable($document)) {
                return $this->fileUnavailable(self::UNREADABLE_FILE_MESSAGE, 500);
            }

            // Sensitive documents (identity docs + client-submitted required
            // documents) are encrypted — decrypt and stream them inline.
            if ($document->encrypted && DocumentStorageService::diskFor($document->path)) {
                $fileData = DocumentStorageService::getFileStream($document);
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

            // Everything else is stored as-is on the private disk (public for
            // rows predating documents:move-to-private) and served from the
            // filesystem — the authorization above is what gates it.
            // Filename includes the extension so a "Save As" from the browser
            // preview keeps it, and the UTF-8 fallback covers accented names.
            $filePath = DocumentStorageService::absolutePath($document);
            if ($filePath) {
                return response()->file($filePath, [
                    'Content-Type' => DocumentStorageService::mimeFor($document),
                    'Content-Disposition' => $this->inlineDisposition($document),
                    'X-Content-Type-Options' => 'nosniff',
                    'Cache-Control' => 'private, no-cache, no-store, must-revalidate',
                ]);
            }

            return $this->fileMissing($document);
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
        // Fora do try: um id que já não existe (contrato substituído, documento
        // apagado) é um 404, não o 500 em que o catch genérico o transformava.
        $document = Document::with('assignedUsers')->findOrFail($id);

        try {
            $user = Auth::user();

            if (!$this->canAccessDocument($document, $user)) {
                abort(403, 'Não tem permissão para descarregar este documento.');
            }

            if ($this->fileIsUnreadable($document)) {
                return $this->fileUnavailable(self::UNREADABLE_FILE_MESSAGE, 500);
            }

            // Sensitive documents are encrypted — decrypt and stream them as a
            // download.
            if ($document->encrypted && DocumentStorageService::diskFor($document->path)) {
                $fileData = DocumentStorageService::getFileStream($document);
                return \App\Support\NoStore::apply(response()->streamDownload(function () use ($fileData) {
                    echo $fileData['contents'];
                }, $this->friendlyDownloadName($document), [
                    'Content-Type' => $fileData['mime_type'],
                ]));
            }

            // Everything else is served straight off whichever disk holds it.
            $disk = DocumentStorageService::diskFor($document->path);
            if ($disk) {
                return \App\Support\NoStore::apply(Storage::disk($disk)->download($document->path, $this->friendlyDownloadName($document)));
            }

            return $this->fileMissing($document);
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
        // LF-100415: os documentos de identidade dos clientes não são peças da
        // biblioteca e não se gerem aqui — ver findManageableDocument().
        // O mesmo predicado de isClientIdentityDocument(), em SQL. Os
        // whereNotNull não são decoração: sem eles uma coluna NULL faz o seu
        // ramo dar NULL em vez de FALSE, o NOT de (NULL e verdadeiro) é NULL e
        // a linha desaparece — p. ex. um recibo de vencimento de um processo
        // (proposal_id preenchido, document_type e identity_document_type NULL).
        $query = Document::with(['creator', 'assignedUsers'])
            ->whereNull('candidate_id')
            ->whereNot(fn ($q) => $q
                ->where(fn ($t) => $t
                    ->where(fn ($c) => $c->whereNotNull('document_type')->where('document_type', 'cc'))
                    ->orWhere(fn ($c) => $c->whereNotNull('identity_document_type')
                        ->whereIn('identity_document_type', \App\Enums\IdentityDocumentTypeEnum::values()))
                    ->orWhere(fn ($c) => $c->whereNotNull('funding_required_document_id')
                        ->whereIn('funding_required_document_id', IdentityDocumentAccess::ccSlotIdsQuery())))
                ->where(fn ($l) => $l->whereNotNull('proposal_id')
                    ->orWhereNotNull('account_holder_id')
                    ->orWhereNotNull('policyholder_id')
                    ->orWhereNotNull('insured_person_id')));

        // LF-1482: os documentos dos intervenientes do imobiliário (CC, Ficha
        // BCFT) também não — vivem no processo, com a regra dele. O whereNull
        // pela mesma razão de cima: document_type NULL não pode esconder a linha.
        $query->where(fn ($q) => $q->whereNull('real_estate_process_id')
            ->orWhereNull('document_type')
            ->orWhereNotIn('document_type', array_values(\App\Models\RealEstateProcess::CLIENT_DOCUMENT_TYPES)));

        // LF-100733: nem os recibos de comissões e de vencimentos.
        $query->where(fn ($q) => $q->whereNull('document_type')
            ->orWhereNotIn('document_type', self::PAY_RECEIPT_TYPES))
            ->whereNull('commission_id')
            ->whereNull('salary_payment_id');

        // Filter by user if requested
        if ($request->has('user_id') && $request->user_id) {
            $query->whereHas('assignedUsers', function ($q) use ($request) {
                $q->where('users.id', $request->user_id);
            });
        }

        // LF-100369 G8 — pesquisa por nome e paginação no servidor. Eram 2 051
        // documentos numa só página (1,2 MB de HTML, 4 112 botões).
        $search = trim((string) $request->input('q', ''));
        if ($search !== '') {
            $query->where('name', 'like', '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%');
        }

        $documents = $query->orderBy('created_at', 'desc')->paginate(25)->withQueryString();

        // Get all users for filter dropdown
        $users = User::orderBy('name')->get(['id', 'name']);

        $formattedDocuments = $documents->getCollection()->map(function ($doc) {
            return [
                'id' => $doc->id,
                'name' => $doc->name,
                'path' => $doc->path,
                'size' => $doc->size,
                'url' => $doc->viewUrl(),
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
            'documents' => $formattedDocuments->values(),
            'users' => $users,
            'pagination' => [
                'current_page' => $documents->currentPage(),
                'last_page' => $documents->lastPage(),
                'total' => $documents->total(),
                'prev_url' => $documents->previousPageUrl(),
                'next_url' => $documents->nextPageUrl(),
            ],
            'filters' => ['q' => $search, 'user_id' => $request->input('user_id')],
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

        // Private disk (LF-100089): the library holds client and staff documents,
        // and on the public disk every one of them was readable at
        // /storage/documents/{hash}.pdf with no login. Reads go through
        // view()/download() below, which authorize first.
        $path = DocumentStorageService::storePersonalFile($file, 'documents');

        $document = Document::create([
            'name' => $validated['name'] ?? $file->getClientOriginalName(),
            'path' => $path,
            'size' => $fileSize,
            // No absolute URL is persisted any more: the file is not web-served,
            // and payloads emit the authenticated route instead.
            'url' => null,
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
        $document = $this->findManageableDocument($id, ['assignedUsers'], false);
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
                'url' => $document->viewUrl(),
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
        $document = $this->findManageableDocument($id, [], false);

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
            // Delete old file (from either disk — pre-LF-100089 rows are public)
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

            $document->path = DocumentStorageService::storePersonalFile($file, 'documents');
            $document->url = null;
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
        $document = $this->findManageableDocument($id);

        // Delete file (from either disk — pre-LF-100089 rows are public)
        DocumentStorageService::deleteFile($document->path);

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
        $document = $this->findManageableDocument($id, [], false);

        $validated = $request->validate([
            'user_ids' => 'required|array',
            'user_ids.*' => 'exists:users,id',
        ]);

        $document->assignedUsers()->sync($validated['user_ids']);

        return redirect()->back()->with('success', 'Utilizadores atribuídos com sucesso.');
    }

    /**
     * O documento que a gestão da biblioteca (admin/documentos: editar,
     * atualizar, eliminar, atribuir) pode tocar.
     *
     * LF-100415: estas rotas liam QUALQUER linha da tabela documents por id. O
     * Diretor de Operações — a quem as duas portas recusam o Cartão de Cidadão
     * de um cliente — podia apagá-lo, trocar-lhe o ficheiro, ou atribuí-lo a
     * qualquer utilizador, e essa atribuição (assignedUsers) abria-o depois pela
     * rota genérica. Um documento de identidade de proposta é 404 aqui para
     * todos: vive no processo, com a regra de IdentityDocumentAccess.
     */
    private function findManageableDocument($id, array $with = [], bool $allowCandidate = true): Document
    {
        $document = Document::with($with)->findOrFail($id);

        // LF-100129: a candidate's file (CC, certidão, IBAN) is stored encrypted and
        // is managed on the candidate page. Replacing it here would write clear
        // bytes under an encrypted=1 row (documents.view then 500s). Delete stays
        // allowed (the candidate page itself deletes through documents.destroy).
        if (!$allowCandidate && $document->candidate_id !== null) {
            abort(404);
        }

        if ($this->isClientIdentityDocument($document)) {
            abort(404);
        }

        // LF-1482: nem o CC / a Ficha BCFT de um interveniente do imobiliário.
        // Atribuí-lo abria-o pela rota genérica (assignedUsers), e trocar-lhe o
        // ficheiro escrevia bytes em claro numa linha encrypted=1. Remove-se no
        // processo, que deixa a nota.
        if ($this->isRealEstateClientDocument($document)) {
            abort(404);
        }

        // LF-100733: o recibo de uma comissão ou de um vencimento também não é
        // peça da biblioteca. Apagá-lo aqui deixava commission_receipts a
        // apontar para nada, sem repor o estado, e passava por cima da regra
        // do próprio recibo (o dono, DF ou CEO; nunca numa comissão paga,
        // LF-100679 / LF-100421). Gere-se na página das comissões/vencimentos.
        if ($this->isPayReceiptDocument($document)) {
            abort(404);
        }

        return $document;
    }

    /**
     * View a publicly-flagged document inline. No auth required, but only
     * documents marked is_public=true are served — anything else 404s.
     */
    public function publicView($id)
    {
        $document = $this->findPubliclyServableDocument($id);
        $this->abortIfUnreadable($document);
        // is_public is the authorization; the file itself sits on the private
        // disk (LF-100089) and is streamed from here, so an imóvel's public
        // brochure keeps working while its non-public siblings in the same
        // folder are no longer reachable by URL.
        $filePath = DocumentStorageService::absolutePath($document);
        if (!$filePath) {
            abort(404, 'Ficheiro não encontrado.');
        }
        return response()->file($filePath, [
            'Content-Type' => DocumentStorageService::mimeFor($document),
            'Content-Disposition' => $this->inlineDisposition($document),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-cache, no-store, must-revalidate',
        ]);
    }

    /**
     * Force-download a publicly-flagged document with the friendly name.
     */
    public function publicDownload($id)
    {
        $document = $this->findPubliclyServableDocument($id);
        $this->abortIfUnreadable($document);
        $disk = DocumentStorageService::diskFor($document->path);
        if (!$disk) {
            abort(404, 'Ficheiro não encontrado.');
        }
        return \App\Support\NoStore::apply(Storage::disk($disk)->download($document->path, $this->friendlyDownloadName($document)));
    }

    /**
     * The document behind a token-free public URL, or 404.
     *
     * `is_public` is a flag on a table that also holds cartões de cidadão,
     * certidões de registo criminal, recibos de vencimento and commission
     * receipts. One mis-set flag on any of those would publish it to the open
     * internet, so the flag alone is not enough to earn a token-free route:
     * only the kinds of document that are MEANT to be published this way — an
     * imóvel's brochure — are servable here. Everything attached to a person or
     * a process is refused whatever its flag says.
     */
    private function findPubliclyServableDocument($id): Document
    {
        $document = Document::findOrFail($id);

        $publishable = $document->is_public
            && $document->house_id                  // an imóvel's own document
            && !$document->encrypted                // never a sensitive document
            && !$document->is_sensitive
            && !$document->proposal_id              // never tied to a process
            && !$document->account_holder_id
            && !$document->policyholder_id
            && !$document->insured_person_id
            && !$document->candidate_id             // never a candidate's file
            && !$document->commission_id
            && !$document->salary_payment_id
            && !$document->academy_specific;

        if (!$publishable) {
            abort(404);
        }

        return $document;
    }

    /**
     * Build the Content-Disposition header for a preview. Uses the friendly name
     * plus an ASCII fallback (so accented names don't blow up Symfony's strict
     * ASCII check on the `filename=` parameter).
     *
     * Only the previewable types are served `inline`. The library accepts any
     * extension, and an .html or .svg rendered inline runs on our own origin
     * with the viewer's session — so anything else is forced to `attachment`.
     */
    private function inlineDisposition(Document $document): string
    {
        $name = $this->friendlyDownloadName($document);
        return HeaderUtils::makeDisposition(
            DocumentStorageService::isInlineSafe($document->path)
                ? HeaderUtils::DISPOSITION_INLINE
                : HeaderUtils::DISPOSITION_ATTACHMENT,
            $name,
            str_replace('%', '', Str::ascii($name))
        );
    }

    /**
     * The public routes have no screen to go back to: an unreadable file stays
     * the logged 500 there.
     */
    private function abortIfUnreadable(Document $document): void
    {
        if ($this->fileIsUnreadable($document)) {
            abort(500, self::UNREADABLE_FILE_MESSAGE);
        }
    }

    /**
     * A file the web user cannot read (typically written by root through
     * artisan, or inside a root-owned 0700 folder where exists() says false)
     * failed after this controller's try/catch: view as a logged 500, download
     * and the public routes as a 200 dying mid-stream. A missing file is not
     * this case (false); an existing-but-unreadable one is logged (ids and mode
     * only, never the name) and true.
     */
    private function fileIsUnreadable(Document $document): bool
    {
        if (!$document->path) {
            return false;
        }

        $disk = DocumentStorageService::diskFor($document->path);
        if ($disk) {
            $target = Storage::disk($disk)->path($document->path);
        } else {
            // exists() is false both for a missing file and for one behind a
            // folder the web user cannot enter: only the second is our problem.
            $target = dirname(Storage::disk(DocumentStorageService::DISK)->path($document->path));
            if (!is_dir($target)) {
                return false;
            }
        }

        if ($this->isReadableFile($target)) {
            return false;
        }

        Log::error('Document file exists but is not readable by the web user', [
            'document_id' => $document->id,
            'user_id' => Auth::id(),
            'mode' => substr(sprintf('%o', @fileperms($target) ?: 0), -4),
            'owner_uid' => @fileowner($target),
            'process_uid' => function_exists('posix_geteuid') ? posix_geteuid() : null,
        ]);

        return true;
    }

    /**
     * LF-100575: the row exists, the user may open it, but its file is gone.
     * Logged by id (never the name or path) so the team learns which file to
     * restore; the user gets a notice instead of a page that reads like a
     * permissions problem. A row the RGPD withdrawal purged has no file on
     * purpose: nothing to restore, so it is said and not logged.
     */
    private function fileMissing(Document $document)
    {
        if ($document->purged_at) {
            return $this->fileUnavailable(self::PURGED_FILE_MESSAGE, 404);
        }

        Log::warning('Document file is missing', [
            'document_id' => $document->id,
            'user_id' => Auth::id(),
        ]);

        return $this->fileUnavailable(self::MISSING_FILE_MESSAGE, 404);
    }

    /**
     * Answer a file that cannot be served where the user asked for it. A click
     * on one of these plain links is a page navigation whose Referer is the
     * screen holding the link: back there with the notice as a flash toast.
     * With no Referer (a new tab opened with rel=noreferrer, a typed URL) there
     * is no screen to go back to: the app's error page says it. A preview
     * (iframe, image) would render a redirect, the whole app, inside the frame,
     * and a browser that sends no Sec-Fetch-Dest may be such a preview: those
     * get the sentence alone with the error status. The session's previous URL
     * is deliberately not a fallback: it can be another document's preview or
     * download.
     */
    private function fileUnavailable(string $message, int $status)
    {
        $request = request();
        $isPage = $request->header('Sec-Fetch-Dest') === 'document';
        $referer = $request->headers->get('referer');

        if ($isPage && $referer
            && $referer !== $request->fullUrl()
            && parse_url($referer, PHP_URL_HOST) === $request->getHost()) {
            return redirect()->to($referer)->with('error', $message);
        }

        if ($isPage) {
            // No screen to go back to (new tab, typed URL): the app's own error
            // page, with its way home.
            return response()->view('errors.generic', [
                'status' => $status,
                'title' => 'Ficheiro indisponível',
                'message' => $message,
            ], $status);
        }

        return response(
            '<!DOCTYPE html><html lang="pt-PT"><head><meta charset="utf-8">'
                . '<meta name="viewport" content="width=device-width, initial-scale=1"></head>'
                . '<body style="margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
                . 'padding:1rem;box-sizing:border-box;font-family:system-ui,sans-serif;color:#525252;text-align:center">'
                . '<p style="margin:0">' . e($message) . '</p></body></html>',
            $status,
            [
                'Content-Type' => 'text/html; charset=UTF-8',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-cache, no-store, must-revalidate',
            ]
        );
    }

    /** Separado para os testes (como root, is_readable() é sempre verdadeiro). */
    protected function isReadableFile(string $absolutePath): bool
    {
        return is_readable($absolutePath);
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

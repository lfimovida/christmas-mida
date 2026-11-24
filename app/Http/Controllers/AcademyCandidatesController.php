<?php

namespace App\Http\Controllers;

use App\Models\AcademyCandidate;
use App\Models\AcademyEmailHistory;
use App\Models\CandidateNote;
use App\Models\Document;
use App\Models\User;
use App\Policies\AcademyCandidatePolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use App\Services\DocumentStorageService;
use App\Services\PdfCompressionService;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class AcademyCandidatesController extends Controller
{
    /**
     * Cargos para os quais o utilizador pode recrutar (LF-1398: só para baixo).
     * Quando há um candidato, o cargo já guardado continua aceite mesmo que
     * esteja fora do nível do editor — senão um DE não conseguia editar a morada
     * de um candidato a DDJ que a Academia lhe entregou.
     */
    private function allowedTargetRoles(User $user, ?AcademyCandidate $candidate = null): array
    {
        $allowed = app(AcademyCandidatePolicy::class)->allowedTargetRoles($user);

        if ($candidate && $candidate->cargo_pretendido && ! in_array($candidate->cargo_pretendido, $allowed, true)) {
            $allowed[] = $candidate->cargo_pretendido;
        }

        return $allowed;
    }

    private function targetRoleRule(array $allowed): array
    {
        return ['nullable', 'string', Rule::in($allowed)];
    }

    private function targetRoleMessage(array $allowed): string
    {
        if ($allowed === []) {
            return 'O seu nível não permite indicar um cargo pretendido.';
        }

        return 'Ao seu nível só pode recrutar para: ' . implode(', ', $allowed) . '.';
    }
    /**
     * The unscoped, act-at-any-status tier: CEO/SuperAdmin + AcademyDirector.
     * Drives the management UI (Inscrever/Recusar/Eliminar, the referrer picker).
     * All per-action authorization goes through AcademyCandidatePolicy.
     */
    private function isManager(User $user): bool
    {
        return $user->hasAnyRole(array_merge(
            AcademyCandidatePolicy::CEO_TIER,
            AcademyCandidatePolicy::ACADEMY_TIER
        ));
    }

    public function index(Request $request)
    {
        $user = Auth::user();
        Gate::authorize('viewAny', AcademyCandidate::class);

        $isManager = $this->isManager($user);

        $query = AcademyCandidate::query();

        // LF-100309 / LF-1398 — a lista mostra exatamente o que a ficha deixa
        // abrir (AcademyCandidatePolicy::view): o DE e o DDJ, por omissão, só
        // os candidatos da própria estrutura; os outros papéis, todos. A regra
        // vive na policy e a definição que a comanda em VisibilityScope.
        app(AcademyCandidatePolicy::class)->restrictListing($user, $query);

        // Filter by status - default to 'pending' if no status is provided
        $status = $request->has('status') ? $request->input('status') : 'pending';
        if ($status) {
            $query->where('status', $status);
        }

        // Search
        if ($request->has('search') && $request->search) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('nome_completo', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('contacto', 'like', "%{$search}%");
            });
        }

        $candidates = $query->orderBy('created_at', 'desc')
            ->paginate(15);

        return Inertia::render('Academy/Candidates/Index', [
            'candidates' => $candidates,
            'filters' => [
                'status' => $status,
                'search' => $request->input('search', ''),
            ],
            'isAdmin' => $isManager,
            // Everyone who reaches this list may create a candidate now, so the
            // "Criar Candidato" button is never hidden here (write scope on an
            // existing candidate is enforced on the detail page).
            'isReadOnly' => ! Gate::allows('create', AcademyCandidate::class),
        ]);
    }

    /**
     * Find candidate by email and redirect to their detail page
     */
    public function findByEmail(Request $request)
    {
        $email = $request->get('email');

        if (!$email) {
            return redirect()->route('academy.candidates.index')
                ->withErrors(['error' => 'Email não fornecido.']);
        }

        $email = Str::lower($email);
        $candidate = AcademyCandidate::where('email', $email)
            ->orderBy('created_at', 'desc')
            ->first();

        if (!$candidate) {
            return redirect()->route('academy.candidates.index')
                ->withErrors(['error' => 'Candidato não encontrado.']);
        }

        return redirect()->route('academy.candidates.show', $candidate->id);
    }

    public function show($id)
    {
        $user = Auth::user();

        // LF-100423 — só o que a ficha lê: o nome do referenciador e se já há
        // registo de formando. Antes iam os User inteiros (IBAN, NIF, telefone,
        // data de nascimento) do formando, do referenciador, do dono e de quem
        // enviou emails; o histórico de emails e o dono não são mostrados.
        $candidate = AcademyCandidate::with(['trainee:id,candidate_id,user_id,status', 'referrer:id,name'])
            ->findOrFail($id);

        Gate::authorize('view', $candidate);

        $isManager = $this->isManager($user);

        // Load documents separately to avoid schema caching issues.
        // LF-100436 — só para quem a policy deixa ver os documentos (viewDocuments:
        // um diretor com «rede inteira» lê a ficha mas não os documentos), e só as
        // colunas que a ficha lê (antes: caminhos, URL e dados de identificação).
        $canViewDocuments = Gate::allows('viewDocuments', $candidate);
        $documents = $canViewDocuments
            ? Document::where('candidate_id', $id)->get(['id', 'candidate_id', 'document_type', 'name'])
            : collect();
        $candidate->setRelation('documents', $documents);

        // Load notes
        $notes = CandidateNote::where('candidate_id', $id)
            ->with('user')
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($note) {
                return [
                    'id' => $note->id,
                    'note' => $note->note,
                    'user' => [
                        'id' => $note->user->id,
                        'name' => $note->user->name,
                    ],
                    'created_at' => $note->created_at->toISOString(),
                    'created_at_formatted' => $note->created_at->format('d-m-Y H:i'),
                ];
            });

        // Get users by role for dropdowns
        $teamDirectors = User::whereHas('roles', function($query) {
                $query->where('name', 'TeamDirector');
            })
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(function($user) {
                return ['id' => $user->id, 'name' => $user->name];
            });

        $juniorDistrictDirectors = User::whereHas('roles', function($query) {
                $query->where('name', 'JuniorDistrictDirector');
            })
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(function($user) {
                return ['id' => $user->id, 'name' => $user->name];
            });

        $coordinators = User::whereHas('roles', function($query) {
                $query->where('name', 'Coordinator');
            })
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(function($user) {
                return ['id' => $user->id, 'name' => $user->name];
            });

        // Get all users for referrer dropdown (managers only). Exclude Trainees (formandos don't refer candidates) and the candidate themselves if already registered.
        $excludeUserId = $candidate->trainee?->user_id ?? null;
        $allUsers = $isManager ? User::orderBy('name')
            ->whereDoesntHave('roles', fn($q) => $q->where('name', 'Trainee'))
            ->when($excludeUserId, fn($q) => $q->where('id', '!=', $excludeUserId))
            ->get(['id', 'name'])
            ->map(function($u) {
                return ['id' => $u->id, 'name' => $u->name];
            }) : [];

        return Inertia::render('Academy/Candidates/Show', [
            'candidate' => $candidate,
            'notes' => $notes,
            'teamDirectors' => $teamDirectors,
            'juniorDistrictDirectors' => $juniorDistrictDirectors,
            'coordinators' => $coordinators,
            'allUsers' => $allUsers,
            // Managers (CEO/SuperAdmin/AcademyDirector) get the Inscrever/Recusar/
            // Eliminar block + referrer picker.
            'isAdmin' => $isManager,
            // Read-only when the current user cannot manage THIS candidate:
            // e.g. a director on a candidate outside their scope, or on a
            // candidate that has already left the `pending` phase.
            'isReadOnly' => ! Gate::allows('update', $candidate),
            'recruitmentStage' => $candidate->recruitment_stage,
            'recruitmentStages' => AcademyCandidate::RECRUITMENT_STAGES,
            'canAdvanceStage' => Gate::allows('advanceStage', $candidate),
            // LF-1398: cargos que este utilizador pode escolher ao editar (o
            // cargo já guardado inclui-se sempre — ver allowedTargetRoles()).
            'allowedTargetRoles' => $this->allowedTargetRoles($user, $candidate),
            'canViewDocuments' => $canViewDocuments,
        ]);
    }

    public function create()
    {
        $user = Auth::user();
        Gate::authorize('create', AcademyCandidate::class);

        $isManager = $this->isManager($user);

        // Get all users for referrer dropdown (managers only). Exclude Trainees (formandos don't refer candidates).
        $allUsers = $isManager ? User::orderBy('name')
            ->whereDoesntHave('roles', fn($q) => $q->where('name', 'Trainee'))
            ->get(['id', 'name'])
            ->map(function($user) {
                return ['id' => $user->id, 'name' => $user->name];
            }) : [];

        // Get users by role for dropdowns
        $teamDirectors = User::whereHas('roles', function($query) {
                $query->where('name', 'TeamDirector');
            })
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(function($user) {
                return ['id' => $user->id, 'name' => $user->name];
            });

        $juniorDistrictDirectors = User::whereHas('roles', function($query) {
                $query->where('name', 'JuniorDistrictDirector');
            })
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(function($user) {
                return ['id' => $user->id, 'name' => $user->name];
            });

        $coordinators = User::whereHas('roles', function($query) {
                $query->where('name', 'Coordinator');
            })
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(function($user) {
                return ['id' => $user->id, 'name' => $user->name];
            });

        return Inertia::render('Academy/Candidates/Create', [
            'allUsers' => $allUsers,
            'teamDirectors' => $teamDirectors,
            'juniorDistrictDirectors' => $juniorDistrictDirectors,
            'coordinators' => $coordinators,
            'isAdmin' => $isManager,
            // LF-1398: só os cargos abaixo do nível de quem recruta.
            'allowedTargetRoles' => $this->allowedTargetRoles($user),
        ]);
    }

    public function store(Request $request)
    {
        $user = Auth::user();
        Gate::authorize('create', AcademyCandidate::class);

        $isManager = $this->isManager($user);
        $allowedTargetRoles = $this->allowedTargetRoles($user);

        $request->merge(['email' => $request->email ? Str::lower($request->email) : '']);
        $validated = $request->validate([
            'nome_completo' => 'required|string|min:2|max:255',
            'email' => 'required|string|email:rfc,dns|max:255',
            'contacto' => [
                'required',
                'string',
                'max:255',
                function ($attribute, $value, $fail) {
                    try {
                        $phoneUtil = \libphonenumber\PhoneNumberUtil::getInstance();
                        $parsedNumber = $phoneUtil->parse($value, null);
                        if (!$phoneUtil->isValidNumber($parsedNumber)) {
                            $fail('Por favor, introduza um número de telefone válido.');
                        }
                    } catch (\libphonenumber\NumberParseException $e) {
                        $fail('Por favor, introduza um número de telefone válido.');
                    } catch (\Exception $e) {
                        $fail('Por favor, introduza um número de telefone válido.');
                    }
                },
            ],
            'data_nascimento' => ['nullable', 'date', 'before_or_equal:today'],
            'morada' => 'nullable|string|max:500',
            'codigo_postal' => 'nullable|string|max:20',
            'nif' => ['nullable', 'string', 'regex:/^[0-9]{9}$/'],
            'numero_cc' => ['nullable', 'string', 'regex:/^[0-9]{8}/'],
            'validade_cc' => ['nullable', 'date', 'after:today'],
            'telemovel' => 'nullable|string|max:20',
            // LF-1398: cada papel só recruta para os cargos abaixo do seu nível.
            'cargo_pretendido' => $this->targetRoleRule($allowedTargetRoles),
            'nome_de' => 'nullable|string|max:255',
            'nome_ddj' => 'nullable|string|max:255',
            'nome_coordenador' => 'nullable|string|max:255',
            'localidade' => 'nullable|string|max:255',
            'referrer_id' => ['nullable', 'exists:users,id'],
        ], [
            'nome_completo.required' => 'O nome completo é obrigatório.',
            'nome_completo.min' => 'O nome completo deve ter pelo menos 2 caracteres.',
            'nome_completo.max' => 'O nome completo não pode exceder 255 caracteres.',
            'email.required' => 'O email é obrigatório.',
            'email.email' => 'Por favor, introduza um endereço de email válido.',
            'email.max' => 'O email não pode exceder 255 caracteres.',
            'contacto.required' => 'O contacto telefónico é obrigatório.',
            'contacto.max' => 'O contacto não pode exceder 255 caracteres.',
            'data_nascimento.date' => 'A data de nascimento deve ser uma data válida.',
            'data_nascimento.before_or_equal' => 'A data de nascimento deve ser no passado ou hoje.',
            'morada.max' => 'A morada não pode exceder 500 caracteres.',
            'codigo_postal.regex' => 'O código postal deve estar no formato 1234-567 ou 1234567.',
            'nif.regex' => 'O NIF deve ter exatamente 9 dígitos.',
            'numero_cc.regex' => 'O número do CC deve começar com 8 dígitos.',
            'validade_cc.date' => 'A validade do CC deve ser uma data válida.',
            'validade_cc.after' => 'A validade do CC deve ser uma data futura.',
            'cargo_pretendido.in' => $this->targetRoleMessage($allowedTargetRoles),
            'referrer_id.exists' => 'O referenciador selecionado não é válido.',
        ]);

        // A director recruits into their own name: force referrer to self.
        // A manager may pick the referrer (or leave it empty).
        if (!$isManager) {
            $validated['referrer_id'] = $user->id;
        }

        // Ownership (Package U): the director who creates a candidate owns it. A
        // manager creating on behalf of a director assigns ownership to the chosen
        // referrer; with no referrer the candidate lands in the unassigned pool.
        $validated['owner_id'] = $isManager
            ? ($validated['referrer_id'] ?? null)
            : $user->id;

        // Set default status if not provided
        if (!isset($validated['status'])) {
            $validated['status'] = 'pending';
        }

        // New candidates enter the recruitment funnel at the first stage.
        $validated['recruitment_stage'] = 'novo';

        $candidate = AcademyCandidate::create($validated);

        return redirect()->route('academy.candidates.show', $candidate->id)
            ->with('success', 'Candidato criado com sucesso.');
    }

    public function update(Request $request, $id)
    {
        $user = Auth::user();

        $candidate = AcademyCandidate::findOrFail($id);

        // Policy: managers always; directors only on a candidate in their scope
        // and still in the pre-formando (pending) phase.
        Gate::authorize('update', $candidate);

        $isManager = $this->isManager($user);
        $allowedTargetRoles = $this->allowedTargetRoles($user, $candidate);

        $request->merge(['email' => $request->email ? Str::lower($request->email) : '']);
        $validated = $request->validate([
            'nome_completo' => 'required|string|min:2|max:255',
            'email' => 'required|string|email:rfc,dns|max:255',
            'contacto' => [
                'required',
                'string',
                'max:255',
                function ($attribute, $value, $fail) {
                    try {
                        $phoneUtil = \libphonenumber\PhoneNumberUtil::getInstance();
                        $parsedNumber = $phoneUtil->parse($value, null);
                        if (!$phoneUtil->isValidNumber($parsedNumber)) {
                            $fail('Por favor, introduza um número de telefone válido.');
                        }
                    } catch (\libphonenumber\NumberParseException $e) {
                        $fail('Por favor, introduza um número de telefone válido.');
                    } catch (\Exception $e) {
                        $fail('Por favor, introduza um número de telefone válido.');
                    }
                },
            ],
            'data_nascimento' => ['nullable', 'date', 'before_or_equal:today'],
            'morada' => 'nullable|string|max:500',
            'codigo_postal' => 'nullable|string|max:20',
            'nif' => ['nullable', 'string', 'regex:/^[0-9]{9}$/'],
            'numero_cc' => ['nullable', 'string', 'regex:/^[0-9]{8}/'],
            'validade_cc' => ['nullable', 'date', 'after:today'],
            'telemovel' => 'nullable|string|max:20',
            // LF-1398: só para baixo; o cargo já guardado continua aceite.
            'cargo_pretendido' => $this->targetRoleRule($allowedTargetRoles),
            'nome_de' => 'nullable|string|max:255',
            'nome_ddj' => 'nullable|string|max:255',
            'nome_coordenador' => 'nullable|string|max:255',
            'localidade' => 'nullable|string|max:255',
            'referrer_id' => ['nullable', 'exists:users,id'],
        ], [
            'nome_completo.required' => 'O nome completo é obrigatório.',
            'nome_completo.min' => 'O nome completo deve ter pelo menos 2 caracteres.',
            'nome_completo.max' => 'O nome completo não pode exceder 255 caracteres.',
            'email.required' => 'O email é obrigatório.',
            'email.email' => 'Por favor, introduza um endereço de email válido.',
            'email.max' => 'O email não pode exceder 255 caracteres.',
            'contacto.required' => 'O contacto telefónico é obrigatório.',
            'contacto.max' => 'O contacto não pode exceder 255 caracteres.',
            'data_nascimento.date' => 'A data de nascimento deve ser uma data válida.',
            'data_nascimento.before_or_equal' => 'A data de nascimento deve ser no passado ou hoje.',
            'morada.max' => 'A morada não pode exceder 500 caracteres.',
            'codigo_postal.regex' => 'O código postal deve estar no formato 1234-567 ou 1234567.',
            'nif.regex' => 'O NIF deve ter exatamente 9 dígitos.',
            'numero_cc.regex' => 'O número do CC deve começar com 8 dígitos.',
            'validade_cc.date' => 'A validade do CC deve ser uma data válida.',
            'validade_cc.after' => 'A validade do CC deve ser uma data futura.',
            'cargo_pretendido.in' => $this->targetRoleMessage($allowedTargetRoles),
            'referrer_id.exists' => 'O referenciador selecionado não é válido.',
        ]);

        // Only managers may reassign the referrer.
        if (!$isManager) {
            unset($validated['referrer_id']);
        }

        $candidate->update($validated);

        return redirect()->back()->with('success', 'Candidato atualizado com sucesso.');
    }

    public function register($id)
    {
        $candidate = AcademyCandidate::with('trainee', 'documents')->findOrFail($id);

        // The final conversion candidato → formando is reserved to Academia/CEO
        // (LF-100083 boundary). Directors do everything up to, but not including,
        // this step.
        Gate::authorize('register', $candidate);

        // Check if already registered
        if ($candidate->status === 'registered' || $candidate->trainee) {
            return redirect()->back()->withErrors(['error' => 'Este candidato já foi inscrito.']);
        }

        if ($candidate->status === 'rejected') {
            return redirect()->back()->withErrors(['error' => 'Este candidato foi recusado e não pode ser registado.']);
        }

        // Check all required documents are uploaded
        $requiredDocumentTypes = [
            'cc_frente',
            'cc_verso',
            'certidao_criminal',
            'certidao_habilitacoes',
            'foto_3x4',
            'comprovativo_iban',
            'contrato',
            'comprovativo_pagamento',
        ];

        $uploadedTypes = $candidate->documents->pluck('document_type')->toArray();
        $missingTypes = array_diff($requiredDocumentTypes, $uploadedTypes);

        if (!empty($missingTypes)) {
            $labels = [
                'cc_frente'               => 'CC Frente',
                'cc_verso'                => 'CC Verso',
                'certidao_criminal'       => 'Certidão Criminal',
                'certidao_habilitacoes'   => 'Certidão de Habilitações',
                'foto_3x4'                => 'Foto 3x4',
                'comprovativo_iban'       => 'Comprovativo IBAN',
                'contrato'                => 'Contrato Assinado',
                'comprovativo_pagamento'  => 'Comprovativo Pagamento',
            ];
            $missingLabels = array_map(fn($type) => $labels[$type] ?? $type, $missingTypes);
            return redirect()->back()->withErrors([
                'error' => 'Não é possível registar o candidato. Documentos obrigatórios em falta: ' . implode(', ', $missingLabels) . '.',
            ]);
        }

        try {
            $trainee = $candidate->register();

            // Log email history
            AcademyEmailHistory::create([
                'candidate_id' => $candidate->id,
                'email_type' => 'welcome',
                'sent_at' => now(),
                'sent_by' => Auth::id(),
            ]);

            return redirect()->back()->with('success', 'Candidato inscrito com sucesso.');
        } catch (\Exception $e) {
            return redirect()->back()->withErrors(['error' => $e->getMessage()]);
        }
    }

    public function reject($id)
    {
        $candidate = AcademyCandidate::findOrFail($id);

        Gate::authorize('reject', $candidate);

        if ($candidate->status !== 'pending') {
            return redirect()->back()->withErrors(['error' => 'Candidato já foi processado.']);
        }

        $candidate->reject();

        // Log email history
        AcademyEmailHistory::create([
            'candidate_id' => $candidate->id,
            'email_type' => 'refusal',
            'sent_at' => now(),
            'sent_by' => Auth::id(),
        ]);

        return redirect()->back()->with('success', 'Candidato recusado.');
    }

    public function destroy($id)
    {
        $candidate = AcademyCandidate::with('trainee')->findOrFail($id);

        // Deletion stays with Academia/CEO.
        Gate::authorize('delete', $candidate);

        // Prevent deletion if candidate has been registered as trainee
        if ($candidate->trainee) {
            return redirect()->back()->withErrors(['error' => 'Não é possível eliminar um candidato que já foi inscrito.']);
        }

        // Delete candidate: AcademyCandidate::booted apaga formandos, documentos,
        // notas e histórico de emails pelo código (LF-100644: sem confiar na cascata).
        $candidate->delete();

        return redirect()->route('academy.candidates.index')
            ->with('success', 'Candidato eliminado com sucesso.');
    }

    public function sendEmail(Request $request, $id)
    {
        $candidate = AcademyCandidate::findOrFail($id);

        Gate::authorize('sendEmail', $candidate);

        $validated = $request->validate([
            'email_type' => 'required|in:1st_email,2nd_email,refusal,welcome,training_start',
        ]);

        // TODO: Implement email sending logic
        // For now, just log it
        AcademyEmailHistory::create([
            'candidate_id' => $candidate->id,
            'email_type' => $validated['email_type'],
            'sent_at' => now(),
            'sent_by' => Auth::id(),
        ]);

        return redirect()->back()->with('success', 'Email registado no histórico.');
    }

    public function uploadDocument(Request $request, $id)
    {
        $candidate = AcademyCandidate::findOrFail($id);

        Gate::authorize('uploadDocument', $candidate);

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
            'file' => 'required|file|mimes:pdf,jpg,jpeg,png,gif|max:16384',
            'document_type' => 'required|in:cc_frente,cc_verso,certidao_criminal,certidao_habilitacoes,foto_3x4,comprovativo_iban,contrato,comprovativo_pagamento,other',
        ], [
            'file.required' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'file.file' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'file.uploaded' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'file.mimes' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'file.max' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'document_type.required' => 'Tipo de documento é obrigatório.',
            'document_type.in' => 'Tipo de documento inválido.',
        ]);

        // Check if file was actually uploaded (PHP upload limits)
        if (!$request->hasFile('file')) {
            return redirect()->back()->withErrors([
                'file' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.'
            ]);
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

        // PRIVATE disk (LF-100089). A candidate's file is the most sensitive set
        // in the academy — cartão de cidadão, certidão de registo criminal,
        // habilitações, comprovativo de IBAN, fotografia — and on the public
        // disk each one was readable at /storage/academy/candidates/{id}/{hash}
        // by anyone who knew the path. Reads go through documents.view and
        // documents.download, which authorize first (see
        // DocumentsController::canAccessDocument candidate branch — scoped on
        // the AcademyCandidatePolicy viewDocuments ability).
        // Encrypted at rest (LF-100129): bytes on disk are ciphertext and the row
        // carries encrypted=true, so documents.view/download decrypt in memory.
        // Rows uploaded before this stay clear (encrypted=false) and are still served.
        $path = DocumentStorageService::storeEncryptedPersonalFile($file, 'academy/candidates/' . $candidate->id);

        // Delete existing document of the same type if it exists — drop the file
        // too, not just the row, so a replaced document does not linger on disk.
        Document::where('candidate_id', $candidate->id)
            ->where('document_type', $validated['document_type'])
            ->get()
            ->each(function ($existing) {
                // Drop the file as well: deleting only the row left the replaced
                // document sitting on disk, still readable at its old URL.
                DocumentStorageService::deleteFile($existing->path);
                $existing->delete();
            });

        $document = Document::create([
            'name' => $file->getClientOriginalName(),
            'path' => $path,
            'size' => $fileSize,
            // Not web-served any more; the frontend uses documents.view.
            'url' => null,
            'is_public' => false,
            'encrypted' => true,
            'academy_specific' => true,
            'document_type' => $validated['document_type'],
            'candidate_id' => $candidate->id,
            'created_by' => Auth::id(),
        ]);

        return redirect()->back()->with('success', 'Documento carregado com sucesso.');
    }

    /**
     * Add a note to a candidate
     */
    public function addNote(Request $request, $id)
    {
        $candidate = AcademyCandidate::findOrFail($id);

        // Interviews are registered as notes on the candidate (v1). Directors get
        // this on candidates in their scope; managers always.
        Gate::authorize('addNote', $candidate);

        $validated = $request->validate([
            'note' => 'required|string|max:5000',
        ]);

        $note = CandidateNote::create([
            'candidate_id' => $candidate->id,
            'user_id' => Auth::id(),
            'note' => $validated['note'],
        ]);

        // Load the user relationship
        $note->load('user');

        // If this is an Inertia request, redirect back to reload the page
        if ($request->header('X-Inertia')) {
            return redirect()->back()->with('success', 'Nota adicionada com sucesso.');
        }

        // Otherwise return JSON (for API calls)
        return response()->json([
            'success' => true,
            'message' => 'Note added successfully',
            'note' => [
                'id' => $note->id,
                'note' => $note->note,
                'user' => [
                    'id' => $note->user->id,
                    'name' => $note->user->name,
                ],
                'created_at' => $note->created_at->toISOString(),
                'created_at_formatted' => $note->created_at->format('d-m-Y H:i'),
            ],
        ]);
    }

    /**
     * Move a candidate along the pre-formando recruitment funnel
     * (novo → entrevista → documentacao → pronto). Package U (LF-100082/83).
     *
     * The transition is recorded as a candidate note (quem + quando), satisfying
     * LF-100083's "a transição fica registada". Directors may advance candidates
     * in their scope while still `pending`; managers always.
     */
    public function advanceStage(Request $request, $id)
    {
        $candidate = AcademyCandidate::findOrFail($id);

        Gate::authorize('advanceStage', $candidate);

        $validated = $request->validate([
            'recruitment_stage' => ['required', 'in:' . implode(',', AcademyCandidate::RECRUITMENT_STAGES)],
        ], [
            'recruitment_stage.required' => 'A etapa de recrutamento é obrigatória.',
            'recruitment_stage.in' => 'Etapa de recrutamento inválida.',
        ]);

        $from = $candidate->recruitment_stage ?? 'novo';
        $to = $validated['recruitment_stage'];

        if ($from === $to) {
            return redirect()->back()->with('success', 'A etapa de recrutamento já se encontra atualizada.');
        }

        $candidate->update(['recruitment_stage' => $to]);

        CandidateNote::create([
            'candidate_id' => $candidate->id,
            'user_id' => Auth::id(),
            'note' => "Etapa de recrutamento alterada de \"{$from}\" para \"{$to}\".",
        ]);

        return redirect()->back()->with('success', 'Etapa de recrutamento atualizada.');
    }
}

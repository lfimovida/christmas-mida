<?php

namespace App\Http\Controllers;

use App\Models\AcademyCandidate;
use App\Models\AcademyEmailHistory;
use App\Models\CandidateNote;
use App\Models\Document;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use App\Services\DocumentStorageService;
use App\Services\PdfCompressionService;
use Illuminate\Support\Str;
use Inertia\Inertia;

class AcademyCandidatesController extends Controller
{
    /**
     * Full management access (see all, create, edit, register, reject, delete)
     */
    private function isAdminRole(User $user): bool
    {
        return $user->hasAnyRole(['CEO', 'SuperAdmin', 'AcademyDirector']);
    }

    /**
     * Read-only access to all candidates (no create/edit/upload/notes)
     */
    private function isSupervisorRole(User $user): bool
    {
        return $user->hasAnyRole([
            'OperationsDirector',
            'NationalCoordinator',
            'Coordinator',
            'AdministrativeCoordinator',
            'TeamDirector',
        ]);
    }

    public function index(Request $request)
    {
        $user = Auth::user();
        $isAdmin = $this->isAdminRole($user);
        $isSupervisor = !$isAdmin && $this->isSupervisorRole($user);

        $query = AcademyCandidate::query();

        // Admins and supervisors see all candidates; Trainers see only their own
        if (!$isAdmin && !$isSupervisor) {
            $query->where('referrer_id', $user->id);
        }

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
            'isAdmin' => $isAdmin,
            'isReadOnly' => $isSupervisor,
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
        $isAdmin = $this->isAdminRole($user);
        $isSupervisor = !$isAdmin && $this->isSupervisorRole($user);

        $candidate = AcademyCandidate::with(['trainee.user', 'emailHistory.sender', 'referrer'])
            ->findOrFail($id);

        // Admins and supervisors see all; Trainers only see their own
        if (!$isAdmin && !$isSupervisor && $candidate->referrer_id !== $user->id) {
            abort(403, 'Não tem permissão para ver este candidato.');
        }

        // Load documents separately to avoid schema caching issues
        $documents = Document::where('candidate_id', $id)->get();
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

        // Get all users for referrer dropdown (admin only). Exclude Trainees (formandos don't refer candidates) and the candidate themselves if already registered.
        $excludeUserId = $candidate->trainee?->user_id ?? null;
        $allUsers = $isAdmin ? User::orderBy('name')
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
            'isAdmin' => $isAdmin,
            'isReadOnly' => $isSupervisor,
        ]);
    }

    public function create()
    {
        $user = Auth::user();
        $isAdmin = $this->isAdminRole($user);

        if ($this->isSupervisorRole($user)) {
            abort(403, 'Não tem permissão para criar candidatos.');
        }

        // Get all users for referrer dropdown (admin only). Exclude Trainees (formandos don't refer candidates).
        $allUsers = $isAdmin ? User::orderBy('name')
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
            'isAdmin' => $isAdmin,
        ]);
    }

    public function store(Request $request)
    {
        $user = Auth::user();
        $isAdmin = $this->isAdminRole($user);

        if ($this->isSupervisorRole($user)) {
            abort(403, 'Não tem permissão para criar candidatos.');
        }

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
            'cargo_pretendido' => 'nullable|in:Consultor,Diretor de Equipa,Diretor Distrito Júnior',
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
            'cargo_pretendido.in' => 'O cargo pretendido deve ser uma das opções válidas.',
            'referrer_id.exists' => 'O referenciador selecionado não é válido.',
        ]);

        // If not admin, auto-set referrer_id to current user
        if (!$isAdmin) {
            $validated['referrer_id'] = $user->id;
        }

        // Set default status if not provided
        if (!isset($validated['status'])) {
            $validated['status'] = 'pending';
        }

        $candidate = AcademyCandidate::create($validated);

        return redirect()->route('academy.candidates.show', $candidate->id)
            ->with('success', 'Candidato criado com sucesso.');
    }

    public function update(Request $request, $id)
    {
        $user = Auth::user();
        $isAdmin = $this->isAdminRole($user);

        if ($this->isSupervisorRole($user)) {
            abort(403, 'Não tem permissão para editar candidatos.');
        }

        $candidate = AcademyCandidate::findOrFail($id);

        // Check access: non-admin users can only update candidates they referred
        if (!$isAdmin && $candidate->referrer_id !== $user->id) {
            abort(403, 'Não tem permissão para editar este candidato.');
        }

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
            'cargo_pretendido' => 'nullable|in:Consultor,Diretor de Equipa,Diretor Distrito Júnior',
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
            'cargo_pretendido.in' => 'O cargo pretendido deve ser uma das opções válidas.',
            'referrer_id.exists' => 'O referenciador selecionado não é válido.',
        ]);

        // Non-admin users cannot change referrer_id
        if (!$isAdmin) {
            unset($validated['referrer_id']);
        }

        $candidate->update($validated);

        return redirect()->back()->with('success', 'Candidato atualizado com sucesso.');
    }

    public function register($id)
    {
        $user = Auth::user();

        // Only admin roles can register candidates as trainees
        if (!$this->isAdminRole($user)) {
            abort(403, 'Não tem permissão para inscrever candidatos.');
        }

        $candidate = AcademyCandidate::with('trainee', 'documents')->findOrFail($id);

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
        $user = Auth::user();

        // Only admin roles can delete candidates
        if (!$this->isAdminRole($user)) {
            abort(403, 'Não tem permissão para eliminar candidatos.');
        }

        $candidate = AcademyCandidate::with('trainee')->findOrFail($id);

        // Prevent deletion if candidate has been registered as trainee
        if ($candidate->trainee) {
            return redirect()->back()->withErrors(['error' => 'Não é possível eliminar um candidato que já foi inscrito.']);
        }

        // Delete candidate (cascade will handle related records: documents, notes, email history)
        $candidate->delete();

        return redirect()->route('academy.candidates.index')
            ->with('success', 'Candidato eliminado com sucesso.');
    }

    public function sendEmail(Request $request, $id)
    {
        $candidate = AcademyCandidate::findOrFail($id);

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
        if ($this->isSupervisorRole(Auth::user())) {
            abort(403, 'Não tem permissão para carregar documentos.');
        }

        $candidate = AcademyCandidate::findOrFail($id);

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
        // documents.download, which authorize first.
        $path = DocumentStorageService::storePersonalFile($file, 'academy/candidates/' . $candidate->id);

        // Delete existing document of the same type if it exists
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
        if ($this->isSupervisorRole(Auth::user())) {
            abort(403, 'Não tem permissão para adicionar notas.');
        }

        $candidate = AcademyCandidate::findOrFail($id);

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
}

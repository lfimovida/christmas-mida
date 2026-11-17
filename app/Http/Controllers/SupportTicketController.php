<?php

namespace App\Http\Controllers;

use App\Models\ManualArticle;
use App\Models\Proposal;
use App\Models\RealEstateProcess;
use App\Models\SupportTicket;
use App\Models\SupportTicketComment;
use App\Models\User;
use App\Notifications\SupportTicketSiteAlertNotification;
use App\Services\DocumentStorageService;
use App\Services\EmailNotificationService;
use App\Services\ProcessAssignmentService;
use App\Services\Tickets\MidaAutomaticTicketSupport;
use App\Services\Tickets\MidaTicketSuggestionService;
use App\Services\Tickets\ProjectsTasksTicketSync;
use App\Services\Tickets\SupportTicketReplyNotifier;
use App\Services\Tickets\TicketEscalation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * LF-100391 — a caixa de tickets.
 *
 * Qualquer utilizador autenticado abre um ticket e vê os SEUS. Quem gere os
 * tickets (SupportTicket::MANAGER_ROLES — SuperAdmin e CEO) vê todos, atribui,
 * muda o estado e responde. Um ticket de outra pessoa responde 404 a quem não
 * o pode ver: nem sequer se confirma que existe.
 */
class SupportTicketController extends Controller
{
    /** Os mesmos formatos que os outros carregamentos de documentos aceitam. */
    public const ATTACHMENT_MIMES = 'pdf,jpg,jpeg,png';

    public const ATTACHMENT_MAX_KB = 10240;

    /** Os únicos tipos com que um anexo é servido; o resto seria descarregado. */
    private const ATTACHMENT_CONTENT_TYPES = [
        'pdf' => 'application/pdf',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
    ];

    /** «Os meus tickets». */
    public function index(Request $request): Response
    {
        $user = $request->user();

        $tickets = SupportTicket::ownedBy($user)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->paginate(20)
            ->through(fn (SupportTicket $t) => $this->listRow($t));

        return Inertia::render('Tickets/Index', [
            'tickets' => $tickets,
            'categories' => self::categoryOptions(),
            'statuses' => SupportTicket::STATUSES,
            'canManage' => SupportTicket::canManage($user),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'category' => ['required', Rule::in(array_keys(SupportTicket::CATEGORIES))],
            'title' => 'required|string|max:200',
            'description' => 'required|string|max:10000',
            'process_reference' => 'nullable|string|max:40',
            'page_url' => 'nullable|string|max:500',
            'attachment' => 'nullable|file|mimes:'.self::ATTACHMENT_MIMES.'|max:'.self::ATTACHMENT_MAX_KB,
        ], [
            'category.required' => 'Escolha a categoria.',
            'title.required' => 'Escreva um título.',
            'description.required' => 'Descreva o que se passa.',
            'attachment.mimes' => 'O anexo tem de ser um PDF ou uma imagem (JPG ou PNG).',
            'attachment.max' => 'O anexo não pode exceder 10 MB.',
        ]);
        // LF-100391 Slice 2: the exact pair the RGPD anonymisation writes is reserved, as stored
        // (trimmed); a ticket saved with it would be read as anonymised. Nothing is created.
        if (SupportTicket::isRgpdPlaceholderPair(trim($validated['title']), trim($validated['description']))) {
            throw ValidationException::withMessages(['description' => 'Este título e esta descrição, juntos, são um texto reservado da plataforma (anonimização RGPD). Altere o título ou a descrição.']);
        }

        $reference = trim((string) ($validated['process_reference'] ?? '')) ?: null;
        [$proposalId, $realEstateProcessId] = self::resolveProcess($reference);

        // LF-100391 Slice 2: the card mode is decided here, once (forceCreate: it is not fillable).
        $ticket = SupportTicket::forceCreate([
            'user_id' => $user->id,
            'category' => $validated['category'],
            'title' => trim($validated['title']),
            'description' => trim($validated['description']),
            'status' => SupportTicket::STATUS_OPEN,
            'process_reference' => $reference,
            'proposal_id' => $proposalId,
            'real_estate_process_id' => $realEstateProcessId,
            'page_url' => self::samePageUrl($validated['page_url'] ?? null),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255) ?: null,
            'author_role' => SupportTicket::roleLabelFor($user),
            'projectstasks_card_mode' => ProjectsTasksTicketSync::cardModeFor($validated['category']),
        ]);

        if ($file = $request->file('attachment')) {
            $path = DocumentStorageService::storePersonalFile($file, 'support-tickets/'.$ticket->id);
            $ticket->forceFill([
                'attachment_path' => $path,
                'attachment_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                'attachment_size' => $file->getSize(),
            ])->save();
        }

        // O aviso no sino a quem gere os tickets (menos o próprio, se for um
        // deles) e o email, desligado por omissão, pelas Definições de Email.
        $managers = self::managers()->reject(fn (User $m) => $m->id === $user->id);
        Notification::send($managers, SupportTicketSiteAlertNotification::for(SupportTicketSiteAlertNotification::CREATED, $ticket));

        try {
            // Sem título nem descrição: as Definições de Email deixam juntar
            // destinatários (p. ex. o responsável hierárquico do autor), e o
            // ticket só pode ser lido por quem o vê na plataforma — o link.
            EmailNotificationService::send('support_ticket_created', [
                'reference' => $ticket->reference(),
                'category_label' => $ticket->categoryLabel(),
                'author_role' => $ticket->author_role,
                'url' => route('tickets.show', $ticket->id),
            ], $ticket, null, $user->id);
        } catch (\Throwable $e) {
            Log::warning('Email do novo ticket não enviado: '.$e->getMessage());
        }

        self::syncAfterResponse($ticket);

        app(MidaAutomaticTicketSupport::class)->schedule($ticket);

        return redirect()->back()->with('success', "Ticket {$ticket->reference()} enviado. Pode acompanhá-lo em «Os meus tickets».");
    }

    public function show(Request $request, int $ticket): Response
    {
        $user = $request->user();
        $ticket = $this->findVisible($ticket, $user);
        $canManage = SupportTicket::canManage($user);

        $ticket->load(['author:id,name', 'assignee:id,name', 'comments.author:id,name']);

        return Inertia::render('Tickets/Show', [
            'ticket' => [
                ...$this->listRow($ticket),
                'description' => $ticket->description,
                'process_reference' => $ticket->process_reference,
                'attachment' => $ticket->attachment_path ? [
                    'name' => $ticket->attachment_name,
                    'size' => $ticket->attachment_size,
                    'url' => route('tickets.attachment', $ticket->id),
                ] : null,
                'is_closed' => $ticket->isClosed(),
                'is_own' => (int) $ticket->user_id === (int) $user->id,
                // O resto é para quem gere: o contexto recolhido na abertura,
                // o processo a que a referência corresponde e o card do quadro.
                ...($canManage ? [
                    'author_name' => $ticket->author?->name,
                    'assigned_to' => $ticket->assigned_to,
                    'page_url' => $ticket->page_url,
                    'user_agent' => $ticket->user_agent,
                    'process_link' => $this->processLink($ticket),
                    'projectstasks_task_id' => $ticket->projectstasks_task_id,
                ] : []),
            ],
            'comments' => $ticket->comments->map(fn (SupportTicketComment $c) => [
                'id' => $c->id,
                'body' => $c->body,
                'status_from' => $c->status_from ? (SupportTicket::STATUSES[$c->status_from] ?? $c->status_from) : null,
                'status_to' => $c->status_to ? (SupportTicket::STATUSES[$c->status_to] ?? $c->status_to) : null,
                'author_name' => $c->mida_key ? 'MIDA' : $c->author?->name,
                'is_mida' => $c->mida_key !== null,
                'provenance' => $canManage ? $c->mida_provenance : null,
                'sources' => $this->midaSourceLinks($c, $user),
                // LF-100457 — the «não vem do manual» badge comes from this, never from the text.
                'manual_coverage' => $c->mida_key && ($c->mida_provenance['kind'] ?? null) === 'answer'
                    ? ($c->mida_provenance['manual_coverage'] ?? 'full') : null,
                'can_feedback' => (int) $ticket->user_id === (int) $user->id && $this->acceptsMidaFeedback($ticket, $c),
                'feedback' => ($ticket->mida_automation['feedback']['comment_id'] ?? null) === $c->id
                    ? $ticket->mida_automation['feedback']['value'] : null,
                'is_author' => (int) $c->user_id === (int) $ticket->user_id,
                'created_at' => $c->created_at?->toIso8601String(),
            ])->values(),
            'canManage' => $canManage,
            'midaPending' => ($ticket->mida_automation['state'] ?? null) === 'queued' && MidaAutomaticTicketSupport::enabled(),
            'statuses' => SupportTicket::STATUSES,
            'midaDraftsEnabled' => MidaTicketSuggestionService::available($user, $request),
            'midaSuggestion' => MidaTicketSuggestionService::available($user, $request)
                ? app(MidaTicketSuggestionService::class)->current($ticket) : null,
            'midaAutomation' => $canManage && $ticket->mida_automation ? collect($ticket->mida_automation)
                ->only(['state', 'reason', 'explanation', 'completed_at'])->all() : null,
            'managers' => $canManage
                ? self::managers()->map(fn (User $m) => ['id' => $m->id, 'name' => $m->name])->values()
                : [],
        ]);
    }

    private function midaSourceLinks(SupportTicketComment $comment, User $user): array
    {
        if (! $comment->mida_key || ! is_array($comment->mida_provenance)) {
            return [];
        }

        return collect($comment->mida_provenance['sources'] ?? [])->map(function (array $source) use ($user) {
            $article = ManualArticle::with('roles')->published()->whereKey($source['id'] ?? null)->first();
            if (! $article || ! $article->include_in_mida || ! $article->isVisibleTo($user)) {
                return null;
            }
            $version = hash('sha256', json_encode($article->only(['title', 'slug', 'body', 'summary', 'updated_at']), JSON_THROW_ON_ERROR));
            if (($source['version'] ?? null) !== $version || ($source['slug'] ?? null) !== $article->slug) {
                return null;
            }

            return ['title' => $article->title, 'url' => route('manual.show', $article->slug)];
        })->filter()->values()->all();
    }

    private function acceptsMidaFeedback(SupportTicket $ticket, SupportTicketComment $comment): bool
    {
        return ($ticket->mida_automation['state'] ?? null) === 'answered'
            && empty($ticket->mida_automation['feedback'])
            && in_array($ticket->status, [SupportTicket::STATUS_OPEN, SupportTicket::STATUS_IN_REVIEW], true)
            && $comment->mida_key !== null && ($comment->mida_provenance['kind'] ?? null) === 'answer'
            && ($comment->mida_provenance['fingerprint'] ?? null) === ($ticket->mida_automation['fingerprint'] ?? null)
            && ! $ticket->comments()->where('id', '>', $comment->id)->exists();
    }

    public function feedback(Request $request, int $ticket): RedirectResponse
    {
        $user = $request->user();
        $ticket = $this->findVisible($ticket, $user);
        abort_unless((int) $ticket->user_id === (int) $user->id, 403);
        $validated = $request->validate([
            'comment_id' => ['required', 'integer'],
            'feedback' => ['required', Rule::in(['resolved', 'unresolved'])],
        ]);

        $changed = DB::transaction(function () use ($ticket, $user, $validated) {
            $ticket = SupportTicket::whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $ticket->user_id === (int) $user->id, 404);
            $audit = $ticket->mida_automation;
            $previous = $audit['feedback'] ?? null;
            if ($previous && $previous['comment_id'] === (int) $validated['comment_id']
                && $previous['value'] === $validated['feedback']) {
                return false;
            }
            $comment = $ticket->comments()->whereKey($validated['comment_id'])->first();
            if (! $comment || ! $this->acceptsMidaFeedback($ticket, $comment)) {
                throw ValidationException::withMessages(['feedback' => 'Esta resposta já não aceita feedback.']);
            }
            $resolved = $validated['feedback'] === 'resolved';
            $from = $ticket->status;
            if ($resolved) {
                $ticket->status = SupportTicket::STATUS_RESOLVED;
                $ticket->resolved_at = now();
            }
            $audit['feedback'] = ['value' => $validated['feedback'], 'comment_id' => $comment->id,
                'user_id' => $user->id, 'created_at' => now()->toISOString()];
            if (! $resolved) {
                $audit['state'] = 'escalated';
                $audit['reason'] = 'author_unresolved';
                $audit['explanation'] = 'O autor indicou que a resposta da MIDA não resolveu. A equipa humana deve continuar.';
            }
            $ticket->forceFill(['mida_automation' => $audit])->save();
            $ticket->comments()->create(['user_id' => $user->id,
                'body' => $resolved ? 'A resposta da MIDA resolveu o problema.' : 'A resposta da MIDA não resolveu o problema. Solicito apoio humano.',
                'status_from' => $from !== $ticket->status ? $from : null,
                'status_to' => $from !== $ticket->status ? $ticket->status : null]);
            if (! $resolved) {
                // LF-100391 Slice 2 (PR-2): the central escalation, recorded with the feedback; the
                // card is pushed after the response (syncAfterResponse below).
                TicketEscalation::mark($ticket->id, TicketEscalation::AUTHOR_UNRESOLVED);
                TicketEscalation::notifySupport($ticket);
            }

            return true;
        });
        if ($changed) {
            self::syncAfterResponse($ticket->fresh());
        }

        return redirect()->back()->with('success', 'Feedback registado.');
    }

    /** An internal suggestion; no comment, notification, assignment or ProjectsTasks sync. */
    public function suggest(Request $request, int $ticket, MidaTicketSuggestionService $suggestions): RedirectResponse
    {
        abort_unless(MidaTicketSuggestionService::available($request->user(), $request), 404);
        $ticket = $this->findVisible($ticket, $request->user());
        $validated = $request->validate(['expected_generation' => ['nullable', 'uuid']]);
        $suggestions->generate($ticket, $request->user(), $request, $validated['expected_generation'] ?? null);

        return redirect()->back()->with('success', 'Análise preparada para revisão humana. Nenhuma resposta foi enviada.');
    }

    /** Uma resposta na conversa do ticket — do autor ou de quem gere. */
    public function comment(Request $request, int $ticket): RedirectResponse
    {
        $user = $request->user();
        $ticket = $this->findVisible($ticket, $user);
        $canManage = SupportTicket::canManage($user);

        $validated = $request->validate([
            'body' => 'required|string|max:10000',
        ], [
            'body.required' => 'Escreva a resposta.',
        ]);

        if ($ticket->isClosed() && ! $canManage) {
            return redirect()->back()->withErrors(['body' => 'Este ticket está fechado. Abra um novo ticket se o assunto continuar.']);
        }

        [$ticket, $escalated] = DB::transaction(function () use ($ticket, $user, $validated, $canManage) {
            $ticket = SupportTicket::whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            abort_unless($ticket->isVisibleTo($user), 404);
            if ($ticket->isClosed() && ! $canManage) {
                throw ValidationException::withMessages(['body' => 'Este ticket está fechado. Abra um novo ticket se o assunto continuar.']);
            }
            $ticket->comments()->create(['user_id' => $user->id, 'body' => trim($validated['body'])]);
            // LF-100391 Slice 2 (PR-3, D3/D4): a reply on a ticket Mida still holds hands it to a
            // human, under this lock and before the invalidation below.
            $escalated = TicketEscalation::fromHumanAction($ticket, (int) $ticket->user_id === (int) $user->id
                ? TicketEscalation::AUTHOR_COMMENT : TicketEscalation::MANAGER_COMMENT);
            $ticket->invalidateMidaAutomation();
            $ticket->touch();

            return [$ticket, $escalated];
        });
        if ($escalated) {
            self::syncAfterResponse($ticket);
        }

        if ((int) $ticket->user_id !== (int) $user->id) {
            // Quem gere respondeu: o autor sabe-o no sino (e por email, se ligado).
            $this->notifyAuthor($ticket, SupportTicketSiteAlertNotification::REPLY);
        } elseif (! $escalated) {
            // (Escalated: the escalation alert, sent with the comment, went to the same people.)
            // O autor respondeu: avisa quem está atribuído, ou quem gere.
            $recipients = $ticket->assigned_to
                ? User::whereKey($ticket->assigned_to)->get()
                : self::managers();
            Notification::send(
                $recipients->reject(fn (User $u) => $u->id === $user->id),
                SupportTicketSiteAlertNotification::for(SupportTicketSiteAlertNotification::REPLY, $ticket)
            );
        }

        return redirect()->back()->with('success', 'Resposta enviada.');
    }

    /** O anexo, só a quem vê o ticket. */
    public function attachment(Request $request, int $ticket)
    {
        $ticket = $this->findVisible($ticket, $request->user());

        $disk = DocumentStorageService::diskFor($ticket->attachment_path);
        if (! $disk) {
            abort(404);
        }

        $extension = strtolower(pathinfo($ticket->attachment_path, PATHINFO_EXTENSION));
        $contentType = self::ATTACHMENT_CONTENT_TYPES[$extension] ?? null;
        $name = $ticket->attachment_name ?: ('anexo-'.$ticket->reference().'.'.$extension);

        return response()->file(Storage::disk($disk)->path($ticket->attachment_path), [
            'Content-Type' => $contentType ?? 'application/octet-stream',
            'Content-Disposition' => HeaderUtils::makeDisposition(
                $contentType ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT,
                $name,
                str_replace(['%', '/', '\\'], '', Str::ascii($name)) ?: 'anexo'
            ),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-cache, no-store, must-revalidate',
        ]);
    }

    /** Todos os tickets, para quem os gere (a rota exige o cargo). */
    public function manage(Request $request): Response
    {
        $filters = [
            'status' => $request->string('status')->toString(),
            'category' => $request->string('category')->toString(),
            'assigned' => $request->string('assigned')->toString(),
            'search' => trim($request->string('search')->toString()),
        ];

        $tickets = SupportTicket::query()
            ->with(['author:id,name', 'assignee:id,name'])
            ->when(array_key_exists($filters['status'], SupportTicket::STATUSES), fn ($q) => $q->where('status', $filters['status']))
            // «Por tratar» = aberto ou em análise, a vista por omissão de quem gere.
            ->when($filters['status'] === 'por_tratar', fn ($q) => $q->whereIn('status', [SupportTicket::STATUS_OPEN, SupportTicket::STATUS_IN_REVIEW]))
            ->when(array_key_exists($filters['category'], SupportTicket::CATEGORIES), fn ($q) => $q->where('category', $filters['category']))
            ->when($filters['assigned'] === 'none', fn ($q) => $q->whereNull('assigned_to'))
            ->when($filters['assigned'] === 'me', fn ($q) => $q->where('assigned_to', $request->user()->id))
            ->when(ctype_digit($filters['assigned']), fn ($q) => $q->where('assigned_to', (int) $filters['assigned']))
            ->when($filters['search'] !== '', function ($q) use ($filters) {
                $term = $filters['search'];
                $id = (int) preg_replace('/^tk-?/i', '', $term);
                $q->where(function ($inner) use ($term, $id) {
                    $inner->where('title', 'like', '%'.$term.'%')
                        ->orWhere('process_reference', 'like', '%'.$term.'%')
                        ->orWhereHas('author', fn ($a) => $a->where('name', 'like', '%'.$term.'%'));
                    if ($id > 0) {
                        $inner->orWhere('id', $id);
                    }
                });
            })
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (SupportTicket $t) => [
                ...$this->listRow($t),
                'author_name' => $t->author?->name,
                'author_role' => $t->author_role,
                'assignee_name' => $t->assignee?->name,
                'projectstasks_task_id' => $t->projectstasks_task_id,
                'mida_state' => $t->mida_automation['state'] ?? null,
                'mida_explanation' => $t->mida_automation['explanation'] ?? null,
            ]);

        return Inertia::render('Admin/Tickets/Index', [
            'tickets' => $tickets,
            'filters' => $filters,
            'categories' => self::categoryOptions(),
            'statuses' => SupportTicket::STATUSES,
            'managers' => self::managers()->map(fn (User $m) => ['id' => $m->id, 'name' => $m->name])->values(),
            'counts' => SupportTicket::query()
                ->select('status', DB::raw('COUNT(*) as total'))
                ->groupBy('status')
                ->pluck('total', 'status'),
        ]);
    }

    /** Estado e atribuição (a rota exige o cargo de quem gere). */
    public function update(Request $request, int $ticket): RedirectResponse
    {
        $ticket = SupportTicket::findOrFail($ticket);
        $managerIds = self::managers()->pluck('id')->all();

        $validated = $request->validate([
            'status' => ['required', Rule::in(array_keys(SupportTicket::STATUSES))],
            'assigned_to' => ['nullable', 'integer', Rule::in($managerIds)],
        ], [
            'assigned_to.in' => 'Só se atribui um ticket a quem gere os tickets.',
        ]);

        [$ticket, $from, $to] = DB::transaction(function () use ($ticket, $validated, $request) {
            $ticket = SupportTicket::whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            $from = $ticket->status;
            $to = $validated['status'];

            // Só mexe na atribuição quando o pedido a traz: um PATCH só de estado
            // não pode desatribuir o ticket.
            if ($request->has('assigned_to')) {
                $ticket->assigned_to = $validated['assigned_to'] ?? null;
            }
            $ticket->status = $to;
            if ($from !== $to) {
                $ticket->resolved_at = $to === SupportTicket::STATUS_RESOLVED ? now() : ($to === SupportTicket::STATUS_CLOSED ? $ticket->resolved_at : null);
                $ticket->closed_at = $to === SupportTicket::STATUS_CLOSED ? now() : null;
                // LF-100391 PR-4: closure_reason describes the current closure only, like closed_at.
                // The previous one stays in the history (closure comment, mida_automation.closed_no_reply_at).
                if ($from === SupportTicket::STATUS_CLOSED) {
                    $ticket->closure_reason = null;
                }
                // LF-100391 Slice 2 (PR-3, D4): a move to an open status (taken into review,
                // reopened) hands a ticket Mida still holds to a human, under this lock and before
                // the invalidation below. A resolution or closure does not (no card is due), and
                // neither does an assignment alone.
                TicketEscalation::fromHumanAction($ticket, TicketEscalation::MANAGER_STATUS);
            }
            if ($ticket->isDirty(['status', 'assigned_to'])) {
                $ticket->invalidateMidaAutomation();
            }
            $ticket->save();

            if ($from !== $to) {
                $ticket->comments()->create([
                    'user_id' => $request->user()->id,
                    'body' => null,
                    'status_from' => $from,
                    'status_to' => $to,
                ]);
            }

            return [$ticket, $from, $to];
        });
        if ($from !== $to) {
            $this->notifyAuthor($ticket, SupportTicketSiteAlertNotification::STATUS);
            self::syncAfterResponse($ticket);
        }

        return redirect()->back()->with('success', 'Ticket atualizado.');
    }

    // ------------------------------------------------------------------

    /** O ticket, se o utilizador o pode ver; senão 404 (não se confirma que existe). */
    private function findVisible(int $id, ?User $user): SupportTicket
    {
        $ticket = SupportTicket::find($id);

        if (! $ticket || ! $ticket->isVisibleTo($user)) {
            abort(404);
        }

        return $ticket;
    }

    private function notifyAuthor(SupportTicket $ticket, string $event): void
    {
        SupportTicketReplyNotifier::notifyAuthor($ticket, $event, auth()->user());
    }

    /**
     * O envio ao quadro corre DEPOIS de a resposta sair: o ProjectsTasks faz
     * um pull/push do git por cada card, e quem abriu o ticket não fica à
     * espera disso. O que falhar é repetido pelo tickets:sync-projectstasks.
     */
    private static function syncAfterResponse(SupportTicket $ticket): void
    {
        if (! ProjectsTasksTicketSync::isConfigured()) {
            return;
        }

        $id = $ticket->id;
        dispatch(function () use ($id) {
            $fresh = SupportTicket::find($id);
            if ($fresh) {
                ProjectsTasksTicketSync::push($fresh);
            }
        })->afterResponse();
    }

    /** @return \Illuminate\Support\Collection<int, User> */
    private static function managers()
    {
        return User::role(SupportTicket::MANAGER_ROLES)->orderBy('name')->get(['id', 'name', 'email']);
    }

    /**
     * A referência que o autor escreveu, quando é o número de um processo.
     * Crédito/seguros (proposals.number) primeiro, depois imobiliário.
     *
     * @return array{0: ?int, 1: ?int}
     */
    private static function resolveProcess(?string $reference): array
    {
        if ($reference === null) {
            return [null, null];
        }

        $proposalId = Proposal::where('number', $reference)->value('id');
        if ($proposalId) {
            return [(int) $proposalId, null];
        }

        $realEstateId = RealEstateProcess::where('number', $reference)->value('id');

        return [null, $realEstateId ? (int) $realEstateId : null];
    }

    /**
     * A página onde o ticket foi aberto, só se for desta plataforma — o campo
     * vem do browser e é mostrado como link a quem gere.
     */
    private static function samePageUrl(?string $url): ?string
    {
        if (! $url) {
            return null;
        }

        $base = rtrim((string) config('app.url'), '/');
        $host = parse_url($url, PHP_URL_HOST);
        $scheme = parse_url($url, PHP_URL_SCHEME);

        if (! in_array($scheme, ['http', 'https'], true) || ! $host || $host !== parse_url($base, PHP_URL_HOST)) {
            return null;
        }

        return mb_substr($url, 0, 500);
    }

    /** @return array{label: string, url: ?string}|null */
    private function processLink(SupportTicket $ticket): ?array
    {
        if ($ticket->proposal_id) {
            $proposal = Proposal::find($ticket->proposal_id, ['id', 'number', 'business_sector_id']);
            if (! $proposal) {
                return null;
            }
            $isCredit = (int) $proposal->business_sector_id === ProcessAssignmentService::SECTOR_CREDIT;

            return [
                'label' => ($isCredit ? 'Processo de crédito ' : 'Proposta de seguro ') . $proposal->number,
                'url' => $isCredit ? route('process.detail', ['processId' => $proposal->detailKey()]) : null,
            ];
        }

        if ($ticket->real_estate_process_id) {
            $process = RealEstateProcess::find($ticket->real_estate_process_id, ['id', 'number']);

            return $process ? [
                'label' => 'Processo de imobiliário '.$process->number,
                'url' => route('real-estate.process.detail', ['id' => $process->id]),
            ] : null;
        }

        return null;
    }

    private function listRow(SupportTicket $t): array
    {
        return [
            'id' => $t->id,
            'reference' => $t->reference(),
            'title' => $t->title,
            'category' => $t->category,
            'category_label' => $t->categoryLabel(),
            'status' => $t->status,
            'status_label' => $t->statusLabel(),
            'created_at' => $t->created_at?->toIso8601String(),
            'updated_at' => $t->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<int, array{value: string, label: string}> */
    public static function categoryOptions(): array
    {
        return collect(SupportTicket::CATEGORIES)
            ->map(fn ($c, $key) => ['value' => $key, 'label' => $c['label']])
            ->values()
            ->all();
    }
}

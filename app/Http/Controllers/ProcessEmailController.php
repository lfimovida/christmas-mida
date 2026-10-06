<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\FundingRequiredDocument;
use App\Models\ProcessEmail;
use App\Models\ProcessEmailAttachment;
use App\Models\ProcessEmailSummary;
use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Models\User;
use App\Models\UserMailbox;
use App\Services\EmailNotificationService;
use App\Services\FundingDocumentRequestService;
use App\Services\MockModeService;
use App\Services\ProcessEmail\AttachmentStore;
use App\Services\ProcessEmail\MailboxConnector;
use App\Services\ProcessEmail\MailboxException;
use App\Services\ProcessEmail\MailboxPoller;
use App\Services\ProcessEmail\ProcessEmailSender;
use App\Services\ProcessEmail\ProcessEmailSummarizer;
use App\Services\ProcessEmail\SmtpMailerFactory;
use App\Support\ProcessEmailAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Email dos processos (LF-100372) e caixa inteligente (LF-100393).
 *
 * Autorização: a regra dos Bancos Mutuantes (ProcessEmailAccess) — a Gestora
 * de Crédito nos processos dela, a Super Gestora e o CEO em todos. Cada ação
 * volta a verificá-la aqui; esconder um botão nunca substitui recusar a rota.
 */
class ProcessEmailController extends Controller
{
    /** Emails de um processo mostrados no fio (os mais recentes). */
    private const THREAD_LIMIT = 200;

    /** Dias da caixa inteligente. */
    private const INBOX_DAYS = 14;

    // ------------------------------------------------------------------
    // Guardas
    // ------------------------------------------------------------------

    /** Pode ligar uma caixa e abrir a caixa inteligente. */
    private function assertCanUseMailbox(): User
    {
        $user = Auth::user();
        if (! ProcessEmailAccess::canUseMailbox($user)) {
            abort(404);
        }
        MockModeService::ensureNotMockMode();

        return $user;
    }

    /** Vê e usa o email DESTE processo (e o processo é de crédito). */
    private function authorizeProcess($proposalId): Proposal
    {
        $this->assertCanUseMailbox();

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail((int) $proposalId);
        if (! ProcessEmailAccess::allows(Auth::user(), $proposal)) {
            abort(403, 'Sem permissão para ver o email deste processo.');
        }

        return $proposal;
    }

    // ------------------------------------------------------------------
    // Caixa inteligente
    // ------------------------------------------------------------------

    public function inbox(Request $request): Response
    {
        $user = $this->assertCanUseMailbox();
        $onlyUnread = $request->boolean('por_ler');

        $allowedIds = ProcessEmailAccess::scopeProposals(Proposal::query(), $user)->select('id');

        $emails = ProcessEmail::where('user_id', $user->id)
            ->whereIn('proposal_id', $allowedIds)
            ->whereNull('purged_at')
            ->where('sent_at', '>=', now()->subDays(self::INBOX_DAYS)->startOfDay())
            ->when($onlyUnread, fn ($q) => $q->where('direction', ProcessEmail::DIRECTION_IN)->whereNull('read_at'))
            ->withCount('attachments')
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->limit(400)
            ->get();

        $proposals = Proposal::whereIn('id', $emails->pluck('proposal_id')->unique())->get()->keyBy('id');
        $summaries = ProcessEmailSummary::whereIn('proposal_id', $proposals->keys())
            ->where('day', '>=', now()->subDays(self::INBOX_DAYS)->toDateString())
            ->get()
            ->keyBy(fn ($s) => $s->proposal_id . '|' . $s->day->toDateString());

        $days = $emails
            ->groupBy(fn ($e) => $e->sent_at->toDateString())
            ->map(function ($dayEmails, $day) use ($proposals, $summaries) {
                $processes = $dayEmails->groupBy('proposal_id')->map(function ($group, $proposalId) use ($proposals, $summaries, $day) {
                    $proposal = $proposals->get($proposalId);
                    $summary = $summaries->get($proposalId . '|' . $day);

                    return [
                        'proposal_id'  => (int) $proposalId,
                        'number'       => $proposal ? self::processLabel($proposal) : ('#' . $proposalId),
                        'holder'       => $proposal ? self::firstHolderName($proposal) : null,
                        'url'          => route('process.detail', ['processId' => $proposalId]) . '#email-do-processo',
                        'unread_count' => $group->where('direction', ProcessEmail::DIRECTION_IN)->whereNull('read_at')->count(),
                        'emails'       => $group->sortBy('sent_at')->values()->map(fn ($e) => [
                            'id'                => $e->id,
                            'direction'         => $e->direction,
                            'from'              => $e->direction === ProcessEmail::DIRECTION_OUT ? 'Tu' : ($e->from_name ?: $e->from_email),
                            'bank_name'         => $e->bank_name,
                            'subject'           => $e->subject,
                            'snippet'           => Str::limit(preg_replace('/\s+/', ' ', ProcessEmailSummarizer::withoutQuotes((string) $e->body_text)), 180),
                            'time'              => $e->sent_at?->format('H:i'),
                            'unread'            => $e->direction === ProcessEmail::DIRECTION_IN && $e->read_at === null,
                            'attachments_count' => (int) $e->attachments_count,
                        ])->all(),
                        'summary'      => $summary && $proposal ? [
                            'text'  => $summary->summary,
                            'stale' => self::summaryIsStale($summary, ProcessEmailSummarizer::dayFingerprint($proposal, $day)),
                        ] : null,
                    ];
                })->values()->all();

                return [
                    'day'       => $day,
                    'label'     => self::dayLabel($day),
                    'processes' => $processes,
                ];
            })
            ->values()
            ->all();

        return Inertia::render('ProcessEmail/Inbox', [
            'mailbox'    => self::mailboxPayload($user),
            'days'       => $days,
            'onlyUnread' => $onlyUnread,
            'aiEnabled'  => ProcessEmailSummarizer::enabled(),
            'aiNotice'   => self::AI_NOTICE,
            'inboxDays'  => self::INBOX_DAYS,
            'summaryPeriod' => EmailAiSummaryController::visit($user->id, $request->query('summary_visit')),
        ]);
    }

    public const AI_NOTICE = 'O resumo é pedido ao serviço de IA da plataforma (Azure OpenAI). Vai a hora, o sentido, o assunto e o texto de cada email do dia, '
        . 'sem as mensagens citadas; os nomes e NIF dos titulares, endereços de email, NIF, IBAN e telefones são substituídos antes do envio. '
        . 'O resumo fica no processo e é apagado se o titular retirar o consentimento.';

    public function markAllRead(Request $request)
    {
        $user = $this->assertCanUseMailbox();

        ProcessEmail::where('user_id', $user->id)
            ->where('direction', ProcessEmail::DIRECTION_IN)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return redirect()->back()->with('success', 'Emails marcados como lidos.');
    }

    // ------------------------------------------------------------------
    // Ligar / desligar a caixa
    // ------------------------------------------------------------------

    /**
     * Liga (ou volta a ligar) a caixa da própria utilizadora. O endereço é o
     * email dela na plataforma — ninguém liga a caixa de outra pessoa — e o
     * servidor é o da configuração. As credenciais são testadas (IMAP e SMTP)
     * antes de serem guardadas, e a palavra-passe nunca volta ao browser.
     */
    public function connect(Request $request, MailboxConnector $connector, SmtpMailerFactory $smtp)
    {
        $user = $this->assertCanUseMailbox();

        $data = $request->validate([
            'password' => 'required|string|max:255',
        ]);

        $email = mb_strtolower(trim((string) $user->email));
        $domain = Str::after($email, '@');
        $allowed = array_map('mb_strtolower', (array) config('process_email.domains'));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || ! in_array($domain, $allowed, true)) {
            throw ValidationException::withMessages([
                'password' => 'Só se ligam caixas @' . implode(', @', $allowed) . ', e o teu email na plataforma é ' . $email . '.',
            ]);
        }

        try {
            $connector->open($email, $data['password'])->logout();
            $smtp->verify($email, $data['password']);
        } catch (MailboxException $e) {
            Log::info('Ligação de caixa de email recusada no teste', ['user_id' => $user->id, 'kind' => $e->kind]);

            throw ValidationException::withMessages([
                'password' => $e->isAuth()
                    ? 'O servidor de email recusou a palavra-passe de ' . $email . '.'
                    : 'Não foi possível ligar ao servidor de email (' . config('process_email.imap.host') . '). Tenta de novo dentro de instantes.',
            ]);
        }

        $existing = UserMailbox::where('user_id', $user->id)->first();
        $sameAddress = $existing && mb_strtolower($existing->email) === $email;

        UserMailbox::updateOrCreate(['user_id' => $user->id], [
            'email'                => $email,
            'password'             => $data['password'],
            'status'               => UserMailbox::STATUS_ACTIVE,
            'folders'              => $sameAddress ? $existing->folders : null,
            'connected_at'         => $sameAddress ? $existing->connected_at : now(),
            'consecutive_failures' => 0,
            'last_error_code'      => null,
            'last_error_at'        => null,
            'alerted_at'           => null,
            'next_poll_at'         => now(),
        ]);

        Log::info('Caixa de email ligada', ['user_id' => $user->id]);

        return redirect()->back()->with('success', 'Caixa de email ligada. Os emails dos teus processos começam a aparecer dentro de um minuto.');
    }

    /** Desliga a caixa: a linha (e a palavra-passe) é apagada. Os emails já ligados a processos ficam. */
    public function disconnect(Request $request)
    {
        $user = $this->assertCanUseMailbox();

        UserMailbox::where('user_id', $user->id)->delete();
        Log::info('Caixa de email desligada', ['user_id' => $user->id]);

        return redirect()->back()->with('success', 'Caixa de email desligada e palavra-passe apagada.');
    }

    /** «Sincronizar agora»: lê a caixa já, em vez de esperar pela vez dela. */
    public function syncNow(Request $request, MailboxPoller $poller)
    {
        $user = $this->assertCanUseMailbox();

        $mailbox = UserMailbox::where('user_id', $user->id)->first();
        if (! $mailbox || $mailbox->status !== UserMailbox::STATUS_ACTIVE) {
            throw ValidationException::withMessages(['sync' => 'Liga primeiro a tua caixa de email.']);
        }

        // Em espera depois de uma falha: não se força (três palavras-passe
        // recusadas seguidas são como o servidor bloqueia uma conta).
        if ($mailbox->last_error_code && $mailbox->next_poll_at && $mailbox->next_poll_at->isFuture()) {
            throw ValidationException::withMessages(['sync' => 'A última leitura falhou (' . self::errorLabel($mailbox->last_error_code) . '). A próxima tentativa é às ' . $mailbox->next_poll_at->format('H:i') . '.']);
        }
        // Uma leitura já em curso (a do cron) segura a caixa: não se força.
        if ($mailbox->next_poll_at && $mailbox->next_poll_at->gt(now()->addMinutes((int) config('process_email.poll_minutes') + 1))) {
            return redirect()->back()->with('success', 'A caixa já está a ser lida. Atualiza a página dentro de instantes.');
        }

        UserMailbox::whereKey($mailbox->id)->update(['next_poll_at' => now()->subSecond()]);
        $result = $poller->pollMailbox($mailbox->id);

        if ($result === null) {
            return redirect()->back()->with('success', 'A caixa já está a ser lida. Atualiza a página dentro de instantes.');
        }
        if (! $result['ok']) {
            throw ValidationException::withMessages(['sync' => 'Não foi possível ler a caixa agora. Vê o estado da ligação acima.']);
        }

        return redirect()->back()->with('success', $result['stored'] === 1
            ? '1 email novo dos teus processos.'
            : $result['stored'] . ' emails novos dos teus processos.');
    }

    // ------------------------------------------------------------------
    // O fio de um processo
    // ------------------------------------------------------------------

    public function thread(Request $request, $id): JsonResponse
    {
        $proposal = $this->authorizeProcess($id);
        $user = Auth::user();

        $emails = ProcessEmail::where('proposal_id', $proposal->id)
            ->with('attachments')
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->limit(self::THREAD_LIMIT)
            ->get()
            ->reverse()
            ->values();

        // The ones still unread before this open: the tabs flag them as new.
        $newIds = ProcessEmail::where('proposal_id', $proposal->id)
            ->where('user_id', $user->id)
            ->where('direction', ProcessEmail::DIRECTION_IN)
            ->whereNull('read_at')
            ->pluck('id')
            ->flip();

        // Abrir o fio é ler: os emails recebidos NA CAIXA DELA deixam de
        // contar como novos na caixa inteligente.
        ProcessEmail::where('proposal_id', $proposal->id)
            ->where('user_id', $user->id)
            ->where('direction', ProcessEmail::DIRECTION_IN)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        $owners = User::whereIn('id', $emails->pluck('user_id')->unique())->pluck('name', 'id');
        $withdrawn = $proposal->stage === 'Recusado RGPD';
        $liveDocIds = Document::whereIn('id', $emails->flatMap->attachments->pluck('document_id')->filter()->unique())->pluck('id')->flip();

        $items = $emails->map(fn (ProcessEmail $e) => [
            'kind'       => 'email',
            'id'         => $e->id,
            'direction'  => $e->direction,
            'from_email' => $e->from_email,
            'from_name'  => $e->from_name,
            'to'         => collect($e->to ?? [])->pluck('email')->all(),
            'cc'         => collect($e->cc ?? [])->pluck('email')->all(),
            'subject'    => $e->subject,
            'body'       => (string) $e->body_text,
            'sent_at'    => $e->sent_at?->format('d-m-Y H:i'),
            'sort_at'    => $e->sent_at?->toIso8601String(),
            'day'        => $e->sent_at?->toDateString(),
            'matched_by' => $e->matched_by,
            'bank_name'  => $e->bank_name,
            'mailbox_of' => $owners[$e->user_id] ?? null,
            'truncated'  => (bool) $e->truncated,
            'purged'     => $e->purged_at !== null,
            'can_reply'  => ! $withdrawn && $e->purged_at === null,
            'new'        => $newIds->has($e->id),
            'attachments' => $e->attachments->map(fn (ProcessEmailAttachment $a) => self::attachmentPayload($proposal, $a, $withdrawn, $liveDocIds->has($a->document_id)))->values()->all(),
        ]);

        // Os emails automáticos da plataforma aos bancos (desde o LF-100095
        // com Message-ID): é a eles que os bancos respondem, e sem eles a
        // resposta aparecia no fio sem a pergunta.
        $platform = ProposalEmailLog::where('proposal_id', $proposal->id)
            ->whereNotNull('message_id')
            ->where('email_type_key', 'documents_sent_to_bank')
            ->orderByDesc('sent_at')
            ->limit(50)
            ->get()
            ->map(fn (ProposalEmailLog $l) => [
                'kind'      => 'platform',
                'id'        => 'log-' . $l->id,
                'direction' => ProcessEmail::DIRECTION_OUT,
                'to'        => [$l->recipient_email],
                'bank_name' => $l->context['bank_name'] ?? $l->recipient_name,
                'subject'   => $l->subject,
                'body'      => (string) ($l->context['body_preview'] ?? ''),
                'sent_at'   => $l->sent_at?->format('d-m-Y H:i'),
                'sort_at'   => $l->sent_at?->toIso8601String(),
                'day'       => $l->sent_at?->toDateString(),
                'daily_reminder' => (bool) ($l->context['daily_reminder'] ?? false),
                'note'      => false,
            ]);

        // LF-100448: the emails sent from «Notas sobre o processo» (to the
        // client, the consultant or the partner) belong in the same
        // conversation — withParties() puts each one in its recipient's tab.
        // Only the ones that went out: a failed attempt has its own key and
        // stays in «Emails enviados». Older notes have no Message-ID and still
        // show; they just cannot be answered back into the process.
        // LF-1459: os emails do «Enviar email ao cliente» (com anexos) entram
        // da mesma maneira — guardam o Message-ID para a resposta voltar.
        $notes = ProposalEmailLog::where('proposal_id', $proposal->id)
            ->whereIn('email_type_key', [ProcessManagementController::PROCESS_NOTE_EMAIL_TYPE, \App\Services\ProcessClientEmailService::TYPE_KEY])
            ->orderByDesc('sent_at')
            ->limit(50)
            ->get()
            ->map(fn (ProposalEmailLog $l) => [
                'kind'      => 'platform',
                'id'        => 'log-' . $l->id,
                'direction' => ProcessEmail::DIRECTION_OUT,
                'to'        => [$l->recipient_email],
                'bank_name' => null,
                'subject'   => $l->subject,
                'body'      => (string) ($l->context['body_preview'] ?? ''),
                'sent_at'   => $l->sent_at?->format('d-m-Y H:i'),
                'sort_at'   => $l->sent_at?->toIso8601String(),
                'day'       => $l->sent_at?->toDateString(),
                'daily_reminder'  => false,
                'note'            => true,
                'client_email'    => $l->email_type_key === \App\Services\ProcessClientEmailService::TYPE_KEY,
                'attachments_count' => (int) ($l->context['attachments_count'] ?? 0),
                'recipient_label' => $l->recipient_name ?: $l->recipient_email,
            ]);

        $all = $items->concat($platform)->concat($notes)->sortBy('sort_at')->values();
        [$all, $parties] = self::withParties($proposal, $all);

        $summaries = ProcessEmailSummary::where('proposal_id', $proposal->id)->get()->mapWithKeys(fn ($s) => [
            $s->day->toDateString() => [
                'text'  => $s->summary,
                'stale' => self::summaryIsStale($s, ProcessEmailSummarizer::dayFingerprint($proposal, $s->day->toDateString())),
            ],
        ]);

        return response()->json([
            // The envelope count after this read, for the header (LF-100372).
            'unread'              => self::unreadCount($user),
            'mailbox'             => self::mailboxPayload($user),
            'send'                => self::sendState($user, $proposal),
            'ai_enabled'          => ProcessEmailSummarizer::enabled() && ! $withdrawn,
            'ai_notice'           => self::AI_NOTICE,
            'items'               => $all,
            'parties'             => $parties,
            'summaries'           => $summaries,
            'document_categories' => $withdrawn ? [] : self::documentCategories($proposal),
            'holders'             => self::holderOptions($proposal),
            'suggested_recipients' => self::suggestedRecipients($proposal),
            'token'               => \App\Services\BankEmailCorrelation::token($proposal),
        ]);
    }

    /**
     * O que o compositor de email precisa (caixa, estado de envio, destinatários
     * sugeridos, categorias para «Guardar como documento»): o mesmo que o fio
     * devolve, sem os emails. Usado pela timeline do processo (LF-100452).
     * A autorização é a de quem chama (ProcessEmailAccess::allows).
     */
    public static function composerContext(User $user, Proposal $proposal): array
    {
        $withdrawn = $proposal->stage === 'Recusado RGPD';

        return [
            'ai_enabled'           => ProcessEmailSummarizer::enabled() && ! $withdrawn,
            'unread'               => self::unreadCount($user),
            'mailbox'              => self::mailboxPayload($user),
            'send'                 => self::sendState($user, $proposal),
            'document_categories'  => $withdrawn ? [] : self::documentCategories($proposal),
            'holders'              => self::holderOptions($proposal),
            'suggested_recipients' => self::suggestedRecipients($proposal),
            'token'                => \App\Services\BankEmailCorrelation::token($proposal),
        ];
    }

    /** Escrever ou responder, pela caixa dela. */
    public function send(Request $request, ProcessEmailSender $sender, $id): JsonResponse
    {
        $proposal = $this->authorizeProcess($id);

        $data = $request->validate([
            'to'          => 'required|array|min:1|max:' . ProcessEmailSender::MAX_RECIPIENTS,
            'to.*'        => 'required|string|email|max:254',
            'cc'          => 'nullable|array|max:' . ProcessEmailSender::MAX_RECIPIENTS,
            'cc.*'        => 'string|email|max:254',
            'subject'     => 'nullable|string|max:200',
            'body'        => 'required|string|max:50000',
            'reply_to_id' => 'nullable|integer',
        ]);

        if ($proposal->stage === 'Recusado RGPD') {
            abort(403, 'O titular retirou o consentimento RGPD: este processo já não aceita dados novos do cliente.', ['X-Refusal-Reason' => '1']);
        }

        $replyTo = null;
        if (! empty($data['reply_to_id'])) {
            // Só um email DESTE processo: um id de outro processo é um 404.
            $replyTo = ProcessEmail::where('proposal_id', $proposal->id)->whereNull('purged_at')->findOrFail((int) $data['reply_to_id']);
        } elseif (trim((string) ($data['subject'] ?? '')) === '') {
            throw ValidationException::withMessages(['subject' => 'Escreve o assunto.']);
        }

        $email = $sender->send(
            Auth::user(),
            $proposal,
            $data['to'],
            $data['cc'] ?? [],
            (string) ($data['subject'] ?? ''),
            $data['body'],
            $replyTo,
        );

        if ($email === null) {
            // It left but was not recorded: say it was sent, so she does not
            // send it again; the copy in Sent brings it to the thread.
            return response()->json(['success' => true, 'id' => null, 'message' => 'Email enviado. Ainda não aparece no processo: entra na próxima leitura da tua caixa — não o voltes a enviar.']);
        }

        return response()->json(['success' => true, 'id' => $email->id, 'message' => 'Email enviado.']);
    }

    /** Resumo por IA de um dia do processo (LF-100393). */
    public function summarize(Request $request, ProcessEmailSummarizer $summarizer, $id): JsonResponse
    {
        $proposal = $this->authorizeProcess($id);

        $data = $request->validate(['day' => 'required|date_format:Y-m-d']);
        if ($proposal->stage === 'Recusado RGPD') {
            abort(403, 'O titular retirou o consentimento RGPD: este processo já não aceita dados novos do cliente.', ['X-Refusal-Reason' => '1']);
        }

        try {
            $summary = $summarizer->summarize($proposal, $data['day'], Auth::user());
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['summary' => $e->getMessage()]);
        }

        return response()->json(['day' => $data['day'], 'text' => $summary->summary, 'stale' => false]);
    }

    // ------------------------------------------------------------------
    // Anexos
    // ------------------------------------------------------------------

    /**
     * Abre (ou descarrega, com ?download=1) um anexo guardado. Servido com o
     * tipo que verificámos à entrada, nosniff e CSP sandbox: um ficheiro de
     * terceiros nunca corre como página da nossa origem.
     */
    public function attachment(Request $request, $id, $attachmentId)
    {
        $proposal = $this->authorizeProcess($id);

        $attachment = ProcessEmailAttachment::where('proposal_id', $proposal->id)->findOrFail((int) $attachmentId);
        $content = AttachmentStore::read($attachment);
        if ($content === null) {
            abort(404, 'Ficheiro não encontrado.');
        }

        $name = AttachmentStore::downloadName($attachment);
        $ascii = Str::ascii($name);
        $disposition = $request->boolean('download') ? 'attachment' : 'inline';

        $headers = [
            'Content-Type'           => array_key_exists((string) $attachment->mime, AttachmentStore::ALLOWED) ? $attachment->mime : 'application/octet-stream',
            'Content-Disposition'    => HeaderUtils::makeDisposition($disposition, $name, $ascii !== '' ? str_replace(['/', '\\', '%'], '_', $ascii) : 'anexo'),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'private, no-cache, no-store, must-revalidate',
        ];
        // Nas imagens, sandbox. Num PDF não: o leitor de PDF do Chrome não abre
        // num documento em sandbox, e os bytes já foram verificados (%PDF-),
        // como os documentos do processo, que também não o levam.
        if (str_starts_with((string) $attachment->mime, 'image/')) {
            $headers['Content-Security-Policy'] = 'sandbox';
        }

        return response($content, 200, $headers);
    }

    /**
     * «Guardar como documento»: o anexo passa a documento do processo, na
     * categoria escolhida, como UPLOAD DA EQUIPA — já validado, fora do ciclo
     * de validação (created_by != null), como o «Guardar como documento» dos
     * ficheiros do WhatsApp depois do #434. Mesmo caminho do upload da equipa
     * para uma categoria (FundingDocumentRequestService, cifrado no disco
     * privado). O anexo fica onde está; o documento é uma cópia com o seu
     * próprio ciclo e expurgo.
     */
    public function saveAsDocument(Request $request, $id, $attachmentId): JsonResponse
    {
        $proposal = $this->authorizeProcess($id);

        $validated = $request->validate([
            'funding_required_document_id' => 'required|integer',
            'holder_id'                    => 'nullable|integer',
        ]);

        $attachment = ProcessEmailAttachment::where('proposal_id', $proposal->id)->findOrFail((int) $attachmentId);

        $requiredDoc = collect(self::documentCategories($proposal, asModels: true))
            ->firstWhere('id', (int) $validated['funding_required_document_id']);
        if (! $requiredDoc) {
            throw ValidationException::withMessages(['funding_required_document_id' => 'Essa categoria não pertence a este processo.']);
        }

        $holderId = null;
        if ($requiredDoc->is_per_holder) {
            $holderId = (int) ($validated['holder_id'] ?? 0);
            $proposal->loadProposalDetails();
            if (! ($proposal->proposalDetails?->accountHolders?->contains('id', $holderId) ?? false)) {
                throw ValidationException::withMessages(['holder_id' => 'Escolhe o titular a quem pertence este documento.']);
            }
        }

        $document = DB::transaction(function () use ($proposal, $attachment, $requiredDoc, $holderId) {
            // Sob o bloqueio do processo, como o writeUnlessRgpdWithdrawn: ou o
            // documento nasce antes de uma retirada e o expurgo apanha-o, ou a
            // retirada acabou primeiro e ele não nasce.
            if (Proposal::whereKey($proposal->id)->lockForUpdate()->value('stage') === 'Recusado RGPD') {
                abort(403, 'O titular retirou o consentimento RGPD: este processo já não aceita dados novos do cliente.', ['X-Refusal-Reason' => '1']);
            }

            $fresh = ProcessEmailAttachment::whereKey($attachment->id)->lockForUpdate()->first();
            if ($fresh->document_id && Document::whereKey($fresh->document_id)->exists()) {
                throw ValidationException::withMessages(['file' => 'Este anexo já foi guardado como documento do processo.']);
            }
            $content = $fresh->status === ProcessEmailAttachment::STATUS_STORED ? AttachmentStore::read($fresh) : null;
            if ($content === null) {
                throw ValidationException::withMessages(['file' => 'Só um PDF ou uma imagem (JPG/PNG) até 16 MB pode seguir para os documentos do processo.']);
            }

            $tmp = tempnam(sys_get_temp_dir(), 'pemail');
            try {
                file_put_contents($tmp, $content);
                $name = AttachmentStore::downloadName($fresh);
                $asUpload = new UploadedFile($tmp, $name, $fresh->mime, null, true);

                $document = FundingDocumentRequestService::storeUploadedDocument($asUpload, $proposal, $requiredDoc, $holderId);
                $document->update(['submitted_at' => now(), 'created_by' => Auth::id()]);
            } finally {
                @unlink($tmp);
            }

            $fresh->update(['document_id' => $document->id]);

            return $document;
        });

        Log::info('Anexo de email guardado como documento do processo', [
            'proposal_id'   => $proposal->id,
            'attachment_id' => $attachment->id,
            'document_id'   => $document->id,
        ]);

        return response()->json(['success' => true, 'document_id' => $document->id, 'message' => 'Anexo guardado nos documentos do processo.']);
    }

    // ------------------------------------------------------------------
    // Auxiliares
    // ------------------------------------------------------------------

    /**
     * Os emails recebidos por ler na caixa inteligente dela: os mesmos que a
     * página mostra (os seus processos, os últimos INBOX_DAYS dias), para o
     * número no envelope nunca apontar para uma lista vazia.
     */
    public static function unreadCount(User $user): int
    {
        return ProcessEmail::where('user_id', $user->id)
            ->where('direction', ProcessEmail::DIRECTION_IN)
            ->whereNull('read_at')
            ->whereNull('purged_at')
            ->where('sent_at', '>=', now()->subDays(self::INBOX_DAYS)->startOfDay())
            ->whereIn('proposal_id', ProcessEmailAccess::scopeProposals(Proposal::query(), $user)->select('id'))
            ->count();
    }

    public static function mailboxPayload(User $user): array
    {
        $mailbox = UserMailbox::where('user_id', $user->id)->first();

        return [
            'connected'       => (bool) $mailbox,
            'email'           => $mailbox?->email ?? mb_strtolower((string) $user->email),
            'status'          => $mailbox?->status,
            // A leitura parou (palavra-passe recusada, ou guardada com uma
            // APP_KEY que já não é a atual): a página mostra a faixa «Volta a
            // ligar a tua caixa de email».
            'needs_reconnect' => $mailbox?->status === UserMailbox::STATUS_AUTH_FAILED,
            'reconnect_reason' => $mailbox?->status === UserMailbox::STATUS_AUTH_FAILED
                ? ($mailbox->last_error_code === MailboxException::CREDENTIAL
                    ? 'A palavra-passe guardada deixou de poder ser lida pela plataforma (mudança de chave de cifra).'
                    : 'O servidor de email recusou a palavra-passe guardada (foi mudada ou expirou).')
                : null,
            'last_success_at' => $mailbox?->last_success_at?->format('d-m-Y H:i'),
            'last_error'      => $mailbox && $mailbox->last_error_code ? self::errorLabel($mailbox->last_error_code) : null,
            'imap_host'       => config('process_email.imap.host'),
        ];
    }

    private static function errorLabel(string $code): string
    {
        return match ($code) {
            MailboxException::AUTH       => 'o servidor recusou a palavra-passe',
            MailboxException::CREDENTIAL => 'a palavra-passe guardada já não é válida',
            MailboxException::CONNECTION => 'sem ligação ao servidor de email',
            default                      => 'erro ao ler a caixa',
        };
    }

    private static function sendState(User $user, Proposal $proposal): array
    {
        $mailbox = UserMailbox::where('user_id', $user->id)->first();
        $reason = match (true) {
            $proposal->stage === 'Recusado RGPD' => 'O titular retirou o consentimento RGPD.',
            ! EmailNotificationService::isEnabled('process_email_reply') => 'O envio de emails a partir dos processos está desligado em Definições de Email.',
            ! $mailbox => 'Liga a tua caixa de email para escrever a partir do processo.',
            $mailbox->status !== UserMailbox::STATUS_ACTIVE => 'A tua caixa de email deixou de aceitar a palavra-passe. Volta a ligá-la.',
            default => null,
        };

        return ['allowed' => $reason === null, 'reason' => $reason, 'from' => $mailbox?->email];
    }

    public static function attachmentPayload(Proposal $proposal, ProcessEmailAttachment $a, bool $withdrawn, bool $savedCopyExists): array
    {
        $stored = $a->status === ProcessEmailAttachment::STATUS_STORED;
        $url = $stored ? route('process.email.attachment', ['id' => $proposal->id, 'attachmentId' => $a->id]) : null;

        return [
            'id'                => $a->id,
            'name'              => $stored ? AttachmentStore::downloadName($a) : ($a->original_name ?? 'Anexo'),
            'size_label'        => AttachmentStore::sizeLabel($a->size !== null ? (int) $a->size : null),
            'status'            => $a->status,
            'refusal'           => $a->status === ProcessEmailAttachment::STATUS_REFUSED
                ? (AttachmentStore::REFUSAL_REASONS[$a->refusal_reason] ?? 'não guardado')
                : null,
            'url'               => $url,
            'download_url'      => $url ? $url . '?download=1' : null,
            'saved_document_id' => $savedCopyExists ? $a->document_id : null,
            'can_save'          => $stored && ! $withdrawn && ! $savedCopyExists,
        ];
    }

    /**
     * As categorias de documento do processo (as do tipo de financiamento, com
     * o mesmo recurso ao Crédito Pessoal do detalhe). O Cartão de Cidadão fica
     * de fora: guarda-se por lados (frente/verso), um caminho próprio.
     */
    private static function documentCategories(Proposal $proposal, bool $asModels = false): array
    {
        $proposal->loadProposalDetails();
        $type = $proposal->proposalDetails?->financing_type ?? '';
        $docs = FundingRequiredDocument::forType($type)->get();
        if ($docs->isEmpty()) {
            $docs = FundingRequiredDocument::forType('Crédito Pessoal')->get();
        }
        $docs = $docs->reject(fn ($d) => $d->isCcSlot())->values();

        return $asModels
            ? $docs->all()
            : $docs->map(fn ($d) => ['id' => $d->id, 'title' => $d->title, 'is_per_holder' => (bool) $d->is_per_holder])->all();
    }

    private static function holderOptions(Proposal $proposal): array
    {
        $proposal->loadProposalDetails();

        return collect($proposal->proposalDetails?->accountHolders ?? [])
            ->sortByDesc(fn ($h) => (bool) $h->first_holder)
            ->values()
            ->map(fn ($h, $i) => ['id' => $h->id, 'label' => ($h->first_holder ? '1.º titular' : ($i + 1) . '.º titular') . ($h->name ? ' — ' . $h->name : '')])
            ->all();
    }

    /** Para «Novo email»: os bancos já contactados neste processo e os titulares. */
    private static function suggestedRecipients(Proposal $proposal): array
    {
        $banks = ProposalEmailLog::where('proposal_id', $proposal->id)
            ->where('email_type_key', 'documents_sent_to_bank')
            ->orderByDesc('sent_at')
            ->get(['recipient_name', 'recipient_email'])
            ->unique('recipient_email')
            ->filter(fn ($l) => filter_var($l->recipient_email, FILTER_VALIDATE_EMAIL))
            ->map(fn ($l) => ['email' => mb_strtolower($l->recipient_email), 'label' => $l->recipient_name ?: $l->recipient_email]);

        $proposal->loadProposalDetails();
        $holders = collect($proposal->proposalDetails?->accountHolders ?? [])
            ->filter(fn ($h) => filter_var($h->email, FILTER_VALIDATE_EMAIL))
            ->map(fn ($h) => ['email' => mb_strtolower($h->email), 'label' => ($h->name ?: 'Titular')]);

        return $banks->concat($holders)->unique('email')->values()->all();
    }

    /**
     * Who each email is with, for the tabs of the «Email do processo» card:
     * a bank contacted in this process (the same domain rule as «banco
     * respondeu»), the client (a holder's email), or «Outros». A received email
     * belongs to its sender; one she sent, to its recipients.
     *
     * @return array{0: \Illuminate\Support\Collection, 1: array<int, array{key: string, label: string, kind: string, count: int, new: int, recipient: ?string}>}
     */
    private static function withParties(Proposal $proposal, $items): array
    {
        $matcher = app(\App\Services\ProcessEmail\ProcessEmailMatcher::class);
        $proposal->loadProposalDetails();
        $holderEmails = collect($proposal->proposalDetails?->accountHolders ?? [])
            ->pluck('email')
            ->filter(fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL))
            ->map(fn ($e) => mb_strtolower(trim($e)))
            ->values();

        $bankCache = [];
        $bankOf = function (?string $address) use (&$bankCache, $matcher, $proposal): ?string {
            $address = mb_strtolower(trim((string) $address));
            if ($address === '') {
                return null;
            }
            if (! array_key_exists($address, $bankCache)) {
                $bankCache[$address] = $matcher->bankFor($proposal, $address);
            }

            return $bankCache[$address];
        };

        $parties = [];
        $items = $items->map(function (array $item) use (&$parties, $holderEmails, $bankOf) {
            $addresses = $item['direction'] === ProcessEmail::DIRECTION_IN
                ? [$item['from_email'] ?? null]
                : array_merge($item['to'] ?? [], $item['cc'] ?? []);
            $addresses = array_values(array_filter(array_map(fn ($a) => mb_strtolower(trim((string) $a)), $addresses)));

            // A bank the row names (stored on the email, or the bank send it
            // logs) wins; then a bank's domain, but only on addresses that are
            // not a holder's: a holder's exact address is the client even at a
            // bank's domain (LF-100448: a client may work at the bank she is
            // borrowing from), while an email to the bank with her in Cc stays
            // with the bank.
            $bank = $item['bank_name'] ?? null;
            $isHolder = (bool) array_intersect($addresses, $holderEmails->all());
            foreach (array_diff($addresses, $holderEmails->all()) as $address) {
                $bank ??= $bankOf($address);
            }

            if ($bank) {
                [$key, $label, $kind] = ['bank:' . $bank, $bank, 'bank'];
            } elseif ($isHolder) {
                [$key, $label, $kind] = ['client', 'Cliente', 'client'];
            } else {
                [$key, $label, $kind] = ['other', 'Outros', 'other'];
            }

            $parties[$key] ??= ['key' => $key, 'label' => $label, 'kind' => $kind, 'count' => 0, 'new' => 0, 'recipient' => null];
            $parties[$key]['count']++;
            $parties[$key]['new'] += ! empty($item['new']) ? 1 : 0;
            // «Novo email» in this tab writes to whoever this conversation is
            // with: the latest address seen (items come oldest first). A process
            // note is not that conversation — a note to the consultant must not
            // turn «Outros» into an email to him (LF-100448).
            if ($addresses !== [] && empty($item['note'])) {
                $parties[$key]['recipient'] = $addresses[0];
            }
            $item['party'] = $key;

            return $item;
        });

        if (isset($parties['client']) && $holderEmails->isNotEmpty()) {
            $parties['client']['recipient'] = $holderEmails->first();
        }

        $order = ['client' => 0, 'bank' => 1, 'other' => 2];
        $parties = collect($parties)
            ->sortBy(fn ($p) => [$order[$p['kind']], $p['label']])
            ->values()
            ->all();

        return [$items, $parties];
    }

    /**
     * Um email novo nesse dia (ou um que saiu) desatualiza o resumo — contado
     * sobre TODOS os emails do dia, não só os que foram ao modelo.
     *
     * @param  array{count: int, last_id: int}  $day
     */
    private static function summaryIsStale(ProcessEmailSummary $summary, array $day): bool
    {
        return $day['count'] !== (int) $summary->email_count
            || $day['last_id'] !== (int) $summary->last_email_id;
    }

    private static function processLabel(Proposal $proposal): string
    {
        return trim((string) $proposal->number) !== '' ? (string) $proposal->number : ('P' . $proposal->id);
    }

    private static function firstHolderName(Proposal $proposal): ?string
    {
        $proposal->loadProposalDetails();
        $holders = $proposal->proposalDetails?->accountHolders;
        $first = $holders?->firstWhere('first_holder', true) ?? $holders?->first();

        return $first?->name;
    }

    private static function dayLabel(string $day): string
    {
        $date = Carbon::parse($day);
        if ($date->isToday()) {
            return 'Hoje';
        }
        if ($date->isYesterday()) {
            return 'Ontem';
        }

        return $date->format('d-m-Y');
    }
}

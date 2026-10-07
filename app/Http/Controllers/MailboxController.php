<?php

namespace App\Http\Controllers;

use App\Models\ProcessEmail;
use App\Models\ProcessEmailAttachment;
use App\Models\Proposal;
use App\Models\User;
use App\Models\UserMailbox;
use App\Services\EmailNotificationService;
use App\Services\MockModeService;
use App\Services\ProcessEmail\AttachmentStore;
use App\Services\ProcessEmail\MailboxEmailSender;
use App\Services\ProcessEmail\MailboxLinker;
use App\Services\ProcessEmail\ProcessEmailSender;
use App\Services\ProcessEmail\ProcessEmailSummarizer;
use App\Support\ProcessEmailAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * LF-100454 — a página Email é a caixa de email de cada gestora dentro da app:
 * todos os emails da caixa ligada (entrada e enviados), pesquisa, leitura,
 * responder / responder a todos / encaminhar / escrever, e «Ligar a um
 * processo» num email que não é de nenhum.
 *
 * Quem: quem pode ligar uma caixa (ProcessEmailAccess::canUseMailbox — a regra
 * dos Bancos Mutuantes); os outros recebem 404, como na caixa do #450. Cada
 * ação só alcança emails DA PRÓPRIA caixa (user_id): a caixa de uma gestora
 * nunca é vista por outra pessoa, nem pelo CEO. Um email ligado a um processo
 * vê-se também no processo (timeline, #512), com a regra do processo.
 *
 * Nenhuma ação aqui lê a caixa por IMAP: a leitura é do scheduler
 * (process-email:poll). Só o envio fala com o servidor de email no pedido —
 * o SMTP tem de responder para ela saber se o email saiu.
 */
class MailboxController extends Controller
{
    public const PER_PAGE = 25;

    /** Total dos anexos que um encaminhamento leva. */
    public const MAX_FORWARD_BYTES = 20 * 1024 * 1024;

    public const FOLDERS = ['todos', 'recebidos', 'enviados', 'por_ler'];

    /** «A ler a caixa…» só até tantos minutos depois da vez pedida. */
    public const PENDING_WINDOW_MINUTES = 2;

    /** Pode ligar uma caixa e abrir a página Email. */
    private function assertCanUseMailbox(): User
    {
        $user = Auth::user();
        if (! ProcessEmailAccess::canUseMailbox($user)) {
            abort(404);
        }
        MockModeService::ensureNotMockMode();

        return $user;
    }

    /** Um email da caixa DELA (nunca de outra pessoa: 404, não 403). */
    private function ownEmail(User $user, $emailId): ProcessEmail
    {
        return ProcessEmail::where('user_id', $user->id)
            ->whereNull('purged_at')
            ->findOrFail((int) $emailId);
    }

    public function index(Request $request): Response
    {
        $user = $this->assertCanUseMailbox();

        $folder = in_array($request->query('pasta'), self::FOLDERS, true) ? $request->query('pasta') : 'todos';
        $search = trim(mb_substr((string) $request->query('q', ''), 0, 100));
        $mailbox = UserMailbox::where('user_id', $user->id)->first();

        $selected = null;
        if ($mailbox && $request->filled('email')) {
            $email = ProcessEmail::where('user_id', $user->id)->whereNull('purged_at')->with('attachments')->find((int) $request->query('email'));
            if ($email) {
                // Abrir é ler (na plataforma; o servidor de email não é tocado —
                // a leitura é em EXAMINE, só de leitura).
                if ($email->direction === ProcessEmail::DIRECTION_IN && $email->read_at === null) {
                    $email->forceFill(['read_at' => now()])->save();
                }
                $selected = $this->detailPayload($user, $email);
            }
        }

        $emails = null;
        if ($mailbox) {
            $query = ProcessEmail::where('user_id', $user->id)
                ->whereNull('purged_at')
                ->withCount('attachments');

            match ($folder) {
                'recebidos' => $query->where('direction', ProcessEmail::DIRECTION_IN),
                'enviados'  => $query->where('direction', ProcessEmail::DIRECTION_OUT),
                'por_ler'   => $query->where('direction', ProcessEmail::DIRECTION_IN)->whereNull('read_at'),
                default     => null,
            };

            if ($search !== '') {
                $like = '%' . addcslashes($search, '\\%_') . '%';
                $query->where(fn ($q) => $q->where('subject', 'like', $like)
                    ->orWhere('from_email', 'like', $like)
                    ->orWhere('from_name', 'like', $like)
                    ->orWhere('to', 'like', $like)
                    ->orWhere('body_text', 'like', $like));
            }

            $page = $query->orderByDesc('sent_at')->orderByDesc('id')
                ->paginate(self::PER_PAGE)
                ->withQueryString();

            $processes = $this->processesFor($user, $page->getCollection()->pluck('proposal_id')->filter()->unique()->all());

            $emails = [
                'data'         => $page->getCollection()->map(fn (ProcessEmail $e) => $this->listPayload($e, $processes))->values()->all(),
                'current_page' => $page->currentPage(),
                'last_page'    => $page->lastPage(),
                'total'        => $page->total(),
                'prev_url'     => $page->previousPageUrl(),
                'next_url'     => $page->nextPageUrl(),
            ];
        }

        return Inertia::render('ProcessEmail/Inbox', [
            'mailbox'  => self::mailboxState($user, $mailbox),
            'emails'   => $emails,
            'selected' => $selected,
            'filters'  => ['pasta' => $folder, 'q' => $search],
            'unread'   => ProcessEmailController::unreadCount($user),
            'send'     => self::sendState($mailbox),
        ]);
    }

    /**
     * Escrever, responder, responder a todos, encaminhar. Num email de um
     * processo que ela gere, a resposta (e o encaminhamento) sai pelo processo
     * — com o token e no fio do processo, pelo interruptor
     * process_email_reply. O resto sai pela caixa (mailbox_email_send).
     */
    public function send(Request $request, MailboxEmailSender $mailboxSender, ProcessEmailSender $processSender): JsonResponse
    {
        $user = $this->assertCanUseMailbox();

        $data = $request->validate([
            'mode'     => 'required|in:new,reply,reply_all,forward',
            'email_id' => 'nullable|required_unless:mode,new|integer',
            'to'       => 'required|array|min:1|max:' . ProcessEmailSender::MAX_RECIPIENTS,
            'to.*'     => 'required|string|email|max:254',
            'cc'       => 'nullable|array|max:' . ProcessEmailSender::MAX_RECIPIENTS,
            'cc.*'     => 'string|email|max:254',
            'subject'  => 'nullable|string|max:200',
            'body'     => 'required|string|max:50000',
        ]);

        $original = $data['mode'] !== 'new' ? $this->ownEmail($user, $data['email_id']) : null;
        $forward = $data['mode'] === 'forward';
        $files = $forward ? $this->forwardFiles($original) : [];

        $proposal = self::processRoute($user, $original);
        if ($proposal) {
            if ($proposal->stage === 'Recusado RGPD') {
                abort(403, 'O titular retirou o consentimento RGPD: este processo já não aceita dados novos do cliente.', ['X-Refusal-Reason' => '1']);
            }
            $email = $processSender->send(
                $user,
                $proposal,
                $data['to'],
                $data['cc'] ?? [],
                $forward ? MailboxEmailSender::prefixedSubject('Enc: ', $original->subject) : '',
                $data['body'],
                $forward ? null : $original,
                $files,
            );
        } else {
            $subject = match ($data['mode']) {
                'new'     => (string) ($data['subject'] ?? ''),
                'forward' => MailboxEmailSender::prefixedSubject('Enc: ', $original->subject),
                default   => MailboxEmailSender::prefixedSubject('Re: ', $original->subject),
            };
            $email = $mailboxSender->send($user, $data['to'], $data['cc'] ?? [], $subject, $data['body'], $forward ? null : $original, $files);
        }

        if ($email === null) {
            return response()->json(['success' => true, 'id' => null, 'message' => 'Email enviado. Ainda não aparece na lista: entra na próxima leitura da tua caixa — não o voltes a enviar.']);
        }

        return response()->json(['success' => true, 'id' => $email->id, 'message' => 'Email enviado.']);
    }

    /** «Ligar a um processo» (manual). */
    public function link(Request $request, MailboxLinker $linker, $emailId)
    {
        $user = $this->assertCanUseMailbox();
        $data = $request->validate(['proposal_id' => 'required|integer']);

        $email = $this->ownEmail($user, $emailId);
        $proposal = ProcessEmailAccess::scopeProposals(Proposal::query(), $user)->find((int) $data['proposal_id']);
        if (! $proposal) {
            throw ValidationException::withMessages(['proposal_id' => 'Escolhe um dos teus processos.']);
        }

        $linker->link($user, $email, $proposal);

        return redirect()->back()->with('success', 'Email ligado ao processo ' . self::processLabel($proposal) . '.');
    }

    /** O seletor de «Ligar a um processo»: os processos dela, por número ou titular. */
    public function processSearch(Request $request): JsonResponse
    {
        $user = $this->assertCanUseMailbox();
        $term = trim(mb_substr((string) $request->query('q', ''), 0, 60));

        $query = ProcessEmailAccess::scopeProposals(Proposal::query(), $user)
            ->where(fn ($q) => $q->whereNull('stage')->orWhere('stage', '!=', 'Recusado RGPD'));
        if ($term !== '') {
            $like = '%' . addcslashes($term, '\\%_') . '%';
            $query->where(function ($q) use ($like, $term) {
                $q->where('number', 'like', $like)
                    ->orWhereIn('id', DB::table('funding_proposals')
                        ->join('account_holders', 'account_holders.funding_proposal_id', '=', 'funding_proposals.id')
                        ->where('account_holders.name', 'like', $like)
                        ->select('funding_proposals.proposal_id'));
                if (ctype_digit($term)) {
                    $q->orWhere('id', (int) $term);
                }
            });
        }

        $proposals = $query->orderByDesc('id')->limit(20)->get();
        $holders = self::firstHolders($proposals->pluck('id')->all());

        return response()->json([
            'processes' => $proposals->map(fn (Proposal $p) => [
                'id'     => $p->id,
                'number' => self::processLabel($p),
                'holder' => $holders[$p->id] ?? null,
                'stage'  => $p->stage,
            ])->values()->all(),
        ]);
    }

    /**
     * Um anexo de um email da caixa dela. Os mesmos cabeçalhos do anexo de um
     * processo (ProcessEmailController::attachment): tipo verificado à entrada,
     * nosniff, sandbox nas imagens.
     */
    public function attachment(Request $request, $attachmentId)
    {
        $user = $this->assertCanUseMailbox();

        $attachment = ProcessEmailAttachment::findOrFail((int) $attachmentId);
        $this->ownEmail($user, $attachment->process_email_id);

        $content = AttachmentStore::read($attachment);
        if ($content === null) {
            abort(404, 'Ficheiro não encontrado.');
        }

        $name = AttachmentStore::downloadName($attachment);
        $ascii = Str::ascii($name);
        $headers = [
            'Content-Type'           => array_key_exists((string) $attachment->mime, AttachmentStore::ALLOWED) ? $attachment->mime : 'application/octet-stream',
            'Content-Disposition'    => HeaderUtils::makeDisposition($request->boolean('download') ? 'attachment' : 'inline', $name, $ascii !== '' ? str_replace(['/', '\\', '%'], '_', $ascii) : 'anexo'),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'private, no-cache, no-store, must-revalidate',
        ];
        if (str_starts_with((string) $attachment->mime, 'image/')) {
            $headers['Content-Security-Policy'] = 'sandbox';
        }

        return response($content, 200, $headers);
    }

    // ------------------------------------------------------------------
    // Auxiliares
    // ------------------------------------------------------------------

    /** O estado da caixa + «atualizado há X» (o browser conta a partir de last_success_iso). */
    public static function mailboxState(User $user, ?UserMailbox $mailbox): array
    {
        return ProcessEmailController::mailboxPayload($user) + [
            'last_success_iso' => $mailbox?->last_success_at?->toIso8601String(),
            'poll_minutes'     => max(1, (int) config('process_email.poll_minutes')),
            // «Atualizar agora» pedido e ainda por fazer: o scheduler apanha-o no próximo minuto.
            // Só na janela curta em que o scheduler a devia estar a ler: com o
            // scheduler parado, a página não diz «a ler…» para sempre (revisão
            // B do #574) — o «atualizado há X» mostra-se sempre.
            'refresh_pending'  => $mailbox && $mailbox->status === UserMailbox::STATUS_ACTIVE && $mailbox->next_poll_at
                && ! $mailbox->next_poll_at->isFuture() && $mailbox->next_poll_at->gte(now()->subMinutes(self::PENDING_WINDOW_MINUTES)),
        ];
    }

    /**
     * Por onde sai uma resposta/encaminhamento deste email: pelo PROCESSO
     * (token, fio do processo, interruptor process_email_reply) quando é de um
     * processo que ela gere; senão pela caixa (mailbox_email_send). Uma só
     * fonte para o envio (send) e para o que a página mostra (detailPayload).
     */
    private static function processRoute(User $user, ?ProcessEmail $email): ?Proposal
    {
        $proposal = $email?->proposal_id ? Proposal::find($email->proposal_id) : null;

        return $proposal && ProcessEmailAccess::allows($user, $proposal) ? $proposal : null;
    }

    private static function sendState(?UserMailbox $mailbox, string $switch = 'mailbox_email_send'): array
    {
        $reason = match (true) {
            ! $mailbox => 'Liga a tua caixa de email para escrever a partir daqui.',
            $mailbox->status !== UserMailbox::STATUS_ACTIVE => 'A tua caixa de email deixou de aceitar a palavra-passe. Volta a ligá-la.',
            ! EmailNotificationService::isEnabled($switch) => $switch === 'process_email_reply'
                ? 'O envio de emails a partir dos processos está desligado em Definições de Email.'
                : 'O envio de emails a partir da caixa está desligado em Definições de Email.',
            default => null,
        };

        return ['allowed' => $reason === null, 'reason' => $reason, 'from' => $mailbox?->email];
    }

    /**
     * Os processos dos emails da página, só os que ela gere hoje: um email
     * ligado a um processo que deixou de ser dela continua na caixa dela, mas
     * sem o número nem o link.
     *
     * @return array<int, array{id: int, number: string, url: string}>
     */
    private function processesFor(User $user, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return ProcessEmailAccess::scopeProposals(Proposal::query(), $user)
            ->whereIn('id', $ids)
            ->get()
            ->mapWithKeys(fn (Proposal $p) => [$p->id => [
                'id'     => $p->id,
                'number' => self::processLabel($p),
                'url'    => route('process.detail', ['processId' => $p->id]) . '#email-do-processo',
            ]])
            ->all();
    }

    private function listPayload(ProcessEmail $e, array $processes): array
    {
        $out = $e->direction === ProcessEmail::DIRECTION_OUT;

        return [
            'id'                => $e->id,
            'direction'         => $e->direction,
            'from'              => $out ? 'Tu' : ($e->from_name ?: $e->from_email),
            'to'                => collect($e->to ?? [])->map(fn ($a) => ($a['name'] ?? null) ?: ($a['email'] ?? ''))->filter()->values()->all(),
            'subject'           => $e->subject,
            'snippet'           => Str::limit(trim((string) preg_replace('/\s+/u', ' ', ProcessEmailSummarizer::withoutQuotes((string) $e->body_text))), 140),
            'sent_at'           => $e->sent_at?->toIso8601String(),
            'sent_label'        => self::dateLabel($e),
            'unread'            => $e->direction === ProcessEmail::DIRECTION_IN && $e->read_at === null,
            'attachments_count' => (int) $e->attachments_count,
            'process'           => $e->proposal_id ? ($processes[$e->proposal_id] ?? null) : null,
            'linked'            => $e->proposal_id !== null,
        ];
    }

    private function detailPayload(User $user, ProcessEmail $e): array
    {
        $processes = $this->processesFor($user, $e->proposal_id ? [$e->proposal_id] : []);
        $proposal = $e->proposal_id ? Proposal::find($e->proposal_id) : null;
        $withdrawn = $proposal?->stage === 'Recusado RGPD';

        return $this->listPayload($e->loadCount('attachments'), $processes) + [
            'from_email' => $e->from_email,
            'from_name'  => $e->from_name,
            'to_emails'  => collect($e->to ?? [])->pluck('email')->filter()->values()->all(),
            'cc_emails'  => collect($e->cc ?? [])->pluck('email')->filter()->values()->all(),
            'body'       => (string) $e->body_text,
            'truncated'  => (bool) $e->truncated,
            'date_label' => $e->sent_at?->format('d-m-Y H:i'),
            'can_reply'  => ! $withdrawn,
            // O estado de envio DESTE email (o interruptor do caminho por onde
            // a resposta sai), o mesmo que o send() aplica.
            'send'       => self::sendState(
                UserMailbox::where('user_id', $user->id)->first(),
                self::processRoute($user, $e) ? 'process_email_reply' : 'mailbox_email_send',
            ),
            'can_link'   => $e->proposal_id === null,
            'attachments' => $e->attachments->map(function (ProcessEmailAttachment $a) {
                $stored = $a->status === ProcessEmailAttachment::STATUS_STORED;
                $url = $stored ? route('process-email.attachment', ['attachmentId' => $a->id]) : null;

                return [
                    'id'           => $a->id,
                    'name'         => $stored ? AttachmentStore::downloadName($a) : ($a->original_name ?? 'Anexo'),
                    'size_label'   => AttachmentStore::sizeLabel($a->size !== null ? (int) $a->size : null),
                    'status'       => $a->status,
                    'refusal'      => $a->status === ProcessEmailAttachment::STATUS_REFUSED ? (AttachmentStore::REFUSAL_REASONS[$a->refusal_reason] ?? 'não guardado') : null,
                    'url'          => $url,
                    'download_url' => $url ? $url . '?download=1' : null,
                ];
            })->values()->all(),
        ];
    }

    /**
     * Os anexos que um encaminhamento leva: os que a plataforma guardou e
     * verificou (PDF/JPEG/PNG). Os recusados nunca chegaram ao disco e a
     * página di-lo antes de enviar.
     *
     * @return array<int, array{content: string, name: string, mime: string}>
     */
    private function forwardFiles(ProcessEmail $email): array
    {
        $files = [];
        $total = 0;
        foreach (ProcessEmailAttachment::where('process_email_id', $email->id)->where('status', ProcessEmailAttachment::STATUS_STORED)->get() as $attachment) {
            $content = AttachmentStore::read($attachment);
            if ($content === null) {
                continue;
            }
            $total += strlen($content);
            if ($total > self::MAX_FORWARD_BYTES) {
                throw ValidationException::withMessages(['body' => 'Os anexos deste email passam de 20 MB: encaminha-o a partir do teu programa de email.']);
            }
            $files[] = ['content' => $content, 'name' => AttachmentStore::downloadName($attachment), 'mime' => (string) $attachment->mime];
        }

        return $files;
    }

    /** @return array<int, string> proposal_id => nome do 1.º titular */
    private static function firstHolders(array $proposalIds): array
    {
        if ($proposalIds === []) {
            return [];
        }

        return DB::table('funding_proposals')
            ->join('account_holders', 'account_holders.funding_proposal_id', '=', 'funding_proposals.id')
            ->whereIn('funding_proposals.proposal_id', $proposalIds)
            ->orderByDesc('account_holders.first_holder')
            ->orderBy('account_holders.id')
            ->get(['funding_proposals.proposal_id', 'account_holders.name'])
            ->groupBy('proposal_id')
            ->map(fn ($rows) => $rows->first()->name)
            ->all();
    }

    private static function processLabel(Proposal $proposal): string
    {
        return trim((string) $proposal->number) !== '' ? (string) $proposal->number : ('P' . $proposal->id);
    }

    /** «14:05» hoje, «Ontem», «03-10» este ano, «03-10-2025» antes. */
    private static function dateLabel(ProcessEmail $e): ?string
    {
        $at = $e->sent_at;
        if (! $at) {
            return null;
        }

        return match (true) {
            $at->isToday()     => $at->format('H:i'),
            $at->isYesterday() => 'Ontem',
            $at->isCurrentYear() => $at->format('d-m'),
            default            => $at->format('d-m-Y'),
        };
    }
}

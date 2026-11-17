<?php

namespace App\Http\Controllers;

use App\Mail\ProcessClientEmailMail;
use App\Models\Document;
use App\Models\ProcessClientEmail;
use App\Models\ProcessClientEmailAttachment;
use App\Models\ProcessClientEmailLink;
use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Services\BankEmailCorrelation;
use App\Services\DocumentStorageService;
use App\Services\EmailNotificationService;
use App\Services\MockModeService;
use App\Services\ProcessClientEmailService;
use App\Services\ProcessEmail\ClientEmailMailbox;
use App\Support\GcSenderFallback;
use App\Support\MailCircuitBreaker;
use App\Support\ProcessManagementAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * «Enviar email ao cliente» a partir do processo de crédito (LF-1459).
 *
 * Em qualquer etapa, com anexos (carregados na hora ou documentos do
 * processo), aos titulares e, em cópia, ao consultor responsável. O email leva
 * o botão «Responder com o documento assinado» (ProcessClientEmailReply-
 * Controller, sem login, por token).
 *
 * Guardas, todas no servidor (o compositor só as mostra):
 *  - quem pode escrever ao cliente: ProcessManagementController::
 *    canWriteToClient (abre o processo e pode pôr nele uma nota);
 *  - o tipo «Email ao cliente a partir do processo» ligado em Definições de
 *    Email (regra da casa: nenhum email sai sem passar por lá);
 *  - processo fechado ou sem RGPD aceite por todos os titulares: a mesma
 *    recusa dos envios aos bancos e do relatório (Proposal::
 *    outgoingSendRefusal, #513/#515) — nada é gravado nem enviado;
 *  - um documento do processo só segue anexado se quem envia o pode ver
 *    (ProcessClientEmailService::attachableDocuments) e, com o consultor em
 *    cópia, se também ele o pode ver.
 */
class ProcessClientEmailController extends Controller
{
    private function authorizeWriter($id): Proposal
    {
        if (! ProcessManagementAccess::allows(Auth::user())) {
            abort(404);
        }
        MockModeService::ensureNotMockMode();

        $proposal = Proposal::where('business_sector_id', 2)->findOrFail((int) $id);
        if (! (new ProcessManagementController())->canWriteToClient($proposal)) {
            abort(403, 'Sem permissão para escrever ao cliente neste processo.');
        }

        return $proposal;
    }

    /** Porque é que nada pode sair agora deste processo para o cliente, ou null. */
    private static function refusal(Proposal $proposal): ?string
    {
        if (! EmailNotificationService::isEnabled(ProcessClientEmailService::TYPE_KEY)) {
            return 'O envio de emails ao cliente a partir do processo está desligado em Administração → Definições de Email.';
        }

        return $proposal->outgoingSendRefusal();
    }

    /** Validar documentos e fechar links: a gestão de crédito (a regra do canManageDocsValidation). */
    public static function canManageLinks($user, Proposal $proposal): bool
    {
        $role = $user->getRoleNames()->first();

        return in_array($role, ['CreditManager', 'CEO'], true)
            || ($role === 'CreditTeamManager' && ProcessManagementAccess::proposalAssignedToGc($proposal, $user));
    }

    /** O estado de um link, como a gestora o vê (open | expired | closed). */
    public static function linkState(ProcessClientEmailLink $link, Proposal $proposal, ?ProcessClientEmail $email = null): string
    {
        return match (true) {
            $link->closed_at !== null, $link->token === null, ($email?->purged_at) !== null => 'closed',
            in_array($proposal->stage, Proposal::COMPLETED_STAGES, true) => 'closed',
            $link->expired() => 'expired',
            default => 'open',
        };
    }

    /**
     * «Fechar link»: a gestora dá a resposta de um titular por terminada — a
     * página passa a dizer que o link já não está ativo.
     */
    public function closeLink(Request $request, $id, $linkId): JsonResponse
    {
        $proposal = $this->authorizeWriter($id);
        if (! self::canManageLinks(Auth::user(), $proposal)) {
            abort(403, 'Só a gestão de crédito fecha os links de resposta.');
        }

        $link = ProcessClientEmailLink::where('proposal_id', $proposal->id)->findOrFail((int) $linkId);
        if ($link->closed_at === null) {
            $link->update(['closed_at' => now(), 'closed_by' => Auth::id()]);
        }

        return response()->json(['success' => true, 'message' => 'Link de resposta fechado.']);
    }

    private static function processLabel(Proposal $proposal): string
    {
        return $proposal->number ?: ('GC ' . $proposal->id);
    }

    /** O estado do compositor e os emails já enviados (JSON, pedido pelo cartão). */
    public function state(Request $request, $id): JsonResponse
    {
        $proposal = $this->authorizeWriter($id);
        $user = Auth::user();

        $canViewDocuments = ProcessManagementAccess::canViewDocuments($user, $proposal);
        $recipients = ProcessClientEmailService::recipientOptions($proposal);
        $holderLabels = ProcessClientEmailService::holderLabels($recipients);

        $documents = ProcessClientEmailService::attachableDocuments($user, $proposal)
            ->map(fn (Document $d) => [
                'id'    => $d->id,
                'label' => ProcessClientEmailService::documentLabel($d, $holderLabels),
                'size'  => (int) $d->size,
            ])->values()->all();

        $sender = $proposal->clientCreditSender();
        $canValidate = self::canManageLinks($user, $proposal);

        $emails = ProcessClientEmail::where('proposal_id', $proposal->id)
            ->where('status', ProcessClientEmail::STATUS_SENT)
            ->with(['attachments.document', 'sender', 'links'])
            ->orderByDesc('sent_at')
            ->limit(30)
            ->get()
            ->map(fn (ProcessClientEmail $e) => self::emailPayload($e, $proposal, $canViewDocuments, $canValidate))
            ->values()->all();

        return response()->json([
            'refusal'          => self::refusal($proposal),
            'subject_default'  => 'Processo nº ' . self::processLabel($proposal) . ' — ',
            'sender'           => $sender ? ['name' => $sender['name'] ?? null, 'address' => $sender['address'], 'is_gc' => (bool) ($sender['is_gc'] ?? false)] : null,
            // LF-1469: com a caixa de quem escreve ligada, sai por ela (o aviso do modal diz qual).
            'mailbox'          => ($box = ClientEmailMailbox::usableFor($user, $proposal)) ? ['address' => $box['mailbox']->email, 'name' => $user->name] : null,
            // LF-1469 (ronda 4): os bancos do processo, só a quem pode «enviar aos bancos».
            'banks'            => ($pmc = new ProcessManagementController())->canEmailBanks($proposal)
                ? array_map(fn ($b) => ['id' => $b['id'], 'bank_name' => $b['bank_name'], 'email' => $b['email'], 'gestor_nome' => $b['gestor_nome']], $pmc->processBankRecipients($proposal))
                : [],
            'recipients'       => $recipients,
            'can_attach_documents' => $canViewDocuments,
            'documents'        => $documents,
            'limits'           => [
                'label'          => ProcessClientEmailService::limitsLabel(),
                'max_file_bytes' => ProcessClientEmailService::MAX_FILE_KB * 1024,
                'max_total_bytes' => ProcessClientEmailService::MAX_TOTAL_BYTES,
                'max_files'      => ProcessClientEmailService::MAX_FILES,
                'accept'         => '.pdf,.jpg,.jpeg,.png',
            ],
            'reply_days'       => ProcessClientEmailLink::REPLY_DAYS,
            // Para o aviso no compositor (consultor em cópia + documentos que
            // ele não vê); o servidor recusa na mesma no envio.
            'consultant_document_ids' => ($consultantUser = ! empty($recipients['consultant']['id']) ? \App\Models\User::find($recipients['consultant']['id']) : null)
                ? ProcessClientEmailService::attachableDocuments($consultantUser, $proposal)->pluck('id')->values()->all()
                : [],
            'can_validate'     => $canValidate && $canViewDocuments,
            'emails'           => $emails,
        ]);
    }

    /**
     * Um email ao cliente como o compositor e a timeline o mostram (LF-1469:
     * a mesma forma nos dois sítios): os destinatários, os anexos e, por
     * titular, o estado do link e o que ele devolveu. Os anexos e os
     * documentos só para quem vê os documentos do processo.
     *
     * Espera as relações attachments.document, sender e links carregadas.
     */
    public static function emailPayload(ProcessClientEmail $e, Proposal $proposal, bool $canViewDocuments, bool $canValidate): array
    {
        $sent = $e->attachments->whereIn('source', [ProcessClientEmailAttachment::SOURCE_UPLOAD, ProcessClientEmailAttachment::SOURCE_DOCUMENT]);

        return [
            'id'         => $e->id,
            'subject'    => $e->subject,
            'sent_at'    => $e->sent_at?->format('d-m-Y H:i'),
            'sent_by'    => $e->sender?->name,
            'to'         => collect($e->recipients ?? [])->map(fn ($r) => ($r['cc'] ?? false ? 'Cópia: ' : '') . (($r['kind'] ?? null) === 'bank' ? 'Banco ' : '') . ($r['name'] ?: $r['email']))->values()->all(),
            // LF-1469 (ronda 4): os bancos a quem foi, e se saiu para cada um.
            'banks'      => $e->links->whereNull('account_holder_id')->whereNull('token')->filter(fn ($l) => $l->expires_at === null)->values()
                ->map(fn (ProcessClientEmailLink $l) => ['name' => $l->recipient_name, 'sent' => $l->status === ProcessClientEmailLink::STATUS_SENT])->all(),
            'attachments_count' => $sent->count(),
            'attachments' => $canViewDocuments ? $sent->map(fn ($a) => $a->original_name ?: 'Anexo')->values()->all() : [],
            // Um link por titular, cada um com o que esse titular devolveu.
            'links' => $e->links->where('status', ProcessClientEmailLink::STATUS_SENT)->filter(fn ($l) => $l->account_holder_id !== null || $l->expires_at !== null)->values()->map(function (ProcessClientEmailLink $l) use ($e, $proposal, $canViewDocuments, $canValidate) {
                $replies = $e->attachments
                    ->where('source', ProcessClientEmailAttachment::SOURCE_REPLY)
                    ->where('process_client_email_link_id', $l->id)
                    ->filter(fn ($a) => $a->document);
                $state = self::linkState($l, $proposal, $e);

                return [
                    'id'          => $l->id,
                    'recipient'   => $l->recipient_name ?: $l->recipient_email,
                    'state'       => $state,
                    'expires_at'  => $l->expires_at?->format('d-m-Y'),
                    'last_reply_at' => $l->last_reply_at?->format('d-m-Y H:i'),
                    'files_count' => (int) $l->files_count,
                    'can_close'   => $canValidate && $state === 'open',
                    'documents'   => $canViewDocuments ? $replies->map(fn ($a) => [
                        'id'            => $a->document->id,
                        'name'          => $a->document->name,
                        'review_status' => $a->document->purged_at ? 'purged' : ($a->document->review_status ?: 'pending'),
                        'view_url'      => $a->document->purged_at ? null : $a->document->viewUrl(),
                    ])->values()->all() : [],
                ];
            })->all(),
        ];
    }

    public function send(Request $request, $id): JsonResponse
    {
        $proposal = $this->authorizeWriter($id);
        $user = Auth::user();

        $data = $request->validate([
            // LF-1469 (ronda 4): titulares, bancos do processo, ou os dois.
            // LF-1494: holder1, holder2… (a company process has one per managing partner).
            'to'             => 'nullable|array|max:50',
            'to.*'           => ['required', 'string', 'regex:/^holder\d{1,2}$/'],
            'banks'          => 'nullable|array|max:20',
            'banks.*'        => 'integer|distinct',
            'cc_consultant'  => 'nullable|boolean',
            'subject'        => 'required|string|max:200',
            'body'           => 'required|string|max:10000',
            'files'          => 'nullable|array|max:' . ProcessClientEmailService::MAX_FILES,
            'files.*'        => 'file|mimes:' . ProcessClientEmailService::MIMES . '|max:' . ProcessClientEmailService::MAX_FILE_KB,
            'document_ids'   => 'nullable|array|max:' . ProcessClientEmailService::MAX_FILES,
            'document_ids.*' => 'integer|distinct',
        ], [
            'banks.*.distinct' => 'Escolheste o mesmo banco duas vezes.',
            'subject.required' => 'Escreve o assunto.',
            'body.required' => 'Escreve a mensagem.',
            'files.max'     => 'No máximo ' . ProcessClientEmailService::MAX_FILES . ' anexos por email.',
            'files.*.mimes' => 'Os anexos têm de ser PDF, JPG ou PNG.',
            'files.*.max'   => 'Cada anexo pode ter até 10 MB.',
            'files.*.file'  => 'Um dos anexos não chegou inteiro. Tenta de novo.',
        ]);

        if (empty($data['to']) && empty($data['banks'])) {
            throw ValidationException::withMessages(['to' => 'Escolhe pelo menos um titular ou um banco.']);
        }

        // Os bancos: só quem pode «enviar aos bancos» (o mesmo predicado), e só
        // os bancos DESTE processo, com o email resolvido como no envio aos bancos.
        $banks = [];
        if (! empty($data['banks'])) {
            $pmc = new ProcessManagementController();
            if (! $pmc->canEmailBanks($proposal)) {
                abort(403, 'Sem permissão para escrever aos bancos deste processo.');
            }
            $bankOptions = collect($pmc->processBankRecipients($proposal))->keyBy('id');
            foreach (array_unique(array_map('intval', $data['banks'])) as $bankId) {
                $bank = $bankOptions->get($bankId);
                if (! $bank) {
                    throw ValidationException::withMessages(['banks' => 'Um dos bancos escolhidos não é deste processo ou não tem email.']);
                }
                $banks[] = ['email' => $bank['email'], 'name' => $bank['bank_name'], 'greeting' => $bank['gestor_nome'], 'kind' => 'bank', 'cc' => false, 'bank_name' => $bank['bank_name']];
            }
        }

        // Ficheiros ao cliente seguem a regra dos documentos do processo, como o
        // anexo de WhatsApp nas notas (addProcessNote): o Consultor e a rede
        // externa escrevem ao cliente, mas só texto (revisão A do #529).
        if ($request->hasFile('files') && ! ProcessManagementAccess::canViewDocuments($user, $proposal)) {
            abort(403, 'Não tem permissão para enviar ficheiros neste processo.');
        }

        if ($refusal = self::refusal($proposal)) {
            throw ValidationException::withMessages(['send' => $refusal]);
        }

        // Destinatários: só os do processo, com email válido.
        $options = ProcessClientEmailService::recipientOptions($proposal);
        $to = [];
        foreach (array_unique($data['to'] ?? []) as $key) {
            $holder = $options[$key] ?? null;
            if (! $holder) {
                throw ValidationException::withMessages(['to' => $key === 'holder1'
                    ? 'Este processo não tem 1.º titular.'
                    : ($key === 'holder2' ? 'Este processo não tem 2.º titular.' : 'Este destinatário já não faz parte do processo.')]);
            }
            if (! $holder['email']) {
                throw ValidationException::withMessages(['to' => 'O ' . $holder['label'] . ' não tem um email válido no processo. Corrige-o antes de enviar.']);
            }
            $to[] = ['email' => $holder['email'], 'name' => $holder['name'], 'kind' => $key, 'cc' => false, 'holder_id' => $holder['id']];
        }
        $cc = [];
        $consultant = null;
        if (! empty($data['cc_consultant'])) {
            $c = $options['consultant'];
            if (! $c || ! $c['email']) {
                throw ValidationException::withMessages(['cc_consultant' => 'O processo não tem consultor responsável com email válido.']);
            }
            $consultant = \App\Models\User::find($c['id']);
            $cc[] = ['email' => $c['email'], 'name' => $c['name'], 'kind' => 'consultant', 'cc' => true];
        }

        // Documentos do processo: cada id tem de estar na lista de quem envia.
        $documentIds = array_values(array_unique(array_map('intval', $data['document_ids'] ?? [])));
        $documents = collect();
        if ($documentIds) {
            $allowed = ProcessClientEmailService::attachableDocuments($user, $proposal)->keyBy('id');
            foreach ($documentIds as $docId) {
                if (! $allowed->has($docId)) {
                    abort(403, 'Não tens acesso a um dos documentos escolhidos, ou ele não é deste processo.');
                }
                $documents->push($allowed->get($docId));
            }

            // O consultor em cópia recebe os anexos: um documento que ele não
            // pode ver no processo não lhe chega por email.
            if ($consultant) {
                $consultantAllowed = ProcessClientEmailService::attachableDocuments($consultant, $proposal)->keyBy('id');
                if ($documents->contains(fn ($d) => ! $consultantAllowed->has($d->id))) {
                    throw ValidationException::withMessages(['cc_consultant' => 'O consultor não pode ver os documentos do processo que escolheste: tira-o da cópia ou não anexes esses documentos.']);
                }
            }
        }

        // Os bytes dos documentos do processo, lidos antes de gravar seja o que for.
        $holderLabels = ProcessClientEmailService::holderLabels($options);
        $documentFiles = [];
        foreach ($documents as $doc) {
            try {
                $stream = DocumentStorageService::getFileStream($doc);
            } catch (\Throwable $e) {
                Log::warning('Documento do processo não pôde ser lido para o email ao cliente', ['document_id' => $doc->id, 'error' => $e->getMessage()]);
                throw ValidationException::withMessages(['document_ids' => 'O ficheiro de «' . ProcessClientEmailService::documentLabel($doc, $holderLabels) . '» não está disponível no servidor. Tira-o dos anexos.']);
            }
            $documentFiles[] = [
                'document' => $doc,
                'name'     => ProcessClientEmailService::documentAttachmentName($doc),
                'mime'     => $stream['mime_type'],
                'contents' => $stream['contents'],
            ];
        }

        $uploads = $request->file('files', []);
        $total = array_sum(array_map(fn ($f) => strlen($f['contents']), $documentFiles))
            + array_sum(array_map(fn ($f) => (int) $f->getSize(), $uploads));
        if ($total > ProcessClientEmailService::MAX_TOTAL_BYTES) {
            throw ValidationException::withMessages(['files' => 'Os anexos somam mais de 20 MB. Tira algum ou envia em dois emails.']);
        }

        // Duplo clique: o mesmo email a chegar duas vezes em poucos segundos
        // não pode pôr duas mensagens iguais na caixa do cliente (a reserva
        // dos envios aos bancos, #513). A reserva é largada se o envio falhar
        // (abaixo), por isso o segundo pedido só ouve «em curso» enquanto o
        // primeiro ainda pode sair — nunca «enviado» sobre um envio que falhou.
        $claim = 'client_email_claim:' . $proposal->id . ':' . sha1(json_encode([
            $data['subject'], $data['body'], $to, $banks, $cc, $documentIds,
            array_map(fn ($f) => [$f->getClientOriginalName(), $f->getSize()], $uploads),
        ]));
        if (! Cache::add($claim, true, now()->addSeconds(20))) {
            return response()->json(['success' => false, 'in_progress' => true, 'message' => 'Este email já está a ser enviado (envio em curso): não foi repetido. Vê o resultado no cartão dentro de instantes.'], 409);
        }

        // O registo e os ficheiros entram debaixo do bloqueio do processo,
        // como os anexos aos bancos: ou entram antes de uma retirada RGPD e o
        // expurgo apanha-os, ou a retirada acabou primeiro e nada entra.
        $writtenPaths = [];
        try {
            [$email, $uploadFiles] = DB::transaction(function () use ($proposal, $user, $data, $to, $banks, $cc, $uploads, $documents, &$writtenPaths) {
                $locked = Proposal::whereKey($proposal->id)->lockForUpdate()->first();
                if (! $locked || ($refusal = $locked->outgoingSendRefusal())) {
                    throw ValidationException::withMessages(['send' => $refusal ?? 'Processo não encontrado.']);
                }

                $email = ProcessClientEmail::create([
                    'proposal_id'      => $proposal->id,
                    'user_id'          => $user->id,
                    'subject'          => trim($data['subject']),
                    'body'             => $data['body'],
                    'recipients'       => array_merge($to, array_map(fn ($b) => array_diff_key($b, ['greeting' => 1]), $banks), $cc),
                    'status'           => ProcessClientEmail::STATUS_SENDING,
                    // O Message-ID da cópia ao consultor; cada titular tem o seu.
                    'message_id'       => $cc ? BankEmailCorrelation::messageId($proposal) : null,
                ]);

                // Um link por titular destinatário.
                foreach ($to as $r) {
                    $email->links()->create([
                        'proposal_id'       => $proposal->id,
                        'account_holder_id' => $r['holder_id'],
                        'recipient_email'   => $r['email'],
                        'recipient_name'    => $r['name'],
                        'status'            => ProcessClientEmailLink::STATUS_SENDING,
                        'message_id'        => BankEmailCorrelation::messageId($proposal),
                        'token'             => ProcessClientEmailLink::generateUniqueToken(),
                        'expires_at'        => now()->addDays(ProcessClientEmailLink::REPLY_DAYS)->endOfDay(),
                    ]);
                }
                // LF-1469 (ronda 4): um email por banco, com o SEU Message-ID e
                // SEM link de resposta (account_holder_id e token a NULL: a
                // página de resposta nunca o encontra). O banco responde por
                // email, com o [LF-n] no assunto.
                foreach ($banks as $b) {
                    $email->links()->create([
                        'proposal_id'       => $proposal->id,
                        'account_holder_id' => null,
                        'recipient_email'   => $b['email'],
                        'recipient_name'    => $b['bank_name'],
                        'status'            => ProcessClientEmailLink::STATUS_SENDING,
                        'message_id'        => BankEmailCorrelation::messageId($proposal),
                        'token'             => null,
                        'expires_at'        => null,
                    ]);
                }

                $files = [];
                foreach ($uploads as $file) {
                    $stored = ProcessClientEmailService::storeUpload($proposal, $email, $file);
                    $writtenPaths[] = $stored['path'];
                    $email->attachments()->create([
                        'proposal_id'   => $proposal->id,
                        'source'        => ProcessClientEmailAttachment::SOURCE_UPLOAD,
                        'path'          => $stored['path'],
                        'original_name' => $stored['name'],
                        'mime'          => $stored['mime'],
                        'size'          => $stored['size'],
                    ]);
                    $files[] = ['name' => $stored['name'], 'mime' => $stored['mime'], 'contents' => file_get_contents($file->getRealPath())];
                }
                foreach ($documents as $doc) {
                    $email->attachments()->create([
                        'proposal_id'   => $proposal->id,
                        'source'        => ProcessClientEmailAttachment::SOURCE_DOCUMENT,
                        'document_id'   => $doc->id,
                        'original_name' => ProcessClientEmailService::documentAttachmentName($doc),
                        'mime'          => DocumentStorageService::mimeFor($doc),
                        'size'          => $doc->size,
                    ]);
                }

                return [$email, $files];
            });
        } catch (\Throwable $e) {
            Cache::forget($claim);
            // A transação desfez as linhas; um ficheiro já escrito não volta
            // com o rollback.
            ProcessClientEmailService::deletePaths($writtenPaths);
            if ($e instanceof ValidationException) {
                throw $e;
            }
            Log::error('Falha ao preparar o email ao cliente', ['proposal_id' => $proposal->id, 'error' => $e->getMessage()]);

            throw ValidationException::withMessages(['files' => 'Não foi possível guardar os anexos. Nada foi enviado — tenta de novo.']);
        }

        $files = array_merge(
            $uploadFiles,
            array_map(fn ($f) => ['name' => $f['name'], 'mime' => $f['mime'], 'contents' => $f['contents']], $documentFiles)
        );

        $sender = $proposal->clientCreditSender();
        $footerContact = $proposal->footerContact();
        $processNumber = self::processLabel($proposal);
        $gcSender = ! empty($sender['is_gc']) ? $sender : null;
        // Aos bancos o assunto leva o [LF-n] (BankEmailCorrelation::subject, como
        // no envio aos bancos e no #450): a resposta do banco volta ao processo.
        // LF-1755: per bank, with L&F's own number at that bank after the token.
        $bankSubjectFor = fn (?string $bankName) => BankEmailCorrelation::subject(
            $proposal, '', $email->subject,
            \App\Support\BankInternalNumber::for(null, $bankName, $proposal->id)
        );
        // LF-252: each titular's email carries HIS withdrawal link (his consent,
        // his NIF). Only the titular's own email: banks and copies get none.
        // An address two titulares share gets none (withdrawUrlForHolder).
        $withdrawUrls = [];
        foreach ($email->links()->whereNotNull('account_holder_id')->get() as $l) {
            $key = mb_strtolower(trim((string) $l->recipient_email));
            $url = \App\Models\ProposalRgpdConsent::withdrawUrlForHolder($proposal, (int) $l->account_holder_id);
            $withdrawUrls[$key] = array_key_exists($key, $withdrawUrls) && $withdrawUrls[$key] !== $url ? null : $url;
        }
        $build = fn (?array $from, array $toRecipients, ?string $replyUrl, ?string $deadline, string $messageId, ?string $copyFor, ?string $subject = null) => new ProcessClientEmailMail(
            subjectLine: $subject ?? $email->subject,
            bodyText: $email->body,
            processNumber: $processNumber,
            toRecipients: $toRecipients,
            files: $files,
            replyUrl: $replyUrl,
            replyDeadline: $deadline,
            footerContact: $footerContact,
            clientSender: $from,
            outgoingMessageId: $messageId,
            copyFor: $copyFor,
            rgpdWithdrawUrl: ($replyUrl !== null && $copyFor === null && count($toRecipients) === 1)
                ? ($withdrawUrls[mb_strtolower(trim((string) $toRecipients[0]['email']))] ?? null)
                : null,
        );

        // LF-1469 (decisão 2): com a caixa de quem envia ligada e utilizável, o
        // email sai pelo SMTP dela; sem ela, pela plataforma como antes (em nome
        // da GC atribuída, com o recurso dos financiamentos do #495). O tipo
        // process_client_email já foi verificado acima (refusal) para os dois.
        $box = ClientEmailMailbox::usableFor($user, $proposal);
        $mailboxBox = $box; // $box passa a null se a caixa recusar a meio; este fica
        $mailbox = $box ? app(ClientEmailMailbox::class) : null;
        $mailer = null;
        $mailboxRefused = null; // 'auth' (recusou a palavra-passe), 'not_tried' (LF-100521, limite de logins) ou 'busy' (servidor ocupado uns segundos)
        $raws = [];
        $viaMailbox = []; // Message-ID => [destinatários] dos que saíram pela caixa
        $viaPlatformAfterRefusal = []; // quem recebeu pela plataforma depois de a caixa recusar
        $usedVia = null;
        $usedFrom = null;
        $deliver = function (array $toRecipients, ?string $replyUrl, ?string $deadline, string $messageId, ?string $copyFor = null, ?string $subject = null) use ($build, $sender, $gcSender, $proposal, $user, &$box, $mailbox, &$mailer, &$mailboxRefused, &$raws, &$viaMailbox, &$viaPlatformAfterRefusal, &$usedVia, &$usedFrom) {
            if ($box) {
                try {
                    $mailer ??= $mailbox->mailer($box);
                    $from = ClientEmailMailbox::sender($box, $user);
                    $raws[] = $mailbox->send($mailer, $build($from, $toRecipients, $replyUrl, $deadline, $messageId, $copyFor, $subject));
                    $viaMailbox[$messageId] = ['to' => $toRecipients, 'subject' => $subject];
                    $usedVia ??= ProcessClientEmail::VIA_MAILBOX;
                    $usedFrom ??= $from;

                    return;
                } catch (\Throwable $e) {
                    // LF-100521: a login the guard did not even try (limite de
                    // logins falhados, ou servidor ocupado) também não enviou nada.
                    $notTried = $e instanceof \App\Mail\Transport\MailLoginsExhausted;
                    if (! $notTried && ! ClientEmailMailbox::isAuthFailure($e)) {
                        throw $e;
                    }
                    // A caixa recusou a palavra-passe (ou o login nem foi tentado):
                    // nada saiu. Daqui em diante pela plataforma (o cliente não o
                    // recebe duas vezes).
                    Log::warning($notTried
                        ? 'Caixa de email não usada no email ao cliente (limite de logins no servidor de email); segue pela plataforma'
                        : 'Caixa de email recusou a palavra-passe no email ao cliente; segue pela plataforma', ['proposal_id' => $proposal->id, 'user_id' => $user->id]);
                    $box = null;
                    $mailboxRefused = $notTried ? ($e->busy ? 'busy' : 'not_tried') : 'auth';
                }
            }

            GcSenderFallback::send(
                $gcSender,
                function (?array $from) use ($build, $sender, $toRecipients, $replyUrl, $deadline, $messageId, $copyFor, $subject, &$usedVia, &$usedFrom) {
                    Mail::send($build($from ?? $sender, $toRecipients, $replyUrl, $deadline, $messageId, $copyFor, $subject));
                    $usedVia ??= ProcessClientEmail::VIA_PLATFORM;
                    $usedFrom ??= $from ?? $sender;
                },
                ['proposal_id' => $proposal->id, 'email' => ProcessClientEmailService::TYPE_KEY],
            );
            if ($mailboxRefused) {
                foreach ($toRecipients as $r) {
                    $viaPlatformAfterRefusal[] = $r['name'] ?: $r['email'];
                }
            }
        };

        // Uma retirada RGPD pode terminar DEPOIS do commit acima e a meio dos
        // envios (não se prende a linha do processo durante o SMTP). Relê-se
        // antes de cada envio — o que ainda não saiu já não sai — e tudo o que
        // se escreve a seguir sobre o titular (registo, falha) segue a regra do
        // logBankEmail: o que o expurgo deixaria de pé, mais nada.
        $withdrawn = fn (): bool => (bool) $proposal->fresh()?->rgpdWithdrawn();

        // Um email por titular, cada um com o SEU link de resposta: um link
        // partilhado deixava o primeiro a responder fechar a porta ao outro.
        $delivered = [];
        $failed = [];
        $firstError = null;
        $stoppedByWithdrawal = false;
        foreach ($email->links()->get() as $link) {
            if ($stoppedByWithdrawal || $withdrawn()) {
                $stoppedByWithdrawal = true;
                $link->update(['status' => ProcessClientEmailLink::STATUS_FAILED, 'token' => null, 'error' => null]);
                continue;
            }
            $isBank = $link->account_holder_id === null;
            try {
                if ($isBank) {
                    $greeting = collect($banks)->firstWhere('email', $link->recipient_email)['greeting'] ?? null;
                    $deliver([['email' => $link->recipient_email, 'name' => $greeting ?: $link->recipient_name]], null, null, $link->message_id, null, $bankSubjectFor($link->recipient_name));
                } else {
                    $deliver(
                        [['email' => $link->recipient_email, 'name' => $link->recipient_name]],
                        route('public.client-email-reply.show', ['token' => $link->token]),
                        $link->expires_at->format('d-m-Y'),
                        $link->message_id,
                    );
                }
                $link->update(['status' => ProcessClientEmailLink::STATUS_SENT]);
                $delivered[] = $link;
            } catch (\Throwable $e) {
                $firstError ??= $e;
                Log::warning('Email ao cliente a partir do processo não saiu para um titular', ['proposal_id' => $proposal->id, 'link_id' => $link->id]);
                $gone = $withdrawn();
                // O link de um email que não saiu não pode abrir. A mensagem do
                // relay pode citar o endereço: com a retirada feita, não fica.
                $link->update(['status' => ProcessClientEmailLink::STATUS_FAILED, 'token' => null, 'error' => $gone ? null : mb_substr($e->getMessage(), 0, 500)]);
                if (! $gone && $isBank) {
                    // A falha a um banco fica onde as falhas aos bancos ficam.
                    ProcessManagementController::logBankEmail($proposal, [
                        'recipient_email' => $link->recipient_email,
                        'recipient_name'  => $link->recipient_name,
                        'subject'         => $bankSubjectFor($link->recipient_name),
                        'context'         => [
                            'bank_name'       => $link->recipient_name,
                            'failed'          => true,
                            'failure_reason'  => \Illuminate\Support\Str::limit($e->getMessage(), 300),
                            'body_preview'    => ProcessManagementController::emailBodyPreview($email->body),
                            'client_email_id' => $email->id,
                        ],
                    ], null, ProcessManagementController::BANK_EMAIL_FAILED_TYPE);
                } elseif (! $gone) {
                    ProposalEmailLog::recordClientFailure($proposal, ProcessClientEmailService::TYPE_KEY, $link->recipient_email, $link->recipient_name, $e->getMessage(), $email->subject);
                }
                $failed[] = $link->recipient_name ?: $link->recipient_email;
            }
        }
        ProposalEmailLog::takeRecordedFailures($proposal->id);
        $gone = $withdrawn();

        if ($delivered === []) {
            Cache::forget($claim);

            // Nada saiu: os ficheiros carregados não ficam a ocupar o disco, e
            // a falha fica onde a equipa a procura (LF-1133: o aviso no
            // processo e «Emails enviados»).
            ProcessClientEmailService::deleteUploads($email);
            $email->update(['status' => ProcessClientEmail::STATUS_FAILED, 'error' => $gone ? null : mb_substr($firstError?->getMessage() ?? '', 0, 500)]);

            if ($stoppedByWithdrawal || $gone) {
                throw ValidationException::withMessages(['send' => 'O email NÃO foi enviado: o consentimento RGPD foi retirado entretanto.']);
            }

            $why = $firstError ? ProcessManagementController::bankSenderRejectionMessage($firstError, $sender['address'] ?? null) : null;
            // LF-100510: o servidor não respondeu (ou o disjuntor dele está
            // armado): diz isso, não «recusou a mensagem». Com o disjuntor
            // armado, o motivo é o dele (p.ex. a autenticação recusada da
            // plataforma, uma hora): «dentro de instantes» só numa falha de ligação.
            if (! $why && $firstError instanceof \App\Mail\Transport\MailServerUnavailable) {
                $reason = $firstError->getMessage();
                $why = $reason . ($reason === MailCircuitBreaker::REASON ? '. Tenta de novo dentro de instantes.' : '.');
            } elseif (! $why && $firstError && MailCircuitBreaker::isConnectionFailure($firstError)) {
                $why = MailCircuitBreaker::REASON . '. Tenta de novo dentro de instantes.';
            }

            throw ValidationException::withMessages(['send' => 'O email NÃO foi enviado: ' . ($why ?: 'o servidor de email recusou a mensagem. Tenta de novo dentro de instantes.')]);
        }

        $email->update([
            'status'         => ProcessClientEmail::STATUS_SENT,
            'sent_at'        => now(),
            'sent_via'       => $usedVia,
            'sent_from'      => isset($usedFrom['address']) ? mb_substr((string) $usedFrom['address'], 0, 255) : null,
            'sent_from_name' => isset($usedFrom['name']) ? mb_substr((string) $usedFrom['name'], 0, 255) : null,
        ]);

        // «Emails enviados» e, desde o LF-100448, o fio do «Email do
        // processo» (separador do cliente): uma linha por destinatário, com o
        // Message-ID desse email — é por ele que a resposta por email volta ao
        // processo. A linha do tempo (LF-100452) lê esta mesma tabela.
        foreach ($delivered as $link) {
            self::logSent($proposal, $email, ['email' => $link->recipient_email, 'name' => $link->recipient_name, 'cc' => false, 'bank_name' => $link->account_holder_id === null ? $link->recipient_name : null], count($files), $link->message_id, $withdrawn(), $link->account_holder_id === null ? $bankSubjectFor($link->recipient_name) : null);
        }

        // A cópia ao consultor: um email à parte, SEM link de resposta (quem
        // responde pelo link é o cliente). Falhar a cópia não desfaz o envio.
        $warnings = [];
        if ($failed) {
            $warnings[] = 'Não saiu para ' . implode(' e ', $failed) . ' (ver «Emails enviados»).';
        }
        if ($stoppedByWithdrawal) {
            $warnings[] = 'O consentimento RGPD foi retirado a meio do envio: o resto não saiu.';
        }
        foreach ($cc as $r) {
            if ($withdrawn()) {
                break;
            }
            try {
                $deliver([['email' => $r['email'], 'name' => $r['name']]], null, null, $email->message_id, implode(' e ', array_map(fn ($l) => $l->recipient_name ?: $l->recipient_email, $delivered)));
                self::logSent($proposal, $email, $r, count($files), $email->message_id, $withdrawn());
            } catch (\Throwable $e) {
                Log::warning('Cópia ao consultor do email ao cliente não saiu', ['proposal_id' => $proposal->id]);
                $warnings[] = 'A cópia ao consultor não saiu.';
            }
        }

        // Pela caixa dela: cada email que saiu fica no fio dela (process_emails,
        // com o Message-ID desse email) e numa cópia na pasta dos enviados,
        // depois de a resposta sair. Com a retirada RGPD feita, nada se grava
        // (o recorder recusa um processo «Recusado RGPD»).
        if ($viaMailbox && $mailbox && $mailboxBox) {
            foreach ($viaMailbox as $messageId => $sentMail) {
                $isCopy = $messageId === $email->message_id && $cc !== [];
                $mailbox->record($user, $proposal, $mailboxBox, (string) $messageId, ($isCopy ? 'Cópia: ' : '') . ($sentMail['subject'] ?? $email->subject), (string) $email->body, $sentMail['to']);
            }
            // Os que JÁ saíram pela caixa têm a sua cópia nos Enviados, mesmo que
            // a caixa tenha recusado a palavra-passe num destinatário seguinte
            // (revisão A do #575): $raws só tem os que saíram por ela.
            $mailbox->copyToSentAfterResponse($mailboxBox, $raws);
        }
        if ($mailboxRefused) {
            // Por onde saiu cada um, sem dizer «pela plataforma» de quem saiu pela caixa.
            $byMailbox = [];
            foreach ($viaMailbox as $sentMail) {
                foreach ($sentMail['to'] as $r) {
                    $byMailbox[] = $r['name'] ?: $r['email'];
                }
            }
            $warnings[] = match ($mailboxRefused) {
                'not_tried' => 'A tua caixa de email não foi usada (limite de logins no servidor de email nesta hora)',
                // Only a few seconds: other logins kept the server busy (MailLoginGuard::REASON_BUSY).
                'busy' => 'A tua caixa de email não foi usada (servidor de email ocupado; tenta de novo dentro de instantes)',
                default => 'A tua caixa de email recusou a palavra-passe',
            }
                . ($byMailbox ? ': saiu pela tua caixa para ' . implode(' e ', $byMailbox) . ' e' : ':')
                . ($viaPlatformAfterRefusal ? ' pela plataforma para ' . implode(' e ', $viaPlatformAfterRefusal) . '.' : ' o resto não saiu.')
                . ($mailboxRefused === 'auth' ? ' Volta a ligar a caixa.' : '');
        }

        Log::info('Email ao cliente enviado a partir do processo', [
            'proposal_id' => $proposal->id,
            'email_id'    => $email->id,
            'holders'     => count($delivered),
            'attachments' => count($files),
            'via'         => $usedVia,
        ]);

        return response()->json([
            'success' => true,
            'id'      => $email->id,
            'via'     => $usedVia,
            'message' => $usedVia === ProcessClientEmail::VIA_MAILBOX ? 'Email enviado ao cliente pela tua caixa de email.' : 'Email enviado ao cliente.',
            'warning' => $warnings ? implode(' ', $warnings) : null,
        ]);
    }

    /**
     * Best effort, como o logProcessNoteEmail: o registo nunca desfaz um envio
     * que saiu. Com a retirada RGPD já feita ($withdrawn), escreve-se o que o
     * anonymiseEmailLogs() deixaria de pé (a regra do logBankEmail): sem
     * assunto, sem texto, e o destinatário titular substituído.
     */
    private static function logSent(Proposal $proposal, ProcessClientEmail $email, array $recipient, int $attachments, ?string $messageId, bool $withdrawn = false, ?string $subjectOverride = null): void
    {
        $context = [
            'body_preview'      => ProcessManagementController::emailBodyPreview($email->body, 200),
            'is_manual'         => true,
            'has_documents'     => $attachments > 0,
            'attachments_count' => $attachments,
            'client_email_id'   => $email->id,
            'cc'                => (bool) ($recipient['cc'] ?? false),
        ];
        if (! empty($recipient['bank_name'])) {
            $context['bank_name'] = $recipient['bank_name'];
        }
        $subject = $subjectOverride ?? $email->subject;
        $address = $recipient['email'];
        $name = $recipient['name'] ?? null;
        if ($withdrawn) {
            $context = array_intersect_key($context, array_flip(\App\Services\RgpdConsentWithdrawalService::EMAIL_LOG_KEEP_CONTEXT_KEYS));
            $subject = \App\Services\RgpdConsentWithdrawalService::PURGED_PLACEHOLDER;
            // LF-100487: também a cópia ao consultor (Cc) sai sem endereço nem nome.
            $address = \App\Services\RgpdConsentWithdrawalService::PURGED_PLACEHOLDER;
            $name = \App\Services\RgpdConsentWithdrawalService::PURGED_PLACEHOLDER;
        }

        try {
            $log = ProposalEmailLog::create([
                'proposal_id'     => $proposal->id,
                'email_type_key'  => ProcessClientEmailService::TYPE_KEY,
                'recipient_email' => $address,
                'recipient_name'  => $name,
                'subject'         => $subject,
                'context'         => $context,
                'sent_at'         => now(),
            ]);
            if ($messageId && ! $withdrawn) {
                ProposalEmailLog::whereKey($log->id)->update(['message_id' => $messageId, 'sent_at' => $log->sent_at]);
            }
        } catch (\Throwable $e) {
            Log::warning('Falha ao registar o email ao cliente em «Emails enviados»', ['proposal_id' => $proposal->id, 'error' => $e->getMessage()]);
        }
    }
}

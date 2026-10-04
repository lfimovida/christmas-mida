<?php

namespace App\Http\Controllers;

use App\Mail\ProcessClientEmailMail;
use App\Models\Document;
use App\Models\ProcessClientEmail;
use App\Models\ProcessClientEmailAttachment;
use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Services\BankEmailCorrelation;
use App\Services\DocumentStorageService;
use App\Services\EmailNotificationService;
use App\Services\MockModeService;
use App\Services\ProcessClientEmailService;
use App\Support\GcSenderFallback;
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
        $canValidate = $user->hasAnyRole(['CreditManager', 'CEO'])
            || ($user->getRoleNames()->first() === 'CreditTeamManager' && ProcessManagementAccess::proposalAssignedToGc($proposal, $user));

        $emails = ProcessClientEmail::where('proposal_id', $proposal->id)
            ->where('status', ProcessClientEmail::STATUS_SENT)
            ->with(['attachments.document', 'sender'])
            ->orderByDesc('sent_at')
            ->limit(30)
            ->get()
            ->map(function (ProcessClientEmail $e) use ($proposal, $canViewDocuments) {
                $sent = $e->attachments->whereIn('source', [ProcessClientEmailAttachment::SOURCE_UPLOAD, ProcessClientEmailAttachment::SOURCE_DOCUMENT]);
                $replies = $e->attachments->where('source', ProcessClientEmailAttachment::SOURCE_REPLY)->filter(fn ($a) => $a->document);

                return [
                    'id'         => $e->id,
                    'subject'    => $e->subject,
                    'sent_at'    => $e->sent_at?->format('d-m-Y H:i'),
                    'sent_by'    => $e->sender?->name,
                    'to'         => collect($e->recipients ?? [])->map(fn ($r) => ($r['cc'] ?? false ? 'Cc: ' : '') . ($r['name'] ?: $r['email']))->values()->all(),
                    'attachments_count' => $sent->count(),
                    'attachments' => $canViewDocuments ? $sent->map(fn ($a) => $a->original_name ?: 'Anexo')->values()->all() : [],
                    'reply' => [
                        'state'      => match (true) {
                            $e->purged_at !== null => 'closed',
                            $e->replied_at !== null => 'received',
                            in_array($proposal->stage, Proposal::COMPLETED_STAGES, true) => 'closed',
                            $e->replyExpired() => 'expired',
                            default => 'open',
                        },
                        'expires_at' => $e->reply_expires_at?->format('d-m-Y'),
                        'replied_at' => $e->replied_at?->format('d-m-Y H:i'),
                        'documents'  => $canViewDocuments ? $replies->map(fn ($a) => [
                            'id'            => $a->document->id,
                            'name'          => $a->document->name,
                            'review_status' => $a->document->purged_at ? 'purged' : ($a->document->review_status ?: 'pending'),
                            'view_url'      => $a->document->purged_at ? null : $a->document->viewUrl(),
                        ])->values()->all() : [],
                        'documents_count' => $replies->count(),
                    ],
                ];
            })->values()->all();

        return response()->json([
            'refusal'          => self::refusal($proposal),
            'subject_default'  => 'Processo nº ' . self::processLabel($proposal) . ' — ',
            'sender'           => $sender ? ['name' => $sender['name'] ?? null, 'address' => $sender['address'], 'is_gc' => (bool) ($sender['is_gc'] ?? false)] : null,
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
            'reply_days'       => ProcessClientEmail::REPLY_DAYS,
            'can_validate'     => $canValidate && $canViewDocuments,
            'emails'           => $emails,
        ]);
    }

    public function send(Request $request, $id): JsonResponse
    {
        $proposal = $this->authorizeWriter($id);
        $user = Auth::user();

        $data = $request->validate([
            'to'             => 'required|array|min:1|max:2',
            'to.*'           => 'required|string|in:holder1,holder2',
            'cc_consultant'  => 'nullable|boolean',
            'subject'        => 'required|string|max:200',
            'body'           => 'required|string|max:10000',
            'files'          => 'nullable|array|max:' . ProcessClientEmailService::MAX_FILES,
            'files.*'        => 'file|mimes:' . ProcessClientEmailService::MIMES . '|max:' . ProcessClientEmailService::MAX_FILE_KB,
            'document_ids'   => 'nullable|array|max:' . ProcessClientEmailService::MAX_FILES,
            'document_ids.*' => 'integer|distinct',
        ], [
            'to.required'   => 'Escolhe pelo menos um titular.',
            'to.min'        => 'Escolhe pelo menos um titular.',
            'subject.required' => 'Escreve o assunto.',
            'body.required' => 'Escreve a mensagem.',
            'files.max'     => 'No máximo ' . ProcessClientEmailService::MAX_FILES . ' anexos por email.',
            'files.*.mimes' => 'Os anexos têm de ser PDF, JPG ou PNG.',
            'files.*.max'   => 'Cada anexo pode ter até 10 MB.',
            'files.*.file'  => 'Um dos anexos não chegou inteiro. Tenta de novo.',
        ]);

        if ($refusal = self::refusal($proposal)) {
            throw ValidationException::withMessages(['send' => $refusal]);
        }

        // Destinatários: só os do processo, com email válido.
        $options = ProcessClientEmailService::recipientOptions($proposal);
        $to = [];
        foreach (array_unique($data['to']) as $key) {
            $holder = $options[$key] ?? null;
            if (! $holder) {
                throw ValidationException::withMessages(['to' => 'Este processo não tem ' . ($key === 'holder2' ? '2.º' : '1.º') . ' titular.']);
            }
            if (! $holder['email']) {
                throw ValidationException::withMessages(['to' => 'O ' . $holder['label'] . ' não tem um email válido no processo. Corrige-o antes de enviar.']);
            }
            $to[] = ['email' => $holder['email'], 'name' => $holder['name'], 'kind' => $key, 'cc' => false];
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
        // dos envios aos bancos, #513).
        $claim = 'client_email_claim:' . $proposal->id . ':' . sha1(json_encode([
            $data['subject'], $data['body'], $to, $cc, $documentIds,
            array_map(fn ($f) => [$f->getClientOriginalName(), $f->getSize()], $uploads),
        ]));
        if (! Cache::add($claim, true, now()->addSeconds(20))) {
            return response()->json(['success' => true, 'message' => 'Este email já foi enviado há instantes: não foi repetido.']);
        }

        // O registo e os ficheiros entram debaixo do bloqueio do processo,
        // como os anexos aos bancos: ou entram antes de uma retirada RGPD e o
        // expurgo apanha-os, ou a retirada acabou primeiro e nada entra.
        $writtenPaths = [];
        try {
            [$email, $uploadFiles] = DB::transaction(function () use ($proposal, $user, $data, $to, $cc, $uploads, $documents, &$writtenPaths) {
                $locked = Proposal::whereKey($proposal->id)->lockForUpdate()->first();
                if (! $locked || ($refusal = $locked->outgoingSendRefusal())) {
                    throw ValidationException::withMessages(['send' => $refusal ?? 'Processo não encontrado.']);
                }

                $email = ProcessClientEmail::create([
                    'proposal_id'      => $proposal->id,
                    'user_id'          => $user->id,
                    'subject'          => trim($data['subject']),
                    'body'             => $data['body'],
                    'recipients'       => array_merge($to, $cc),
                    'status'           => ProcessClientEmail::STATUS_SENDING,
                    'message_id'       => BankEmailCorrelation::messageId($proposal),
                    'reply_token'      => ProcessClientEmail::generateUniqueToken(),
                    'reply_expires_at' => now()->addDays(ProcessClientEmail::REPLY_DAYS)->endOfDay(),
                ]);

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
        $replyUrl = route('public.client-email-reply.show', ['token' => $email->reply_token]);
        $processNumber = self::processLabel($proposal);

        try {
            GcSenderFallback::send(
                ! empty($sender['is_gc']) ? $sender : null,
                fn (?array $from) => Mail::send(new ProcessClientEmailMail(
                    subjectLine: $email->subject,
                    bodyText: $email->body,
                    processNumber: $processNumber,
                    toRecipients: $to,
                    ccRecipients: $cc,
                    files: $files,
                    replyUrl: $replyUrl,
                    replyDeadline: $email->reply_expires_at->format('d-m-Y'),
                    footerContact: $footerContact,
                    clientSender: $from ?? $sender,
                    outgoingMessageId: $email->message_id,
                )),
                ['proposal_id' => $proposal->id, 'email' => ProcessClientEmailService::TYPE_KEY],
            );
        } catch (\Throwable $e) {
            Cache::forget($claim);
            Log::warning('Email ao cliente a partir do processo não saiu', ['proposal_id' => $proposal->id, 'error' => $e->getMessage()]);

            // Nada saiu: os ficheiros carregados não ficam a ocupar o disco, e
            // a falha fica onde a equipa a procura (LF-1133: o aviso no
            // processo e «Emails enviados»).
            ProcessClientEmailService::deleteUploads($email);
            $email->update(['status' => ProcessClientEmail::STATUS_FAILED, 'error' => mb_substr($e->getMessage(), 0, 500), 'reply_token' => null]);
            foreach ($to as $r) {
                ProposalEmailLog::recordClientFailure($proposal, ProcessClientEmailService::TYPE_KEY, $r['email'], $r['name'], $e->getMessage(), $email->subject);
            }
            ProposalEmailLog::takeRecordedFailures($proposal->id);

            $why = ProcessManagementController::bankSenderRejectionMessage($e, $sender['address'] ?? null);

            throw ValidationException::withMessages(['send' => 'O email NÃO foi enviado: ' . ($why ?: 'o servidor de email recusou a mensagem. Tenta de novo dentro de instantes.')]);
        }

        $email->update(['status' => ProcessClientEmail::STATUS_SENT, 'sent_at' => now()]);

        // «Emails enviados» e, desde o LF-100448, o fio do «Email do
        // processo» (separador do cliente): uma linha por destinatário, com o
        // Message-ID — é por ele que a resposta do cliente por email volta ao
        // processo. A linha do tempo (LF-100452) lê esta mesma tabela.
        foreach (array_merge($to, $cc) as $r) {
            self::logSent($proposal, $email, $r, count($files));
        }

        Log::info('Email ao cliente enviado a partir do processo', [
            'proposal_id' => $proposal->id,
            'email_id'    => $email->id,
            'attachments' => count($files),
        ]);

        return response()->json(['success' => true, 'id' => $email->id, 'message' => 'Email enviado ao cliente.']);
    }

    /** Best effort, como o logProcessNoteEmail: o registo nunca desfaz um envio que saiu. */
    private static function logSent(Proposal $proposal, ProcessClientEmail $email, array $recipient, int $attachments): void
    {
        try {
            $log = ProposalEmailLog::create([
                'proposal_id'     => $proposal->id,
                'email_type_key'  => ProcessClientEmailService::TYPE_KEY,
                'recipient_email' => $recipient['email'],
                'recipient_name'  => $recipient['name'] ?? null,
                'subject'         => $email->subject,
                'context'         => [
                    'body_preview'      => ProcessManagementController::emailBodyPreview($email->body, 200),
                    'is_manual'         => true,
                    'has_documents'     => $attachments > 0,
                    'attachments_count' => $attachments,
                    'client_email_id'   => $email->id,
                    'cc'                => (bool) ($recipient['cc'] ?? false),
                ],
                'sent_at'         => now(),
            ]);
            ProposalEmailLog::whereKey($log->id)->update(['message_id' => $email->message_id, 'sent_at' => $log->sent_at]);
        } catch (\Throwable $e) {
            Log::warning('Falha ao registar o email ao cliente em «Emails enviados»', ['proposal_id' => $proposal->id, 'error' => $e->getMessage()]);
        }
    }
}

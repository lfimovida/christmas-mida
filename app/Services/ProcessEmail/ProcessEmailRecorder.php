<?php

namespace App\Services\ProcessEmail;

use App\Models\ProcessEmail;
use App\Models\Proposal;
use App\Models\ProposalBankResponse;
use App\Models\ProposalEmailLog;
use App\Models\User;
use App\Services\DocumentStorageService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Grava um email de processo — lido numa caixa ou enviado pela plataforma —
 * e o que se segue dele («banco respondeu»).
 *
 * LF-100454, regra do André (07/10): a plataforma NÃO é uma cópia da caixa.
 *  - Um email LIGADO a um processo é guardado inteiro (texto e anexos), como
 *    no #450: é registo do processo, a timeline e o expurgo RGPD precisam dele.
 *  - Qualquer outro email da caixa ($proposal null) é só uma linha de ÍNDICE:
 *    pasta, UID, hash do Message-ID, remetente, destinatários, data, assunto,
 *    lido, tem anexos, tamanho. Sem texto, sem anexos no disco. O texto é
 *    lido do servidor de email quando ela o abre (MailboxLiveReader).
 *  - Ligar um email do índice a um processo (fillLinked) é o momento em que o
 *    texto e os anexos passam a ser guardados — pelas mesmas colunas e o
 *    mesmo AttachmentStore que o record() usa.
 *
 * A escrita é feita com a linha do processo BLOQUEADA e a etapa relida, como
 * o writeUnlessRgpdWithdrawn do ProcessManagementController: ou o email fica
 * gravado antes de uma retirada de consentimento e a varredura dela apanha-o,
 * ou a retirada acabou primeiro e o email não chega a existir.
 */
class ProcessEmailRecorder
{
    public function __construct(private readonly ProcessEmailMatcher $matcher)
    {
    }

    /**
     * @param  array{folder?: ?string, uid?: ?int, uidvalidity?: ?int, mailbox_id?: ?int, truncated?: bool, read?: bool, has_attachments?: bool, size?: ?int}  $source
     *         read: um email recebido que já entra lido (o que chegou antes de ela ligar a caixa);
     *         has_attachments/size: do cabeçalho (linha de índice)
     */
    public function record(
        User $owner,
        ?Proposal $proposal,
        ParsedEmail $parsed,
        string $direction,
        ?string $matchedBy,
        array $source = [],
        ?ProposalEmailLog $repliedTo = null,
        bool $repliesToOurs = false,
    ): ?ProcessEmail {
        $hash = ProcessEmail::hashMessageId($parsed->messageId)
            ?? sha1('uid:' . ($source['mailbox_id'] ?? 0) . ':' . ($source['folder'] ?? '') . ':' . ($source['uidvalidity'] ?? 0) . ':' . ($source['uid'] ?? 0));

        if (ProcessEmail::where('user_id', $owner->id)->where('message_id_hash', $hash)->exists()) {
            return null;
        }

        // Na hora da aplicação: o Eloquent grava a hora «de parede» do Carbon
        // que recebe, e um Date em UTC ou -0300 ficava gravado desfasado.
        $sentAt = $parsed->date ? Carbon::instance($parsed->date)->setTimezone(config('app.timezone')) : now();
        // A coluna é TIMESTAMP: uma data antes de 1970 (ou «ano 0») não se
        // grava, e uma no futuro baralha o fio. Fora do intervalo vale a hora
        // a que o lemos.
        if ($sentAt->gt(now()->addDay()) || $sentAt->lt(Carbon::create(1970, 1, 2))) {
            $sentAt = now();
        }

        $written = [];
        try {
            $email = DB::transaction(function () use ($owner, $proposal, $parsed, $direction, $matchedBy, $source, $hash, $sentAt, &$written) {
                if ($proposal !== null) {
                    $stage = Proposal::whereKey($proposal->id)->lockForUpdate()->value('stage');
                    if ($stage === null || $stage === 'Recusado RGPD') {
                        return null;
                    }
                }

                $index = [
                    'user_id'         => $owner->id,
                    'direction'       => $direction,
                    'folder'          => isset($source['folder']) ? mb_substr((string) $source['folder'], 0, 190) : null,
                    'imap_uid'        => $source['uid'] ?? null,
                    'uid_validity'    => $source['uidvalidity'] ?? null,
                    // O id em si fica (é o que uma resposta cita no In-Reply-To).
                    'message_id'      => $parsed->messageId !== null ? mb_substr($parsed->messageId, 0, 998) : null,
                    'message_id_hash' => $hash,
                    'from_email'      => $parsed->fromEmail !== null ? mb_substr($parsed->fromEmail, 0, 255) : null,
                    'from_name'       => $parsed->fromName,
                    'to'              => $parsed->to,
                    'subject'         => $parsed->subject,
                    'has_attachments' => (bool) ($source['has_attachments'] ?? ($parsed->attachments !== [])),
                    'size'            => $source['size'] ?? null,
                    'truncated'       => (bool) ($source['truncated'] ?? false),
                    'sent_at'         => $sentAt,
                    // O que ela própria escreveu não fica «por ler» na caixa dela.
                    'read_at'         => $direction === ProcessEmail::DIRECTION_OUT || ! empty($source['read']) ? now() : null,
                ];

                if ($proposal === null) {
                    // Só o índice: nem texto, nem Cc, nem anexos.
                    return ProcessEmail::create($index + ['proposal_id' => null, 'matched_by' => null]);
                }

                $email = ProcessEmail::create($index + self::contentColumns($parsed) + [
                    'proposal_id' => $proposal->id,
                    'matched_by'  => $matchedBy,
                ]);

                $written = AttachmentStore::storeFor($email, $parsed->attachments);

                return $email;
            });
        } catch (UniqueConstraintViolationException) {
            // A mesma mensagem gravada entretanto por outra leitura.
            $this->deleteFiles($written);

            return null;
        } catch (\Throwable $e) {
            $this->deleteFiles($written);
            throw $e;
        }

        // Só uma RESPOSTA a um email que SAIU de nós (um Message-ID que ninguém
        // de fora escolhe nem adivinha — um id de um email recebido foi
        // escolhido por quem o mandou) e escrita por uma pessoa: um aviso de não entrega ou uma
        // resposta automática do banco não é o banco a responder, e um assunto
        // com o token é texto que qualquer pessoa escreve.
        if ($email && $proposal !== null && $direction === ProcessEmail::DIRECTION_IN
            && $matchedBy === ProcessEmail::MATCHED_BY_REPLY && $repliesToOurs && ! $parsed->autoGenerated) {
            $this->markBankResponded($email, $proposal, $repliedTo);
        }

        return $email;
    }

    /**
     * A resposta de um banco contactado neste processo marca «banco respondeu»
     * sozinha — e é isso que pára o lembrete diário a esse banco
     * (SendDailyBankReminders exclui quem tem responded_at). Só marca: não
     * mexe na etapa, não fecha a cadência do processo inteiro (essa continua a
     * ser a decisão explícita de «Todos os bancos responderam», LF-358), e não
     * mexe numa linha que já diz que o banco respondeu. O silenciar dos
     * lembretes (reminders_muted_at) é outra decisão e fica como estava.
     */
    private function markBankResponded(ProcessEmail $email, Proposal $proposal, ?ProposalEmailLog $repliedTo): void
    {
        // LF-100448: a reply to one of our non-bank emails (a process note to
        // the client, the consultant or the partner) is never a bank's answer,
        // whatever the sender's domain — a client may work at the bank.
        if ($repliedTo !== null && $repliedTo->email_type_key !== 'documents_sent_to_bank') {
            return;
        }

        try {
            // Nor is the holder herself, later in the same conversation: her
            // next reply quotes the GC's answer, not the note, so the guard
            // above does not see it.
            if ($this->isHolder($proposal, $email->from_email)) {
                return;
            }


            $bank = $this->matcher->bankFor($proposal, $email->from_email, $repliedTo);
            if ($bank === null) {
                return;
            }

            $email->update(['bank_name' => $bank]);

            // Um email anterior ao último PEDIDO a esse banco responde a um
            // pedido antigo, não ao que está à espera. Os lembretes diários
            // ficam de fora: são o mesmo pedido, e contá-los fazia uma resposta
            // de ontem, lida depois do lembrete desta manhã, não contar.
            $identity = \App\Support\BankIdentity::forProposal($proposal->id);
            $lastSend = ProposalEmailLog::where('proposal_id', $proposal->id)
                ->where('email_type_key', 'documents_sent_to_bank')
                ->get()
                ->filter(fn ($l) => $identity->same($identity->currentName($l->recipient_name, $l->bank_contact_id), $bank))
                ->reject(fn ($l) => (bool) ($l->context['daily_reminder'] ?? false))
                ->max('sent_at');
            if ($lastSend && $email->sent_at && $email->sent_at->lte(Carbon::parse($lastSend))) {
                return;
            }

            $row = $identity->responseRow($proposal->id, $bank)
                ?? new ProposalBankResponse(['proposal_id' => $proposal->id, 'bank_name' => $bank]);
            if ($row->responded_at === null) {
                $row->responded_at = $email->sent_at && $email->sent_at->lte(now()) ? $email->sent_at : now();
                $row->responded_by = null;
                $row->save();

                Log::info('Email do banco marcou «banco respondeu»', [
                    'proposal_id' => $proposal->id,
                    'bank'        => $bank,
                    'email_id'    => $email->id,
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Não foi possível marcar «banco respondeu» a partir de um email', [
                'proposal_id' => $proposal->id,
                'email_id'    => $email->id,
                'exception'   => get_class($e),
            ]);
        }
    }

    /** The sender is exactly one of the process's holders (LF-100448). */
    private function isHolder(Proposal $proposal, ?string $address): bool
    {
        $address = mb_strtolower(trim((string) $address));
        if ($address === '') {
            return false;
        }

        $proposal->loadProposalDetails();

        return collect($proposal->proposalDetails?->accountHolders ?? [])
            ->contains(fn ($h) => mb_strtolower(trim((string) $h->email)) === $address);
    }

    /**
     * O conteúdo que só um email de PROCESSO guarda: o texto, o Cc, o fio.
     *
     * @return array<string, mixed>
     */
    private static function contentColumns(ParsedEmail $parsed): array
    {
        return [
            'in_reply_to' => $parsed->inReplyTo !== null ? mb_substr($parsed->inReplyTo, 0, 998) : null,
            // Os 20 mais recentes e 8 KB no máximo: 100 ids de 900
            // caracteres não cabem no TEXT e faziam o email falhar
            // sempre (revisão D, S3).
            'references'  => self::referencesColumn($parsed->references),
            'to'          => $parsed->to,
            'cc'          => $parsed->cc,
            'body_text'   => $parsed->text,
        ];
    }

    /**
     * «Ligar a um processo» (LF-100454): um email do índice passa a ser um
     * email do processo — o texto e os anexos, lidos agora do servidor de
     * email, são guardados como o record() os guardaria. Com o processo
     * bloqueado e a etapa relida: um processo retirado não recebe nada.
     *
     * @return array<int, string> ficheiros escritos (para o chamador os apagar se algo a seguir falhar)
     */
    public function fillLinked(ProcessEmail $email, Proposal $proposal, ParsedEmail $parsed, bool $truncated): ProcessEmail
    {
        $written = [];
        try {
            DB::transaction(function () use ($email, $proposal, $parsed, $truncated, &$written) {
                $stage = Proposal::whereKey($proposal->id)->lockForUpdate()->value('stage');
                if ($stage === null || $stage === 'Recusado RGPD') {
                    abort(403, 'O titular retirou o consentimento RGPD: este processo já não aceita dados novos do cliente.', ['X-Refusal-Reason' => '1']);
                }

                app(\App\Services\Mida\MidaEmailLifecycle::class)->invalidate('process_email', (int) $email->id);
                $updated = ProcessEmail::whereKey($email->id)
                    ->whereNull('proposal_id')
                    ->whereNull('purged_at')
                    ->update(self::jsonReady(self::contentColumns($parsed)) + [
                        'proposal_id' => $proposal->id,
                        'matched_by'  => ProcessEmail::MATCHED_BY_MANUAL,
                        'truncated'   => $truncated,
                        'has_attachments' => $parsed->attachments !== [] || $email->has_attachments,
                        'updated_at'  => now(),
                    ]);
                if ($updated !== 1) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['proposal_id' => 'Este email já está ligado a um processo.']);
                }

                $fresh = ProcessEmail::findOrFail($email->id);
                $written = AttachmentStore::storeFor($fresh, $parsed->attachments);
            });
        } catch (\Throwable $e) {
            $this->deleteFiles($written);
            throw $e;
        }

        return ProcessEmail::findOrFail($email->id);
    }

    /** As colunas JSON (to, cc) num update() em query builder. */
    private static function jsonReady(array $columns): array
    {
        foreach (['to', 'cc'] as $key) {
            if (array_key_exists($key, $columns)) {
                $columns[$key] = $columns[$key] === null ? null : json_encode($columns[$key]);
            }
        }

        return $columns;
    }

    /** @param array<int, string> $references */
    private static function referencesColumn(array $references): ?string
    {
        $out = '';
        foreach (array_reverse($references) as $i => $id) {
            $piece = '<' . $id . '>';
            if ($i >= 20 || strlen($out) + strlen($piece) + 1 > 8000) {
                break;
            }
            $out = $piece . ($out === '' ? '' : ' ' . $out);
        }

        return $out === '' ? null : $out;
    }

    /** @param array<int, string> $paths */
    private function deleteFiles(array $paths): void
    {
        $disk = Storage::disk(DocumentStorageService::DISK);
        foreach ($paths as $path) {
            $disk->delete($path);
        }
    }
}

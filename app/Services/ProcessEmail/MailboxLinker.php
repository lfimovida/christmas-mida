<?php

namespace App\Services\ProcessEmail;

use App\Models\ProcessEmail;
use App\Models\ProcessEmailAttachment;
use App\Models\Proposal;
use App\Models\User;
use App\Models\UserMailbox;
use App\Services\DocumentStorageService;
use App\Support\ProcessEmailAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * LF-100454 — «Ligar a um processo» e «Desligar do processo», à mão, num email
 * da caixa dela (sem sugestão automática; essa é o LF-100456).
 *
 * Ligar é o MOMENTO em que o texto e os anexos de um email do índice passam a
 * ser guardados (regra do André, 07/10): lidos agora do servidor de email
 * (MailboxLiveReader) e gravados por ProcessEmailRecorder::fillLinked — as
 * mesmas colunas e o mesmo AttachmentStore do poller — com o processo
 * bloqueado e a etapa relida (um processo retirado não recebe nada).
 *
 * Desligar volta ao índice: o texto e os anexos guardados saem (ficheiros
 * apagados com o resultado verificado) e os resumos por IA feitos a partir
 * dele também (ProcessEmailSummaryInvalidator); a linha fica só com os
 * cabeçalhos.
 * Só num email ligado À MÃO (matched_by = manual): um email que o poller
 * ligou por token/resposta é do processo pelo próprio email.
 */
class MailboxLinker
{
    public function __construct(
        private readonly MailboxLiveReader $reader,
        private readonly ProcessEmailRecorder $recorder,
    ) {
    }

    public function link(User $user, ProcessEmail $email, Proposal $proposal): ProcessEmail
    {
        if ((int) $email->user_id !== (int) $user->id || $email->proposal_id !== null || $email->purged_at !== null) {
            throw ValidationException::withMessages(['proposal_id' => 'Este email já está ligado a um processo.']);
        }
        if (! ProcessEmailAccess::allows($user, $proposal)) {
            abort(403, 'Sem permissão para ligar emails a este processo.');
        }
        if ($proposal->stage === 'Recusado RGPD') {
            abort(403, \App\Models\Proposal::rgpdClosedRefusalFor((int) $proposal->id), ['X-Refusal-Reason' => '1']);
        }

        $mailbox = UserMailbox::where('user_id', $user->id)->first();
        if (! $mailbox) {
            throw ValidationException::withMessages(['proposal_id' => 'Liga primeiro a tua caixa de email.']);
        }

        try {
            $parsed = $this->reader->read($mailbox, $email);
        } catch (MailboxReadFailed $e) {
            throw ValidationException::withMessages(['proposal_id' => $e->getMessage()]);
        }

        // LF-1551 — um resumo feito com este email enquanto era só índice sai:
        // o texto passa a ser do processo e segue as regras do processo.
        \App\Models\EmailAiSummary::purgeIndexSources([(int) $email->id]);
        $linked = $this->recorder->fillLinked($email, $proposal, $parsed, false);
        Log::info('Email da caixa ligado a um processo', ['email_id' => $email->id, 'proposal_id' => $proposal->id]);

        return $linked;
    }

    public function unlink(User $user, ProcessEmail $email): ProcessEmail
    {
        if ((int) $email->user_id !== (int) $user->id || $email->proposal_id === null
            || $email->matched_by !== ProcessEmail::MATCHED_BY_MANUAL || $email->purged_at !== null) {
            throw ValidationException::withMessages(['proposal_id' => 'Só se desliga um email que ligaste à mão a um processo.']);
        }
        $proposal = Proposal::find($email->proposal_id);
        if (! $proposal || ! ProcessEmailAccess::allows($user, $proposal)) {
            abort(403, 'Sem permissão para desligar emails deste processo.');
        }

        $paths = [];
        \App\Models\EmailAiSummary::withProcessLocks([(int) $proposal->id], function () use ($email, &$paths) {
            app(\App\Services\Mida\MidaEmailLifecycle::class)->invalidate('process_email', (int) $email->id);
            // Durable cache erasure before a source mutation that may not roll back.
            ProcessEmailSummaryInvalidator::forgetEmail((int) $email->proposal_id, $email);
            DB::transaction(function () use ($email, &$paths) {
                Proposal::whereKey($email->proposal_id)->lockForUpdate()->value('id');
                $attachments = ProcessEmailAttachment::where('process_email_id', $email->id)->lockForUpdate()->get();
                $paths = $attachments->map(fn ($a) => AttachmentStore::safePathFor($a))->filter()->values()->all();
                ProcessEmailAttachment::where('process_email_id', $email->id)->delete();

                // O que a IA escreveu a partir deste texto sai com ele.

                ProcessEmail::whereKey($email->id)->update([
                    'proposal_id' => null,
                    'matched_by'  => null,
                    'body_text'   => null,
                    'cc'          => null,
                    'in_reply_to' => null,
                    'references'  => null,
                    'bank_name'   => null,
                    'truncated'   => false,
                    'updated_at'  => now(),
                ]);

                // LF-100590 (R2) — again, now that the email is off the process and
                // the process row is locked: a day summary written between the
                // call above and this transaction (it read this email) goes too.
                ProcessEmailSummaryInvalidator::forgetDaySummary((int) $email->proposal_id, $email);
            });
        });

        // Depois do commit; o disco não lança: o resultado é verificado.
        $disk = Storage::disk(DocumentStorageService::DISK);
        foreach ($paths as $path) {
            if ($disk->exists($path) && ! $disk->delete($path)) {
                Log::error('Anexo de um email desligado do processo NÃO saiu do disco', ['email_id' => $email->id, 'path' => $path]);
            }
        }

        Log::info('Email da caixa desligado do processo', ['email_id' => $email->id]);

        return ProcessEmail::findOrFail($email->id);
    }
}

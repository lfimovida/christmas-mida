<?php

namespace App\Services\ProcessEmail;

use App\Models\ProcessEmail;
use App\Models\ProcessEmailAttachment;
use App\Models\Proposal;
use App\Models\User;
use App\Services\DocumentStorageService;
use App\Support\ProcessEmailAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * LF-100454 — «Ligar a um processo»: a gestora escolhe à mão o processo de um
 * email da caixa dela que o poller não casou (sem sugestão automática; essa é
 * o LF-100456).
 *
 *  - Só um email DELA, ainda sem processo, e só um processo que ela gere
 *    (ProcessEmailAccess::allows, a regra dos Bancos Mutuantes).
 *  - Com a linha do processo BLOQUEADA e a etapa relida, como o recorder: um
 *    processo com o consentimento retirado não recebe o email.
 *  - Os anexos mudam da pasta da caixa para a do processo (cópia primeiro,
 *    linhas na transação, originais apagados depois): a partir daqui o expurgo
 *    RGPD do processo alcança-os.
 *  - matched_by = manual. Não marca «banco respondeu»: isso é só para uma
 *    resposta a um email nosso (ProcessEmailRecorder).
 */
class MailboxLinker
{
    public function link(User $user, ProcessEmail $email, Proposal $proposal): ProcessEmail
    {
        if ((int) $email->user_id !== (int) $user->id || $email->proposal_id !== null || $email->purged_at !== null) {
            throw ValidationException::withMessages(['proposal_id' => 'Este email já está ligado a um processo.']);
        }
        if (! ProcessEmailAccess::allows($user, $proposal)) {
            abort(403, 'Sem permissão para ligar emails a este processo.');
        }

        $disk = Storage::disk(DocumentStorageService::DISK);
        $attachments = ProcessEmailAttachment::where('process_email_id', $email->id)->get();

        // 1. Cópias na pasta do processo (fora da transação: ficheiros).
        $moves = [];
        try {
            foreach ($attachments as $attachment) {
                $from = AttachmentStore::safePathFor($attachment);
                if ($attachment->status !== ProcessEmailAttachment::STATUS_STORED || $from === null || ! $disk->exists($from)) {
                    continue;
                }
                $to = AttachmentStore::directoryFor((int) $proposal->id, 0) . '/' . Str::uuid() . '.' . pathinfo($from, PATHINFO_EXTENSION);
                if (! $disk->copy($from, $to)) {
                    throw new \RuntimeException('Não foi possível copiar um anexo para a pasta do processo.');
                }
                @chmod($disk->path($to), 0600);
                $moves[$attachment->id] = [$from, $to];
            }
        } catch (\Throwable $e) {
            foreach ($moves as [, $to]) {
                $disk->delete($to);
            }
            throw $e;
        }

        // 2. As linhas, com o processo bloqueado.
        try {
            $linked = DB::transaction(function () use ($email, $proposal, $moves) {
                $stage = Proposal::whereKey($proposal->id)->lockForUpdate()->value('stage');
                if ($stage === null || $stage === 'Recusado RGPD') {
                    abort(403, 'O titular retirou o consentimento RGPD: este processo já não aceita dados novos do cliente.', ['X-Refusal-Reason' => '1']);
                }

                $updated = ProcessEmail::whereKey($email->id)
                    ->whereNull('proposal_id')
                    ->whereNull('purged_at')
                    ->update(['proposal_id' => $proposal->id, 'matched_by' => ProcessEmail::MATCHED_BY_MANUAL, 'updated_at' => now()]);
                if ($updated !== 1) {
                    throw ValidationException::withMessages(['proposal_id' => 'Este email já está ligado a um processo.']);
                }

                ProcessEmailAttachment::where('process_email_id', $email->id)->update(['proposal_id' => $proposal->id]);
                foreach ($moves as $attachmentId => [, $to]) {
                    ProcessEmailAttachment::whereKey($attachmentId)->update(['path' => $to]);
                }

                return true;
            });
        } catch (\Throwable $e) {
            foreach ($moves as [, $to]) {
                $disk->delete($to);
            }
            throw $e;
        }

        // 3. Os originais saem da pasta da caixa (o disco não lança: verifica-se).
        foreach ($moves as [$from]) {
            if (! $disk->delete($from)) {
                Log::error('Anexo ligado a um processo ficou também na pasta da caixa', ['email_id' => $email->id]);
            }
        }

        Log::info('Email da caixa ligado a um processo', ['email_id' => $email->id, 'proposal_id' => $proposal->id]);

        return $email->fresh();
    }
}

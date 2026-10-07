<?php

namespace App\Services\ProcessEmail;

use App\Models\ProcessEmail;
use App\Models\ProcessEmailAttachment;
use App\Services\DocumentStorageService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Quanto tempo ficam os emails da caixa que NÃO estão ligados a um processo
 * (LF-100454).
 *
 * São uma cópia da caixa da gestora, que continua inteira no servidor de
 * email: a plataforma guarda-os só para ela os ver e responder aqui. A regra
 * do #450 para os corpos dos emails mantém-se — só texto, anexos cifrados — e
 * a retenção é a da caixa:
 *
 *  - desligar a caixa (ou a dona deixar de a poder usar) apaga-os todos, com
 *    os anexos (forgetMailbox);
 *  - ao fim de process_email.mailbox_retention_days (90 por omissão) são
 *    apagados na leitura seguinte da caixa (prune).
 *
 * Um email LIGADO a um processo nunca é tocado aqui: é um dado do processo e
 * segue o processo (expurgo RGPD por retirada de consentimento, apagar o
 * processo — AttachmentStore::deleteRowsFor/purgeFilesFor).
 */
final class MailboxRetention
{
    /** Emails apagados de cada vez (uma caixa muito antiga limpa-se em várias leituras). */
    private const PRUNE_BATCH = 500;

    /** Desligar a caixa: a cópia dela vai com a credencial. */
    public static function forgetMailbox(int $userId): void
    {
        do {
            $ids = ProcessEmail::where('user_id', $userId)->whereNull('proposal_id')->limit(self::PRUNE_BATCH)->pluck('id');
            self::deleteEmails($ids->all());
        } while ($ids->count() === self::PRUNE_BATCH);

        // A pasta inteira, para apanhar também um ficheiro escrito sem linha.
        $dir = AttachmentStore::directoryFor(null, $userId);
        $disk = Storage::disk(DocumentStorageService::DISK);
        if (! $disk->directoryMissing($dir) && (! $disk->deleteDirectory($dir) || ! $disk->directoryMissing($dir))) {
            Log::error('Os anexos da caixa de email desligada NÃO saíram do disco', ['user_id' => $userId]);
        }
    }

    /** Os emails sem processo mais antigos do que o prazo. */
    public static function prune(int $userId): int
    {
        $days = max(1, (int) config('process_email.mailbox_retention_days'));

        $ids = ProcessEmail::where('user_id', $userId)
            ->whereNull('proposal_id')
            ->where('sent_at', '<', now()->subDays($days))
            ->limit(self::PRUNE_BATCH)
            ->pluck('id')
            ->all();

        self::deleteEmails($ids);

        return count($ids);
    }

    /** @param array<int, int> $ids emails SEM processo */
    private static function deleteEmails(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $disk = Storage::disk(DocumentStorageService::DISK);
        $attachments = ProcessEmailAttachment::whereIn('process_email_id', $ids)->whereNull('proposal_id')->get();
        foreach ($attachments as $attachment) {
            $path = AttachmentStore::safePathFor($attachment);
            // O disco não lança ao falhar um delete: verifica-se o resultado.
            if ($path !== null && $disk->exists($path) && ! $disk->delete($path)) {
                Log::error('Anexo de um email da caixa NÃO saiu do disco', ['attachment_id' => $attachment->id]);
            }
        }

        ProcessEmailAttachment::whereIn('process_email_id', $ids)->whereNull('proposal_id')->delete();
        // whereNull outra vez: um email ligado a um processo entretanto fica.
        ProcessEmail::whereIn('id', $ids)->whereNull('proposal_id')->delete();
    }
}

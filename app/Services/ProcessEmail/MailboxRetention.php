<?php

namespace App\Services\ProcessEmail;

use App\Models\ProcessEmail;
use App\Models\ProcessEmailAttachment;
use App\Models\User;
use App\Models\UserMailbox;
use App\Notifications\MailboxNewEmailNotification;
use App\Services\DocumentStorageService;
use App\Support\ProcessEmailAccess;
use Illuminate\Notifications\DatabaseNotification;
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
 *  - desligar a caixa, ou a dona deixar de a poder usar, apaga-os todos, com
 *    os anexos e as entradas do sino (forgetMailbox);
 *  - ao fim de process_email.mailbox_retention_days (90 por omissão) são
 *    apagados (prune), com os anexos e as entradas do sino desses emails.
 *
 * Quem garante isto é a limpeza DIÁRIA (sweep, comando
 * process-email:sweep-mailboxes), que passa por TODOS os utilizadores com
 * emails sem processo ou com caixa, seja qual for o estado da caixa: uma caixa
 * parada em auth_failed não é lida pelo poller, e os emails dela não podem
 * ficar para sempre (revisão A do #574). O poller também faz o prune depois de
 * cada leitura, mas não é ele a garantia.
 *
 * Um ficheiro que o disco não apaga (o disco não lança: o resultado é
 * verificado) fica em log de erro com o caminho (um uuid, sem dados da
 * pessoa); a linha sai na mesma e o sweep seguinte apaga o ficheiro órfão
 * (sweepOrphanFiles: ficheiros da pasta da caixa sem linha que os aponte).
 *
 * Um email LIGADO a um processo nunca é tocado aqui: é um dado do processo e
 * segue o processo (expurgo RGPD por retirada de consentimento, apagar o
 * processo — AttachmentStore::deleteRowsFor/purgeFilesFor).
 */
final class MailboxRetention
{
    /** Emails apagados de cada vez (uma caixa muito antiga limpa-se em várias leituras). */
    private const PRUNE_BATCH = 500;

    /** Desligar a caixa (ou perder o acesso): a cópia dela vai com a credencial. */
    public static function forgetMailbox(int $userId): void
    {
        do {
            $ids = ProcessEmail::where('user_id', $userId)->whereNull('proposal_id')->limit(self::PRUNE_BATCH)->pluck('id');
            self::deleteEmails($ids->all());
        } while ($ids->count() === self::PRUNE_BATCH);

        // O sino dela sobre a caixa (remetente e assunto de emails que já não existem).
        DatabaseNotification::query()
            ->where('notifiable_type', User::class)
            ->where('notifiable_id', $userId)
            ->where('type', MailboxNewEmailNotification::class)
            ->delete();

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
        $count = 0;

        do {
            $ids = ProcessEmail::where('user_id', $userId)
                ->whereNull('proposal_id')
                ->where('sent_at', '<', now()->subDays($days))
                ->limit(self::PRUNE_BATCH)
                ->pluck('id')
                ->all();
            self::deleteEmails($ids);
            $count += count($ids);
        } while (count($ids) === self::PRUNE_BATCH);

        return $count;
    }

    /**
     * A limpeza diária. Por cada utilizador com emails sem processo, com uma
     * caixa, ou com ficheiros na pasta da caixa:
     *  - utilizador apagado ou que deixou de poder usar a caixa → a caixa
     *    (linha e credencial) e a cópia dela apagadas;
     *  - sem caixa (desligou, ou um email gravado por uma leitura que acabou
     *    depois de ela desligar) → a cópia apagada;
     *  - com caixa, em qualquer estado → prune pelo prazo.
     * No fim, os ficheiros órfãos da pasta da caixa.
     *
     * @return array{forgotten: int, pruned: int, orphan_files: int}
     */
    public static function sweep(): array
    {
        $userIds = ProcessEmail::whereNull('proposal_id')->distinct()->pluck('user_id')
            ->merge(UserMailbox::pluck('user_id'))
            ->merge(self::userIdsWithFiles())
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $stats = ['forgotten' => 0, 'pruned' => 0, 'orphan_files' => 0];
        foreach ($userIds as $userId) {
            $user = User::find($userId);
            $mailbox = UserMailbox::where('user_id', $userId)->first();

            if (! ProcessEmailAccess::eligible($user)) {
                if ($mailbox) {
                    $mailbox->delete();
                    Log::info('Caixa de email desligada: a dona já não usa o email dos processos', ['mailbox_id' => $mailbox->id]);
                }
                self::forgetMailbox($userId);
                $stats['forgotten']++;
            } elseif (! $mailbox) {
                self::forgetMailbox($userId);
                $stats['forgotten']++;
            } else {
                $stats['pruned'] += self::prune($userId);
            }
        }

        $stats['orphan_files'] = self::sweepOrphanFiles();

        return $stats;
    }

    /**
     * Ficheiros da pasta da caixa sem linha que os aponte (um delete que
     * falhou numa limpeza anterior, ou um processo morto a meio de uma
     * gravação). Só se apagam os com mais de uma hora: um ficheiro acabado de
     * escrever por uma leitura em curso ainda não tem a linha gravada.
     */
    public static function sweepOrphanFiles(): int
    {
        $disk = Storage::disk(DocumentStorageService::DISK);
        $root = AttachmentStore::DIRECTORY . '/' . AttachmentStore::MAILBOX_DIRECTORY;
        if ($disk->directoryMissing($root)) {
            return 0;
        }

        $deleted = 0;
        foreach ($disk->allFiles($root) as $path) {
            if (ProcessEmailAttachment::where('path', $path)->exists()) {
                continue;
            }
            if ($disk->lastModified($path) > now()->subHour()->getTimestamp()) {
                continue;
            }
            if ($disk->delete($path)) {
                $deleted++;
            } else {
                Log::error('Ficheiro órfão da caixa de email NÃO saiu do disco', ['path' => $path]);
            }
        }

        return $deleted;
    }

    /** @return array<int, int> */
    private static function userIdsWithFiles(): array
    {
        $disk = Storage::disk(DocumentStorageService::DISK);
        $root = AttachmentStore::DIRECTORY . '/' . AttachmentStore::MAILBOX_DIRECTORY;
        if ($disk->directoryMissing($root)) {
            return [];
        }

        return collect($disk->directories($root))
            ->map(fn ($dir) => basename($dir))
            ->filter(fn ($name) => ctype_digit($name))
            ->map(fn ($name) => (int) $name)
            ->values()
            ->all();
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
            // A linha sai na mesma; o sweep diário apaga o órfão.
            if ($path !== null && $disk->exists($path) && ! $disk->delete($path)) {
                Log::error('Anexo de um email da caixa NÃO saiu do disco; fica para o sweep dos órfãos', ['attachment_id' => $attachment->id, 'path' => $path]);
            }
        }

        ProcessEmailAttachment::whereIn('process_email_id', $ids)->whereNull('proposal_id')->delete();

        // Só os que ainda estão sem processo (um email ligado entretanto fica).
        $gone = ProcessEmail::whereIn('id', $ids)->whereNull('proposal_id')->pluck('id')->all();
        ProcessEmail::whereIn('id', $gone)->delete();

        // As entradas do sino que apontam para eles (remetente e assunto).
        if ($gone !== []) {
            DatabaseNotification::query()
                ->where('type', MailboxNewEmailNotification::class)
                ->whereIn('data->data->email_id', $gone)
                ->delete();
        }
    }
}

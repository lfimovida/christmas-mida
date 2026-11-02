<?php

namespace App\Services\ProcessEmail;

use App\Models\EmailAiSummary;
use App\Models\ProcessEmail;
use App\Models\User;
use App\Models\UserMailbox;
use App\Notifications\MailboxNewEmailNotification;
use App\Support\ProcessEmailAccess;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Quanto tempo ficam as linhas de ÍNDICE da caixa (LF-100454): os emails da
 * caixa da gestora que NÃO estão ligados a um processo.
 *
 * Regra do André (07/10): a plataforma não é uma cópia da caixa. Um email sem
 * processo é só uma linha de índice (pasta, UID, remetente, destinatários,
 * data, assunto, lido, tem anexos, tamanho) — sem texto e sem anexos no disco;
 * o texto lê-se do servidor de email quando ela o abre. Mesmo assim, o índice
 * (remetente e assunto) tem prazo:
 *
 *  - desligar a caixa, ou a dona deixar de a poder usar, apaga o índice dela
 *    e as entradas do sino (forgetMailbox);
 *  - ao fim de process_email.mailbox_retention_days (90 por omissão) as linhas
 *    são apagadas (prune), com as entradas do sino desses emails.
 *
 * Quem garante isto é a limpeza DIÁRIA (sweep, comando
 * process-email:sweep-mailboxes), que passa por TODOS os utilizadores com
 * linhas de índice ou com caixa, seja qual for o estado da caixa: uma caixa
 * parada em auth_failed não é lida pelo poller (revisão A do #574). O poller
 * também faz o prune depois de cada leitura, mas não é ele a garantia.
 *
 * Um email LIGADO a um processo nunca é tocado aqui: é um dado do processo e
 * segue o processo (expurgo RGPD por retirada de consentimento, apagar o
 * processo — AttachmentStore::deleteRowsFor/purgeFilesFor).
 */
final class MailboxRetention
{
    /** Linhas apagadas de cada vez. */
    private const BATCH = 500;

    /** Desligar a caixa (ou perder o acesso): o índice dela vai com a credencial. */
    public static function forgetMailbox(int $userId): void
    {
        do {
            $ids = ProcessEmail::where('user_id', $userId)->indexOnly()->limit(self::BATCH)->pluck('id')->all();
            self::deleteRows($ids);
        } while (count($ids) === self::BATCH);

        // O sino dela sobre a caixa (remetente e assunto de emails que já não estão aqui).
        DatabaseNotification::query()
            ->where('notifiable_type', User::class)
            ->where('notifiable_id', $userId)
            ->where('type', MailboxNewEmailNotification::class)
            ->delete();
    }

    /** As linhas de índice mais antigas do que o prazo. */
    public static function prune(int $userId): int
    {
        $days = max(1, (int) config('process_email.mailbox_retention_days'));
        $count = 0;
        // LF-1551 — um resumo da IA que leu emails do índice não dura mais do que o índice.
        EmailAiSummary::pruneIndexSummaries($userId, $days);

        do {
            $ids = ProcessEmail::where('user_id', $userId)
                ->indexOnly()
                ->where('sent_at', '<', now()->subDays($days))
                ->limit(self::BATCH)
                ->pluck('id')
                ->all();
            self::deleteRows($ids);
            $count += count($ids);
        } while (count($ids) === self::BATCH);

        return $count;
    }

    /**
     * A limpeza diária. Por cada utilizador com linhas de índice ou com caixa:
     *  - utilizador apagado ou que deixou de poder usar a caixa → a caixa
     *    (linha e credencial) e o índice apagados;
     *  - sem caixa (desligou, ou uma linha gravada por uma leitura que acabou
     *    depois de ela desligar) → o índice apagado;
     *  - com caixa, em qualquer estado → prune pelo prazo.
     *
     * @return array{forgotten: int, pruned: int}
     */
    public static function sweep(): array
    {
        $userIds = ProcessEmail::indexOnly()->distinct()->pluck('user_id')
            ->merge(UserMailbox::pluck('user_id'))
            ->merge(EmailAiSummary::distinct()->pluck('requested_by'))
            ->merge(DB::table('email_mailbox_visits')->pluck('user_id'))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $stats = ['forgotten' => 0, 'pruned' => 0];
        foreach ($userIds as $userId) {
            $user = User::find($userId);
            $mailbox = UserMailbox::where('user_id', $userId)->first();

            if (! ProcessEmailAccess::eligible($user)) {
                EmailAiSummary::forgetUser($userId);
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

        return $stats;
    }

    /** @param array<int, int> $ids linhas SEM processo */
    private static function deleteRows(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        // Só as que ainda estão sem processo (um email ligado entretanto fica).
        $gone = ProcessEmail::whereIn('id', $ids)->indexOnly()->pluck('id')->all();
        // LF-1551 — os resumos da IA que leram estes emails saem com eles.
        EmailAiSummary::purgeIndexSources($gone);
        ProcessEmail::whereIn('id', $gone)->delete();

        // As entradas do sino que apontam para elas (remetente e assunto),
        // e a triagem desses emails (LF-100456).
        if ($gone !== []) {
            DB::table('process_email_suggestions')->whereIn('process_email_id', $gone)->delete();
            DatabaseNotification::query()
                ->where('type', MailboxNewEmailNotification::class)
                ->whereIn('data->data->email_id', $gone)
                ->delete();
        }
    }
}

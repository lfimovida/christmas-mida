<?php

namespace App\Services\ProcessEmail;

use App\Models\EmailNotificationType;
use App\Models\ProcessEmail;
use App\Models\User;
use App\Notifications\MailboxNewEmailNotification;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * LF-100454 — email novo na caixa → aviso à DONA da caixa (e só a ela).
 *
 * Governado por uma linha de Definições de Email (`mailbox_new_email`):
 *   - tipo desligado     → nada;
 *   - ligado             → sino dela, sempre;
 *   - `mail_enabled`     → também um email para ela (desligado por omissão);
 *   - `push_enabled`     → também push para a app (desligado por omissão).
 *
 * O sino agrupa por remetente e assunto (o padrão writeBell do WhatsApp): um
 * segundo email da mesma pessoa com o mesmo assunto, com a entrada ainda por
 * ler e dentro de BELL_WINDOW_MINUTES, soma ao contador em vez de abrir outra.
 * O remetente e o assunto são dados da caixa dela (decisão de 07/10); o CORPO
 * do email nunca vai ao sino, ao push, ao email do aviso nem ao log.
 *
 * Email e push saem UMA vez por leitura da caixa (com quantos emails novos),
 * não um por email: uma caixa a apanhar uma manhã de emails não dispara vinte
 * pushes.
 */
class MailboxNewEmailAlert
{
    public const TYPE_KEY = 'mailbox_new_email';

    public const BELL_WINDOW_MINUTES = 60;

    /** Entradas novas no sino por leitura; o resto soma à última. */
    public const MAX_BELL_ENTRIES = 10;

    /** @param array<int, ProcessEmail> $emails emails RECEBIDOS nesta leitura */
    public function notify(User $owner, array $emails): void
    {
        if ($emails === []) {
            return;
        }

        $type = EmailNotificationType::where('key', self::TYPE_KEY)->where('is_active', true)->first();
        $setting = $type?->setting;
        if (! $setting || ! $setting->is_enabled) {
            return;
        }

        $groups = [];
        foreach ($emails as $email) {
            $from = self::senderLabel($email);
            $subject = self::subjectLabel($email);
            $key = sha1(mb_strtolower((string) $email->from_email) . '|' . mb_strtolower(self::normalizedSubject($subject)));
            $groups[$key] ??= ['key' => $key, 'from' => $from, 'subject' => $subject, 'count' => 0, 'email_id' => $email->id];
            $groups[$key]['count']++;
            // O mais recente do grupo é o que o sino abre.
            $groups[$key]['email_id'] = max($groups[$key]['email_id'], $email->id);
        }

        $written = 0;
        foreach (array_values($groups) as $group) {
            try {
                $this->writeBell($owner, $group, $written >= self::MAX_BELL_ENTRIES);
                $written++;
            } catch (\Throwable $e) {
                Log::warning('Sino de email novo não escrito', ['user_id' => $owner->id, 'exception' => get_class($e)]);
            }
        }

        $mail = (bool) ($setting->mail_enabled ?? false);
        // O canal push só entra se o tipo o pedir (BaseNotification::via).
        $notification = new MailboxNewEmailNotification([
            'count'   => count($emails),
            'senders' => array_values(array_unique(array_map(fn ($g) => $g['from'], $groups))),
            'items'   => array_slice(array_map(fn ($g) => ['from' => $g['from'], 'subject' => $g['subject'], 'count' => $g['count']], array_values($groups)), 0, 10),
            'url'     => route('process-email.inbox', [], false),
        ]);
        $notification->withMail = $mail;
        if ($notification->via($owner) === []) {
            // Por omissão: só o sino, já escrito acima.
            return;
        }
        try {
            $owner->notify($notification);
        } catch (\Throwable $e) {
            Log::warning('Email/push de email novo não enviado', ['user_id' => $owner->id, 'exception' => get_class($e)]);
        }
    }

    /**
     * Uma entrada por remetente+assunto enquanto estiver por ler e dentro da
     * janela; um email novo do mesmo grupo soma ao contador e sobe a entrada
     * (created_at). $foldIntoLatest: passado o teto de entradas desta leitura,
     * o resto soma à entrada mais recente dela em vez de encher o sino.
     */
    private function writeBell(User $owner, array $group, bool $foldIntoLatest): void
    {
        DB::transaction(function () use ($owner, $group, $foldIntoLatest) {
            $query = DatabaseNotification::query()
                ->where('notifiable_type', User::class)
                ->where('notifiable_id', $owner->id)
                ->where('type', MailboxNewEmailNotification::class)
                ->whereNull('read_at')
                ->where('created_at', '>=', now()->subMinutes(self::BELL_WINDOW_MINUTES));
            if (! $foldIntoLatest) {
                $query->where('data->data->group', $group['key']);
            }
            $existing = $query->orderByDesc('created_at')->lockForUpdate()->first();

            if ($existing) {
                $data = $existing->data;
                $data['data']['count'] = (int) ($data['data']['count'] ?? 1) + $group['count'];
                $data['data']['email_id'] = max((int) ($data['data']['email_id'] ?? 0), (int) $group['email_id']);
                $data['data']['url'] = route('process-email.inbox', ['email' => $data['data']['email_id']], false);
                $existing->data = $data;
                $existing->created_at = now();
                $existing->save();

                return;
            }

            $owner->notifications()->create([
                'id'   => (string) Str::uuid(),
                'type' => MailboxNewEmailNotification::class,
                'data' => [
                    'type'  => self::TYPE_KEY,
                    'title' => 'Email novo',
                    'data'  => [
                        'group'    => $group['key'],
                        'from'     => $group['from'],
                        'subject'  => $group['subject'],
                        'count'    => $group['count'],
                        'email_id' => $group['email_id'],
                        'url'      => route('process-email.inbox', ['email' => $group['email_id']], false),
                    ],
                    'related_model_type' => null,
                    'related_model_id'   => null,
                ],
            ]);
        });
    }

    /** «Nome» ou o endereço; nunca vazio. */
    public static function senderLabel(ProcessEmail $email): string
    {
        $label = trim((string) ($email->from_name ?: $email->from_email));

        return $label === '' ? 'remetente desconhecido' : Str::limit($label, 80);
    }

    public static function subjectLabel(ProcessEmail $email): string
    {
        $subject = trim((string) $email->subject);

        return $subject === '' ? '(sem assunto)' : Str::limit($subject, 150);
    }

    /** «Re: Fwd: Assunto» e «Assunto» são a mesma conversa. */
    public static function normalizedSubject(string $subject): string
    {
        return trim((string) preg_replace('/^((re|res|fw|fwd|enc|reenc)\s*:\s*)+/i', '', $subject));
    }
}

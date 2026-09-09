<?php

namespace App\Services;

use App\Models\RealEstateProcess;
use App\Models\RealEstateReminderLog;
use App\Models\User;
use Carbon\Carbon;

/**
 * O lembrete diário ao proprietário de um processo de imobiliário (LF-1166).
 *
 * Um único caminho de envio para o cron (reminders:real-estate-owner) e para
 * o botão «Dispara o email agora» do detalhe, para que os dois mandem
 * exactamente o mesmo email. Passa pela EmailNotificationService — o tipo
 * `real_estate_owner_reminder` é gerido em Admin → Definições de Email — e
 * cada envio que sai fica no histórico (real_estate_reminder_logs).
 */
class RealEstateOwnerReminderService
{
    public const TYPE_KEY = 'real_estate_owner_reminder';

    public static function payload(RealEstateProcess $process): array
    {
        $consultant = $process->responsibleConsultant();
        $consent = $process->rgpdSigned() ? null : $process->activeRgpdConsent();

        return [
            'client_name' => $process->owner_name,
            'client_email' => $process->owner_email,
            'process_number' => $process->number,
            'stage' => $process->stage,
            'property_label' => $process->house?->location,
            'pending_items' => $process->ownerPendingItems(),
            'consultant_name' => $consultant?->name,
            'consultant_phone' => $consultant?->phone_number,
            // O link só vai quando ainda há um pedido pendente por assinar.
            'signing_url' => ($consent && $consent->isPending()) ? $consent->publicUrl() : null,
        ];
    }

    /**
     * Envia o lembrete e regista-o. Devolve o registo, ou null quando o email
     * não saiu (tipo desligado, sem destinatário, avaria) — nesse caso nada é
     * escrito, para que o cron volte a tentar e o histórico não minta.
     */
    public static function send(RealEstateProcess $process, string $kind, ?User $sentBy = null, ?string $dedupeKey = null): ?RealEstateReminderLog
    {
        if (! filter_var($process->owner_email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        $ok = EmailNotificationService::send(
            self::TYPE_KEY,
            self::payload($process) + ['is_manual' => $kind === RealEstateReminderLog::KIND_MANUAL],
            $process,
            $process->owner_email
        );

        if (! $ok) {
            return null;
        }

        $log = RealEstateReminderLog::create([
            'real_estate_process_id' => $process->id,
            'kind' => $kind,
            'sent_by' => $sentBy?->id,
            'email_type_key' => self::TYPE_KEY,
            'recipient_email' => $process->owner_email,
            'subject' => 'Lembrete: o teu processo de imobiliário aguarda a tua ação',
            'dedupe_key' => $dedupeKey,
            'sent_at' => now(),
        ]);

        if ($kind === RealEstateReminderLog::KIND_AUTO) {
            $process->forceFill([
                'last_reminder_sent_on' => Carbon::now(RealEstateProcess::OFFICE_TIMEZONE)->toDateString(),
            ])->saveQuietly();
        }

        return $log;
    }
}

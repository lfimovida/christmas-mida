<?php

namespace App\Services;

use App\Models\RealEstateListingContractRequest;
use App\Models\RealEstateProcess;
use App\Models\RealEstateReminderLog;
use App\Models\User;
use App\Notifications\RealEstateOwnerReminderNotification;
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
            // The contract link, when a request is open and the owner still has
            // to send the signed document. Without it the reminder said «devolver
            // o contrato» and gave him nowhere to do it.
            'contract_url' => ($contractRequest = RealEstateListingContractRequest::activeFor($process))
                && $contractRequest->document_id === null
                    ? $contractRequest->publicUrl()
                    : null,
            // The property-documents link, while the owner still owes any.
            'documents_url' => ($docsRequest = \App\Models\RealEstatePropertyDocsRequest::activeFor($process))
                && $docsRequest->acceptsUploads()
                && $process->propertyDocumentsOwedByOwner() !== []
                    ? $docsRequest->publicUrl()
                    : null,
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

        // O registo é escrito ANTES do envio: a chave única é o que impede
        // duas corridas sobrepostas (cron + artisan à mão) de enviarem as
        // duas — a segunda bate no 1062 aqui e nunca chega ao email (M5).
        // Se o envio falhar, o registo sai, para que a próxima corrida repita.
        try {
            $log = RealEstateReminderLog::create([
                'real_estate_process_id' => $process->id,
                'kind' => $kind,
                'sent_by' => $sentBy?->id,
                'email_type_key' => self::TYPE_KEY,
                'recipient_email' => $process->owner_email,
                'subject' => RealEstateOwnerReminderNotification::SUBJECT,
                'dedupe_key' => $dedupeKey,
                'sent_at' => now(),
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            if ((string) ($e->errorInfo[1] ?? '') === '1062') {
                return null; // outra corrida já enviou o de hoje
            }
            throw $e;
        }

        $ok = EmailNotificationService::send(
            self::TYPE_KEY,
            self::payload($process) + ['is_manual' => $kind === RealEstateReminderLog::KIND_MANUAL],
            $process,
            $process->owner_email
        );

        if (! $ok) {
            $log->delete();

            return null;
        }

        if ($kind === RealEstateReminderLog::KIND_AUTO) {
            $process->forceFill([
                'last_reminder_sent_on' => Carbon::now(RealEstateProcess::OFFICE_TIMEZONE)->toDateString(),
            ])->saveQuietly();
        }

        return $log;
    }
}

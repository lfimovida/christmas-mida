<?php

namespace App\Services\MidaMeet\Finance;

use App\Models\EmailNotificationType;
use App\Services\EmailNotificationService;
use Illuminate\Support\Facades\DB;

/**
 * Prepared adapter for Email Settings. Delivery is deliberately held until
 * financial alert policy and recipients are approved.
 */
final class EmailSettingsFinancialAlertDelivery implements FinancialAlertDelivery
{
    public const TYPE = 'mida_finance_alert';
    private const MAX_ATTEMPTS = 3;

    public function deliver(array $event): void
    {
        $requestId = $event['request_id'] ?? $event['event_hash'] ?? '';
        $eventHash = $event['event_hash'] ?? '';
        if (! is_string($requestId) || $requestId === '' || strlen($requestId) > 128
            || ! is_string($eventHash) || ! preg_match('/^[a-f0-9]{64}$/D', $eventHash)) {
            throw new \InvalidArgumentException('Valid financial alert event and request identities are required');
        }
        DB::transaction(function () use ($requestId, $eventHash): void {
            $alert = DB::table('mida_finance_alerts')->where('event_hash', $eventHash)->lockForUpdate()->first();
            if (!$alert) {
                throw new \InvalidArgumentException('Unknown financial alert event');
            }
            if (DB::table('mida_finance_alert_attempts')->where('event_hash', $eventHash)->where('request_id', $requestId)->exists()) {
                return;
            }
            $attempts = DB::table('mida_finance_alert_attempts')->where('event_hash', $eventHash)->count();
            $latest = DB::table('mida_finance_alert_attempts')->where('event_hash', $eventHash)->latest('attempted_at')->first();
            if ($attempts >= self::MAX_ATTEMPTS || ($latest && now()->lt(\Illuminate\Support\Carbon::parse($latest->attempted_at)->addMinutes(15)))) {
                return;
            }
            $authorised = [];
            $error = null;
            try {
                $type = EmailNotificationType::with('setting')->where('key', self::TYPE)->first();
                $setting = $type?->setting;
                $recipients = $setting ? EmailNotificationService::getRecipients($setting) : [];
                $authorised = collect($recipients)->filter(fn ($recipient) => $recipient instanceof \App\Models\User
                    && $recipient->hasAnyRole(['CEO', 'SuperAdmin']))->pluck('id')->unique()->sort()->values()->all();
                $status = $recipients === [] ? 'no_recipients' : ($authorised === [] ? 'unauthorized' : 'held_disabled');
            } catch (\Throwable) {
                $status = 'preparation_failed';
                $error = 'recipient_resolution_failed';
            }
            DB::table('mida_finance_alert_attempts')->insert([
                'request_id' => $requestId, 'event_hash' => $eventHash, 'status' => $status,
                'recipients' => json_encode($authorised, JSON_THROW_ON_ERROR), 'last_error' => $error,
                'attempted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    }
}

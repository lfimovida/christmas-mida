<?php

namespace App\Services\MidaMeet;

use App\Models\MidaMeeting;
use App\Services\EmailNotificationService;
use Illuminate\Support\Facades\Log;
use App\Services\MidaMeet\Finance\MeetingFinance;

/** Durable, generation-aware minutes persistence shared by callbacks and sync. */
final class MeetingMinutes
{
    public static function store(MidaMeeting $meeting, string $text, string $generation, ?array $usage = null): array
    {
        return MeetingLock::run($meeting->id, function () use ($meeting, $text, $generation, $usage): array {
            $locked = $meeting->newQuery()->whereKey($meeting->id)->first();
            if (! $locked || $locked->data_purged_at || ! hash_equals((string) $locked->generation, $generation)) {
                return ['stored' => false, 'reason' => 'generation'];
            }
            if (trim($text) === '') {
                return ['stored' => false, 'reason' => 'empty'];
            }
            // Every ingestion path, including artifact recovery, uses the same generation.
            if ($usage !== null) {
                $usage = MeetingState::usage($usage);
                if (isset($usage['session']) && $usage['session'] !== $generation) {
                    return ['stored' => false, 'reason' => 'usage_generation'];
                }
                $usage['session'] = $generation;
            }
            if ($locked->minutes !== null && $locked->generation === $generation) {
                if ($usage !== null) {
                    $locked->forceFill(['usage' => MidaMeeting::mergeUsage($locked->usage, $usage), 'last_callback_at' => now()])->save();
                    MeetingFinance::captureSafely($locked);
                }

                return ['stored' => false, 'reason' => 'duplicate'];
            }
            $fill = ['minutes' => trim($text), 'minutes_received_at' => $locked->minutes_received_at ?? now(), 'last_callback_at' => now()];
            if ($usage !== null) {
                $fill['usage'] = MidaMeeting::mergeUsage($locked->usage, $usage);
            }
            $locked->forceFill($fill)->save();

            // Close local retry receipts only after this generation's minutes are durable.
            foreach ($locked->events()->where('kind', 'error')->where('text', 'like', '%"type":"minutes_retry"%')->get() as $event) {
                $receipt = json_decode((string) $event->text, true);
                if (is_array($receipt) && ($receipt['generation'] ?? null) === $generation && ($receipt['status'] ?? null) === 'pending') {
                    $receipt['status'] = 'completed';
                    $event->forceFill(['text' => json_encode($receipt, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)])->save();
                }
            }

            $result = ['stored' => true, 'notify' => $locked->notification_sent_at === null];
            MeetingFinance::captureSafely($locked);

            return $result;
        });
    }

    public static function retryNotification(MidaMeeting $meeting): bool
    {
        return MeetingLock::run($meeting->id, function () use ($meeting): bool {
            $locked = $meeting->newQuery()->whereKey($meeting->id)->first();
            if (! $locked || ! $locked->minutes || $locked->notification_sent_at) {
                return false;
            }
            $attempts = (int) $locked->notification_attempts;
            if ($attempts >= 5) {
                return false;
            }
            if ($locked->notification_last_attempt_at && $locked->notification_last_attempt_at->gt(now()->subSeconds(30 * (2 ** min($attempts, 4))))) {
                return false;
            }
            $locked->forceFill(['notification_attempts' => $attempts + 1, 'notification_last_attempt_at' => now()])->save();
            try {
                if (! EmailNotificationService::send('mida_meeting_minutes', ['title' => $locked->title, 'date' => ($locked->started_at ?? $locked->created_at)?->timezone(config('app.timezone'))->format('d/m/Y H:i'), 'url' => route('mida-meetings.show', $locked->uuid)], $locked)) {
                    $locked->forceFill(['notification_last_error' => 'notification_failed'])->save();

                    return false;
                }
                $locked->forceFill(['notification_sent_at' => now(), 'notification_last_error' => null])->save();

                return true;
            } catch (\Throwable $e) {
                $locked->forceFill(['notification_last_error' => 'notification_failed'])->save();
                Log::warning("Mida minutes notification failed for {$locked->uuid}");

                return false;
            }
        });
    }
}

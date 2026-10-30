<?php

namespace App\Services\MidaMeet;

use App\Models\MidaMeeting;

/** Safe, revisioned platform snapshot of provider capture control. */
final class MeetingCapture
{
    public const STATES = ['requested', 'joining', 'awaiting_authorization', 'authorized', 'starting', 'capturing', 'stopping', 'stopped', 'closed', 'blocked'];

    public static function default(): array
    {
        return ['mode' => 'controlled', 'state' => 'blocked', 'revision' => 0, 'generation' => null, 'reason' => 'capture_not_verified', 'provider_confirmed' => false];
    }

    public static function current(MidaMeeting $meeting): array
    {
        $event = $meeting->events()->where('kind', 'state')
            ->where('text', 'like', '{"type":"capture_control","generation":"'.$meeting->generation.'",%')
            ->latest('id')->first();
        if (! $event) {
            return self::default();
        }
        $data = json_decode((string) $event->text, true);
        $snapshot = $data['snapshot'] ?? null;
        if (! is_array($snapshot) || ($snapshot['generation'] ?? null) !== $meeting->generation
            || ! in_array($snapshot['state'] ?? null, self::STATES, true)
            || ! is_int($snapshot['revision'] ?? null) || $snapshot['revision'] < 0) {
            return [...self::default(), 'generation' => $meeting->generation, 'reason' => 'stored_capture_unavailable'];
        }
        $snapshot = array_intersect_key($snapshot, self::default());
        $snapshot['provider_confirmed'] = $snapshot['state'] === 'capturing' && ($snapshot['provider_confirmed'] ?? false) === true;

        return $snapshot;
    }

    /** Must be called while MeetingLock is held. */
    public static function apply(MidaMeeting $meeting, mixed $capture): array
    {
        $previous = self::current($meeting);
        if (! is_array($capture) || ($capture['mode'] ?? null) !== 'controlled') {
            return $previous;
        }
        $generation = (string) ($capture['generation'] ?? '');
        if ($generation === '' || ! hash_equals((string) $meeting->generation, $generation)) {
            return $previous;
        }
        $revision = filter_var($capture['revision'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $state = is_string($capture['state'] ?? null) && in_array($capture['state'], self::STATES, true) ? $capture['state'] : null;
        if ($revision === false || $state === null) {
            return self::blocked($meeting, $previous, 'invalid_capture_state');
        }
        $snapshot = [
            'mode' => 'controlled', 'state' => $state, 'revision' => (int) $revision,
            'generation' => $generation,
            'reason' => self::reason($capture['reason'] ?? null),
            'provider_confirmed' => $state === 'capturing' && ($capture['provider_confirmed'] ?? false) === true,
        ];
        if ((int) ($previous['revision'] ?? 0) > $revision) {
            return $previous;
        }
        if ((int) ($previous['revision'] ?? 0) === $revision && $previous['generation'] === $generation) {
            return $previous === $snapshot ? $previous : self::blocked($meeting, $previous, 'capture_revision_conflict');
        }
        // Terminal states cannot be reopened by an old/equal revision.
        if ($previous['generation'] === $generation) {
            if ($state !== 'blocked' && (($previous['state'] ?? null) === 'closed' || (($previous['state'] ?? null) === 'stopped' && $state !== 'closed'))) {
                return $previous;
            }
            if (($previous['state'] ?? null) === 'blocked' && $state !== 'blocked') {
                return $previous;
            }
        }
        $meeting->events()->create(['at' => now(), 'kind' => 'state', 'text' => json_encode(['type' => 'capture_control', 'generation' => $generation, 'revision' => (int) $revision, 'snapshot' => $snapshot], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);

        return $snapshot;
    }

    private static function blocked(MidaMeeting $meeting, array $previous, string $reason): array
    {
        $revision = (int) ($previous['revision'] ?? 0) + 1;
        $snapshot = ['mode' => 'controlled', 'state' => 'blocked', 'revision' => $revision, 'generation' => $meeting->generation, 'reason' => $reason, 'provider_confirmed' => false];
        $meeting->events()->create(['at' => now(), 'kind' => 'state', 'text' => json_encode(['type' => 'capture_control', 'generation' => $meeting->generation, 'revision' => $revision, 'snapshot' => $snapshot], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);

        return $snapshot;
    }

    private static function reason(mixed $reason): ?string
    {
        return is_scalar($reason) && trim((string) $reason) !== '' ? mb_substr(preg_replace('/[^a-zA-Z0-9_.:-]+/', '_', (string) $reason) ?: 'unknown', 0, 120) : null;
    }
}

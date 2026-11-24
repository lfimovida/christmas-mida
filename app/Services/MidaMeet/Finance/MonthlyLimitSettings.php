<?php

namespace App\Services\MidaMeet\Finance;

use App\Models\EmailNotificationSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * LF-1922: the monthly limit set on /mida/financeiro. Stored as a versioned `limit` record through the
 * billing importer (immutable versions = the change history), valid from the month it was set until changed.
 * Recipients are the roles on Email Settings › mida_finance_alert; delivery stays off (André's decision).
 */
final class MonthlyLimitSettings
{
    /** `until` of a standing limit: open-ended, superseded by a later one. */
    public const OPEN_UNTIL = '9999-12-01T00:00:00Z';
    public const CURRENCY = 'USD';
    public const ROLES = ['CEO', 'SuperAdmin'];

    public function save(User $user, string $threshold, string $basis, array $roles): void
    {
        $from = now('UTC')->format('Y-m-01\T00:00:00\Z');
        $externalId = 'standing-'.substr($from, 0, 7);

        DB::transaction(function () use ($user, $threshold, $basis, $roles, $from, $externalId): void {
            $version = (int) DB::table('mida_finance_records')->where('kind', 'limit')->where('external_id', $externalId)->lockForUpdate()->max('version') + 1;
            (new SyntheticBillingImport)->import(json_encode(['schema_version' => 1, 'synthetic' => true, 'source' => 'screen://mida/financeiro',
                'records' => [['kind' => 'limit', 'provider' => '*', 'account' => 'mida-meetings', 'service' => '*', 'external_id' => $externalId,
                    'version' => $version, 'from' => $from, 'until' => self::OPEN_UNTIL, 'currency' => self::CURRENCY,
                    'payload' => ['threshold' => $threshold, 'basis' => $basis, 'reference' => 'user:'.$user->id]]],
            ], JSON_THROW_ON_ERROR));

            // Same list as Email Settings; is_enabled is never touched here. Specific emails already set
            // there are kept (type becomes «mixed»), never silently dropped.
            $setting = $this->setting();
            $setting?->update(['recipient_type' => in_array($setting->recipient_type, ['emails', 'mixed'], true) ? 'mixed' : 'roles',
                'recipient_roles' => array_values(array_intersect(self::ROLES, $roles))]);
        });
    }

    /** Read-only: current standing limit, recipient roles and the last 20 changes. */
    public function state(): array
    {
        $rows = DB::table('mida_finance_records')->where('kind', 'limit')->where('until', self::OPEN_UNTIL)
            ->orderByDesc('id')->limit(20)->get(['from', 'payload', 'created_at']);
        $changes = $rows->map(function ($row) {
            $payload = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            $userId = (int) str_replace('user:', '', $payload['reference'] ?? '');

            return ['at' => $row->created_at, 'from' => $row->from, 'threshold' => $payload['threshold'], 'basis' => $payload['basis'], 'user_id' => $userId];
        });
        $names = User::whereIn('id', $changes->pluck('user_id')->filter())->pluck('name', 'id');
        $month = now('UTC')->format('Y-m-01\T00:00:00\Z');
        // Rows are newest first, so the first one starting at or before this month is the one in force.
        $current = $changes->first(fn ($c) => $c['from'] <= $month);
        $setting = $this->setting();

        return [
            'currency' => self::CURRENCY,
            'current' => $current ? array_intersect_key($current, array_flip(['from', 'threshold', 'basis'])) : null,
            'roles' => array_values(array_intersect(self::ROLES, in_array($setting?->recipient_type, ['roles', 'mixed'], true) ? ($setting->recipient_roles ?? []) : [])),
            'delivery' => 'disabled',
            'history' => $changes->map(fn ($c) => ['at' => $c['at'], 'from' => $c['from'], 'threshold' => $c['threshold'],
                'basis' => $c['basis'], 'by' => $names[$c['user_id']] ?? null])->values()->all(),
        ];
    }

    private function setting(): ?EmailNotificationSetting
    {
        return EmailNotificationSetting::whereHas('notificationType', fn ($q) => $q->where('key', EmailSettingsFinancialAlertDelivery::TYPE))->first();
    }
}

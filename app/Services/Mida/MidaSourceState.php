<?php

namespace App\Services\Mida;

use App\Models\MidaDataSource;
use Throwable;

final class MidaSourceState
{
    public static function run(MidaDataSource|string $source, bool|callable $dryRun, ?callable $callback = null): mixed
    {
        if (is_callable($dryRun)) {
            $callback = $dryRun;
            $dryRun = false;
        }
        $key = $source instanceof MidaDataSource ? (string) $source->key : $source;
        $callback ??= static fn () => null;
        $empty = ['source' => $key, 'found' => 0, 'ingested' => 0, 'skipped' => 0, 'failed' => 0, 'documents' => []];
        if (! MidaDataSource::isEnabled($key)) {
            return $empty + ['skipped_reason' => 'disabled'];
        }

        if ($dryRun) {
            return $callback();
        }

        $record = $source instanceof MidaDataSource
            ? $source
            : MidaDataSource::query()->where('key', $key)->first();
        if ($record === null) {
            return $empty + ['skipped_reason' => 'missing'];
        }
        $claimTime = now();
        $claimed = MidaDataSource::query()
            ->whereKey($record->getKey())
            ->where('enabled', true)
            ->where(function ($query) {
                $query->whereNull('status')
                    ->orWhere('status', '!=', 'running')
                    ->orWhere(function ($stale) {
                        $stale->where('status', 'running')->where('last_attempt_at', '<=', now()->subMinutes(60));
                    });
            })
            ->update(['last_attempt_at' => $claimTime, 'status' => 'running', 'last_error' => null]);
        if ($claimed !== 1) {
            return $empty + ['skipped_reason' => 'already_running'];
        }

        try {
            $result = $callback();
            $record->refresh();
            $failed = is_array($result) && ((int) ($result['failed'] ?? 0) > 0);
            MidaDataSource::query()->whereKey($record->getKey())->where('status', 'running')->where('last_attempt_at', $claimTime)->update([
                'last_success_at' => $failed ? $record->last_success_at : now(),
                'status' => $failed ? (((int) ($result['ingested'] ?? 0) + (int) ($result['skipped'] ?? 0)) > 0 ? 'partial' : 'failed') : 'success',
                'last_error' => $failed ? 'A execução terminou com falhas.' : null,
            ]);

            return $result;
        } catch (Throwable $exception) {
            MidaDataSource::query()->whereKey($record->getKey())->where('status', 'running')->where('last_attempt_at', $claimTime)->update([
                'status' => 'failed',
                'last_error' => 'A execução da fonte falhou.',
            ]);
            throw $exception;
        }
    }
}

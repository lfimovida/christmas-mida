<?php

namespace App\Console\Commands;

use App\Models\MidaConversation;
use App\Services\Mida\MidaFragmentStore;
use App\Services\Mida\MidaPrivateQueries;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class PruneMidaPrivateHistory extends Command
{
    protected $signature = 'mida:prune-private-history {--dry-run : Count eligible rows without deleting}';

    protected $description = 'Evaluate MIDA conversation/quarantine retention; effective purge requires explicit activation';

    public static function purgeEnabled(): bool
    {
        // Safety exception to config-only reads: cached true cannot override a
        // disabled/missing runtime switch. With config:cache, export the flag
        // to the command/container; a value only in .env fails closed.
        return config('services.mida.retention_purge_enabled') === true
            && Env::get('MIDA_RETENTION_PURGE_ENABLED', false) === true;
    }

    public function handle(MidaFragmentStore $store): int
    {
        if (! $this->option('dry-run') && ! self::purgeEnabled()) {
            $this->error('MIDA retention purge disabled. Use --dry-run; activation requires approved scope and an explicit runtime flag. Nothing deleted.');

            return self::FAILURE;
        }

        $days = config('services.mida.retention_days');
        if ((! is_int($days) && ! is_string($days)) || ! preg_match('/^[1-9][0-9]*$/D', (string) $days)
            || (string) (int) $days !== (string) $days) {
            $this->error('Invalid retention: MIDA_CONVERSATION_RETENTION_DAYS must be a positive integer. Nothing deleted.');

            return self::FAILURE;
        }
        try {
            $now = Carbon::now(config('app.timezone'));
            // Guard before Carbon arithmetic: huge integers can wrap rather
            // than throw and must never turn into a future deletion cutoff.
            if ((int) $days > Carbon::create(1000, 1, 1, 0, 0, 0, config('app.timezone'))->diffInDays($now)) {
                throw new \UnexpectedValueException;
            }
            $cutoff = $now->subDays((int) $days);
            if ($cutoff->year < 1000) {
                throw new \UnexpectedValueException;
            }
        } catch (\Throwable) {
            $this->error('Invalid retention date range. Nothing deleted.');

            return self::FAILURE;
        }
        // Fail before any conversation deletion on a partial deployment.
        try {
            if (! Schema::hasColumn('mida_memories', 'retention_started_at')
                || ! Schema::hasTable('mida_memory_retention_state')
                || ! DB::table('mida_memory_retention_state')->where('id', 1)->where('ready', true)->exists()
                || DB::table('information_schema.TRIGGERS')->where('TRIGGER_SCHEMA', DB::connection()->getDatabaseName())
                    ->where('EVENT_OBJECT_TABLE', 'mida_memories')
                    ->whereIn('TRIGGER_NAME', ['mida_memory_retention_insert', 'mida_memory_retention_update'])->count() !== 2) {
                throw new \UnexpectedValueException;
            }
        } catch (\Throwable) {
            $this->error('MIDA retention schema is incomplete. Nothing deleted.');

            return self::FAILURE;
        }
        $conversations = 0;
        $memories = 0;
        $failures = 0;
        $dryRun = (bool) $this->option('dry-run');

        MidaPrivateQueries::run(function () use ($store, $cutoff, $dryRun, &$conversations, &$memories, &$failures): void {
            $this->conversationCandidates()->chunkById(100, function ($rows) use ($store, $cutoff, $dryRun, &$conversations, &$failures): void {
                foreach ($rows as $row) {
                    try {
                        $store->withOwnerLock((int) $row->user_id, function () use ($store, $row, $cutoff, $dryRun, &$conversations): void {
                            // Recheck under the writer fence: a newly active chat must survive.
                            $conversation = $this->conversationCandidates()->find($row->id);
                            if ($conversation && $this->conversationExpired($conversation, $cutoff)) {
                                if (! $dryRun) {
                                    // Retention must not purge younger opaque memories
                                    // via the explicit owner-wide conversation erasure hook.
                                    $store->deleteConversation($conversation, purgeOwnerQuarantine: false);
                                }
                                $conversations++;
                            }
                        });
                    } catch (\Throwable $exception) {
                        $failures++;
                        Log::warning('MIDA conversation retention will retry', ['conversation_id' => (int) $row->id, 'error_class' => $exception::class]);
                    }
                }
            });
            DB::table('mida_memories')
                ->select('user_id')->distinct()->chunkById(100, function ($owners) use ($store, $cutoff, $dryRun, &$memories, &$failures): void {
                    foreach ($owners as $owner) {
                        try {
                            $store->withOwnerLock((int) $owner->user_id, function () use ($store, $owner, $cutoff, $dryRun, &$memories, &$failures): void {
                                $rows = DB::table('mida_memories')->where('user_id', $owner->user_id)->get(['id', 'retention_started_at']);
                                $ids = $rows->pluck('id')->map(fn ($id) => (int) $id)->all();
                                $proven = DB::connection('mida_lifecycle_gate')->table('mida_memory_lifecycles')->whereIn('memory_id', $ids)
                                    ->where('revoked', false)->pluck('memory_id')->map(fn ($id) => (int) $id)->all();
                                $ids = [];
                                foreach ($rows as $row) {
                                    if (in_array((int) $row->id, $proven, true)) {
                                        continue;
                                    }
                                    try {
                                        if ($this->persistedDate($row->retention_started_at, 'UTC')->lessThanOrEqualTo($cutoff)) {
                                            $ids[] = (int) $row->id;
                                        }
                                    } catch (\UnexpectedValueException) {
                                        $failures++;
                                        Log::warning('MIDA retention date anomaly; row preserved', ['memory_id' => (int) $row->id]);
                                    }
                                }
                                if (! $dryRun && $ids !== []) {
                                    // Also catches owners with no surviving conversation.
                                    $deleted = $store->mutateMemories($ids, fn () => DB::table('mida_memories')->where('user_id', $owner->user_id)->whereIn('id', $ids)
                                        ->where('retention_started_at', '<=', $cutoff->copy()->utc()->format('Y-m-d H:i:s'))->delete());
                                    $memories += $deleted;
                                } else {
                                    $memories += count($ids);
                                }
                            });
                        } catch (\Throwable $exception) {
                            $failures++;
                            Log::warning('MIDA quarantine retention will retry', ['owner_id' => (int) $owner->user_id, 'error_class' => $exception::class]);
                        }
                    }
                }, 'user_id');
        });

        $this->info(($dryRun ? 'Dry run: ' : '')."conversations={$conversations}, quarantined_memories={$memories}, failures={$failures}");

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function conversationCandidates()
    {
        return MidaConversation::query()->select(['id', 'user_id', 'created_at', 'updated_at']);
    }

    private function conversationExpired(MidaConversation $conversation, Carbon $cutoff): bool
    {
        $activity = $this->persistedDate($conversation->getRawOriginal('updated_at') ?? $conversation->getRawOriginal('created_at'));
        foreach ($conversation->messages()->select('created_at')->toBase()->cursor() as $message) {
            $activity = $activity->max($this->persistedDate($message->created_at));
        }

        return $activity->lessThanOrEqualTo($cutoff);
    }

    /** Never infer an absent/invalid persisted timestamp from the run time. */
    private function persistedDate(mixed $value, ?string $timezone = null): Carbon
    {
        if (! is_string($value) || ! preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $value)) {
            throw new \UnexpectedValueException('Invalid persisted retention timestamp; row preserved.');
        }
        try {
            $date = Carbon::createFromFormat('!Y-m-d H:i:s', $value, $timezone ?? config('app.timezone'));
            if ($date->format('Y-m-d H:i:s') !== $value) {
                throw new \UnexpectedValueException;
            }
            // Choose the later occurrence of a repeated local hour: never
            // delete early or retain ambiguous history indefinitely.
            $transitions = $date->getTimezone()->getTransitions($date->timestamp - 86400, $date->timestamp + 86400) ?: [];
            $instants = [];
            foreach (array_unique(array_column($transitions, 'offset')) as $offset) {
                $candidate = Carbon::createFromTimestampUTC($date->timestamp + $date->offset - $offset)->setTimezone($date->getTimezone());
                if ($candidate->format('Y-m-d H:i:s') === $value) {
                    $instants[] = $candidate->timestamp;
                }
            }
            if ($instants !== []) {
                $date = Carbon::createFromTimestampUTC(max($instants))->setTimezone($date->getTimezone());
            }

            return $date;
        } catch (\Throwable) {
            throw new \UnexpectedValueException('Invalid persisted retention timestamp; row preserved.');
        }
    }
}

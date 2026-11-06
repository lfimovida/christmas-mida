<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class EmailAiSummary extends Model
{
    protected $guarded = [];

    protected $casts = ['criteria' => 'array', 'coverage' => 'array', 'generated_at' => 'datetime', 'started_at' => 'datetime'];

    /** Coordinate writers and erasure even when source tables are MyISAM. */
    public static function withProcessLocks(array $proposalIds, callable $callback): mixed
    {
        $connection = DB::connection();
        $ids = array_values(array_unique(array_filter(array_map('intval', $proposalIds))));
        sort($ids, SORT_NUMERIC);
        $locks = [];
        try {
            foreach ($ids as $id) {
                $name = 'lf-email-summary:'.substr(hash('sha256', $connection->getDatabaseName()), 0, 16).':'.$id;
                $locked = $connection->selectOne('SELECT GET_LOCK(?, 5) AS acquired', [$name]);
                if ((int) $locked->acquired !== 1) {
                    throw new \RuntimeException('Email summary lifecycle is busy. Retry later.');
                }
                $locks[] = $name;
            }

            return $callback();
        } finally {
            foreach (array_reverse($locks) as $name) {
                $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$name]);
            }
        }
    }

    public static function purgeProposal(int $proposalId): void
    {
        DB::transaction(function () use ($proposalId) {
            self::erase(DB::table('email_ai_summary_sources')->where('proposal_id', $proposalId)->pluck('summary_id')->all());
        });
    }

    public static function purgeSource(int $proposalId, string $type, int $sourceId): void
    {
        DB::transaction(function () use ($proposalId, $type, $sourceId) {
            self::erase(DB::table('email_ai_summary_sources')->where('proposal_id', $proposalId)
                ->where('source_type', $type)->where('source_id', $sourceId)->pluck('summary_id')->all());
        });
    }

    /**
     * LF-1551 — summaries that read emails of the mailbox INDEX (no process):
     * they go when those rows go (MailboxRetention), or when the email is
     * linked to a process (its text becomes process data, with its own rules).
     *
     * @param  array<int, int>  $emailIds
     */
    public static function purgeIndexSources(array $emailIds): void
    {
        if ($emailIds === []) {
            return;
        }
        DB::transaction(function () use ($emailIds) {
            self::erase(DB::table('email_ai_summary_sources')->whereNull('proposal_id')->where('source_type', 'process_email')
                ->whereIn('source_id', $emailIds)->pluck('summary_id')->unique()->values()->all());
        });
    }

    /** LF-1551 — her summaries that read index emails and are older than the index retention. */
    public static function pruneIndexSummaries(int $userId, int $days): void
    {
        DB::transaction(function () use ($userId, $days) {
            self::erase(static::where('requested_by', $userId)->where('created_at', '<', now()->subDays($days))
                ->whereIn('id', DB::table('email_ai_summary_sources')->whereNull('proposal_id')->select('summary_id'))
                ->pluck('id')->all());
        });
    }

    public static function forgetUser(int $userId): void
    {
        DB::transaction(function () use ($userId) {
            self::erase(static::where('requested_by', $userId)->pluck('id')->all());
            DB::table('email_mailbox_visits')->where('user_id', $userId)->delete();
        });
    }

    private static function erase(array $ids): void
    {
        // These new tables are explicitly InnoDB. Lock the parent before
        // deleting every link of a mixed summary; never rely on cascades.
        static::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
        static::whereIn('id', $ids)->delete();
        DB::table('email_ai_summary_sources')->whereIn('summary_id', $ids)->delete();
    }
}

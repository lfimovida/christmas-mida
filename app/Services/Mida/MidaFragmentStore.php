<?php

namespace App\Services\Mida;

use App\Models\MidaMessage;
use App\Models\Proposal;
use App\Models\User;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;

/** Durable, process-scoped storage for newly generated Mida response fragments. */
final class MidaFragmentStore
{
    private const LOCK_TIMEOUT = 2;

    private array $erasureLeases = [];

    /** Locks held by this PHP connection, used to make nested store calls safe. */
    private array $heldResourceLocks = [];

    private array $erasureTransactions = [];

    /** Prepared bytes are reusable only while their owner fence is held. */
    private array $readingMessages = [];

    /** Only shared during batch preparation, never across its delivery callback. */
    private ?\Illuminate\Support\Collection $readingWithdrawalPlans = null;

    /** Durable withdrawal publication never waits for a reader's advisory lock. */
    public function beginWithdrawal(int $id, array $plan): int
    {
        return MidaPrivateQueries::run(function () use ($id, $plan): int {
            $gate = $this->gate();

            return $gate->transaction(function () use ($gate, $id, $plan): int {
                $gate->table('mida_process_lifecycles')->insertOrIgnore([
                    'proposal_id' => $id, 'version' => 1, 'revoked' => false,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $row = $gate->table('mida_process_lifecycles')->where('proposal_id', $id)->lockForUpdate()->first();
                $previous = json_decode($row->pending_erasure ?? 'null', true);
                $revoked = json_decode($row->revoked_receipts ?? '[]', true, flags: JSON_THROW_ON_ERROR);
                $merged = [];
                foreach (['message_ids', 'title_ids', 'memory_ids', 'lead_ids', 'argument_message_ids'] as $kind) {
                    $merged[$kind] = array_values(array_unique(array_map('intval', array_merge($previous['plan'][$kind] ?? [], $plan[$kind] ?? []))));
                    sort($merged[$kind], SORT_NUMERIC);
                }
                $merged['argument_receipts'] = array_values(array_unique(array_merge($previous['plan']['argument_receipts'] ?? [], $plan['argument_receipts'] ?? [])));
                sort($merged['argument_receipts'], SORT_STRING);
                $revoked = array_values(array_unique(array_merge($revoked, $merged['argument_receipts'])));
                sort($revoked, SORT_STRING);
                if (($previous['kind'] ?? null) === 'consent_withdrawal' && $previous['plan'] === $merged
                    && json_decode($row->revoked_receipts ?? '[]', true) === $revoked) {
                    return (int) $row->version;
                }
                $token = (int) $row->version + 1;
                $gate->table('mida_process_lifecycles')->where('proposal_id', $id)->update([
                    'version' => $token, 'revoked' => true,
                    'pending_erasure' => json_encode(['kind' => 'consent_withdrawal', 'token' => $token, 'plan' => $merged], JSON_THROW_ON_ERROR),
                    'revoked_receipts' => json_encode($revoked, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);

                return $token;
            });
        });
    }

    /** Read from autocommit, including while the caller owns an older snapshot. */
    public function withdrawnProcessIds(array $ids = []): array
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return [];
        }
        $query = $this->gate()->table('mida_process_lifecycles')->where('revoked', true);
        if ($ids !== []) {
            $query->whereIn('proposal_id', array_map('intval', $ids));
        }

        $withdrawn = $query->pluck('proposal_id')->map(fn ($id) => (int) $id);
        $primary = $this->withdrawalPlans()->keys()->map(fn ($id) => (int) $id);
        if ($ids !== []) {
            $primary = $primary->intersect(array_map('intval', $ids));
        }

        // LF-252: a titular of a FUNDED process withdrew — the data stays by
        // law, but the Mida stops using it, exactly like a full withdrawal.
        $partial = RgpdConsentWithdrawalService::partiallyWithdrawnProposalIds($ids);

        return $withdrawn->merge($primary)->merge($partial)->unique()->values()->all();
    }

    public function processVersionsCurrent(array $versions): bool
    {
        if ($versions === []) {
            return true;
        }
        if (DB::connection()->getDriverName() !== 'mysql') {
            return false;
        }
        if ($this->withdrawalPlans()->keys()->intersect(array_keys($versions))->isNotEmpty()) {
            return false;
        }
        $rows = $this->gate()->table('mida_process_lifecycles')->whereIn('proposal_id', array_keys($versions))->get()->keyBy('proposal_id');
        foreach ($versions as $id => $version) {
            $row = $rows[$id] ?? null;
            if (! $version || ! $row || $row->revoked || (int) $row->version !== (int) $version) {
                return false;
            }
        }

        return true;
    }

    public function pendingWithdrawalLeadIds(): array
    {
        return $this->pendingWithdrawalRows()->map(fn ($row) => json_decode($row->pending_erasure, true)['plan'])->merge($this->withdrawalPlans()->values())->flatMap(fn ($plan) => $plan['lead_ids'] ?? [])
            ->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    public function pendingWithdrawalReceiptHashes(): array
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return [];
        }

        // Technical tombstones outlive physical cleanup: a stale provider turn
        // cannot reuse old ciphertext after the retry plan has been cleared.
        // A missing column fails closed through the caller's receipt guard.
        return $this->gate()->table('mida_process_lifecycles')->where(function ($query): void {
            $query->whereNotNull('revoked_receipts')->orWhereNotNull('pending_erasure');
        })->get(['revoked_receipts', 'pending_erasure'])->flatMap(function ($row): array {
            return array_merge(json_decode($row->revoked_receipts ?? '[]', true, flags: JSON_THROW_ON_ERROR),
                json_decode($row->pending_erasure ?? 'null', true)['plan']['argument_receipts'] ?? []);
        })->merge($this->withdrawalPlans()->values()->flatMap(fn ($plan) => $plan['argument_receipts'] ?? []))->unique()->values()->all();
    }

    public function withOwnerLock(int $ownerId, #[SensitiveParameter] callable $callback): mixed
    {
        return $this->locked($callback, [], [$ownerId]);
    }

    /** A scheduler retries durable plans; no queue worker or live request is required. */
    public function pendingWithdrawalIds(int $limit = 25): array
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return [];
        }

        return $this->gate()->table('mida_process_lifecycles')->whereNotNull('pending_erasure')
            ->where('pending_erasure->kind', 'consent_withdrawal')
            ->orderByRaw("COALESCE(JSON_UNQUOTE(JSON_EXTRACT(pending_erasure, '$.last_attempt_at')), '')")
            ->orderBy('proposal_id')->limit(max(1, min($limit, 100)))->pluck('proposal_id')->map(fn ($id) => (int) $id)->all();
    }

    private function pendingWithdrawalRows(): \Illuminate\Support\Collection
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return collect();
        }

        return $this->gate()->table('mida_process_lifecycles')->whereNotNull('pending_erasure')
            ->where('pending_erasure->kind', 'consent_withdrawal')->get(['proposal_id', 'pending_erasure']);
    }

    /** Failure leaves both the revocation and discovery plan durable for another process. */
    public function retryWithdrawalPurge(int $id): bool
    {
        try {
            $pending = json_decode($this->lifecycle($id)?->pending_erasure ?? 'null', true);
            if (($pending['kind'] ?? null) !== 'consent_withdrawal') {
                return true;
            }
            $token = (int) $pending['token'];
            // Fair rotation survives restarts and sub-second attempts. A busy
            // first page must not starve every process beyond the run's limit.
            $this->gate()->table('mida_process_lifecycles')->where('proposal_id', $id)->where('version', $token)
                ->where('pending_erasure->kind', 'consent_withdrawal')->where('pending_erasure->token', $token)
                ->update(['pending_erasure->last_attempt_at' => now()->format('Y-m-d H:i:s.u')]);
            $finished = false;
            $this->locked(function () use ($id, $token, &$finished): void {
                $row = $this->lifecycle($id);
                $pending = json_decode($row?->pending_erasure ?? 'null', true);
                if (($pending['kind'] ?? null) !== 'consent_withdrawal' || (int) ($pending['token'] ?? 0) !== $token) {
                    return;
                }
                // Discover all current owners only AFTER excluding process
                // writers, before obtaining any owner lock. Include ciphertext
                // cleanup owners even when they never had a process link.
                $plan = $pending['plan'];
                $linked = DB::table('mida_message_proposals')->where('proposal_id', $id)->pluck('mida_message_id')
                    ->merge($this->gate()->table('mida_message_proposals')->where('proposal_id', $id)->pluck('mida_message_id'))->all();
                $plan['message_ids'] = array_values(array_unique(array_merge($plan['message_ids'] ?? [], array_map('intval', $linked))));
                $plan['argument_message_ids'] = array_values(array_unique(array_merge($plan['argument_message_ids'] ?? [],
                    app(MidaToolEvidence::class)->argumentMessageIdsForHashes($plan['argument_receipts'] ?? []))));
                $this->locked(function () use ($id, $token, $plan, &$finished): void {
                    $latest = json_decode($this->lifecycle($id)?->pending_erasure ?? 'null', true);
                    if (($latest['kind'] ?? null) !== 'consent_withdrawal' || (int) ($latest['token'] ?? 0) !== $token) {
                        return;
                    }
                    DB::transaction(fn () => RgpdConsentWithdrawalService::applyMidaPurgePlan($id, $plan, true));
                    $clear = fn () => $this->clearWithdrawalPlan($id, $token);
                    if (DB::connection()->transactionLevel() > 0) {
                        DB::connection()->afterCommit($clear);
                    } else {
                        $clear();
                    }
                    $finished = true;
                }, [], $this->planOwnerIds($plan), array_map('intval', $plan['lead_ids'] ?? []));
            }, [$id]);

            return $finished;
        } catch (\Throwable $exception) {
            Log::warning('Mida withdrawal cleanup pending', ['proposal_id' => $id, 'exception' => get_class($exception)]);

            return false;
        }
    }

    private function clearWithdrawalPlan(int $id, int $token): void
    {
        try {
            // Called only after the content transaction really committed. A
            // newer marker cannot be erased by an older deferred callback.
            $this->gate()->table('mida_process_lifecycles')->where('proposal_id', $id)->where('version', $token)
                ->where('pending_erasure->kind', 'consent_withdrawal')->where('pending_erasure->token', $token)
                ->update(['pending_erasure' => null, 'version' => $token + 1, 'revoked' => true, 'updated_at' => now()]);
        } catch (\Throwable $exception) {
            Log::warning('Mida withdrawal cleanup pending', ['proposal_id' => $id, 'exception' => get_class($exception)]);
        }
    }

    private function withdrawalEpoch(?\Illuminate\Support\Collection &$plans = null): string
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            return '';
        }
        // Versions only increase, including marker removal. Count also covers
        // the first publication for a process without a previous lifecycle.
        $rows = $this->gate()->table('mida_process_lifecycles')
            ->selectRaw('COUNT(*) AS row_count, COALESCE(SUM(version), 0) AS versions, NULL AS proposal_id, NULL AS mida_plan')
            ->unionAll($this->gate()->table('rgpd_withdrawal_erasures')
                ->selectRaw('NULL AS row_count, NULL AS versions, proposal_id, mida_plan'))->get();
        $epoch = $rows->first(fn ($row) => $row->proposal_id === null);
        $plans = DB::table('rgpd_withdrawal_erasures')->pluck('mida_plan', 'proposal_id')
            ->union($rows->whereNotNull('proposal_id')->pluck('mida_plan', 'proposal_id'))
            ->map(fn ($plan) => json_decode($plan, true, 512, JSON_THROW_ON_ERROR));

        return $epoch->row_count.':'.$epoch->versions.':'.hash('sha256', $plans->sortKeys()->toJson());
    }

    /** Suspend access durably, without destroying bytes before the delete outcome. */
    public function beginErasure(#[SensitiveParameter] Proposal $proposal, ?array $plan = null, bool $transactionCallbacks = true, bool $eraseMemoriesOnChange = false): int
    {
        $id = (int) $proposal->id;
        $plan ??= RgpdConsentWithdrawalService::midaPurgePlan($proposal);
        $token = $this->locked(function () use ($id, $plan, $eraseMemoriesOnChange): int {
            $linked = DB::table('mida_message_proposals')->where('proposal_id', $id)->pluck('mida_message_id')
                ->merge($this->gate()->table('mida_message_proposals')->where('proposal_id', $id)->pluck('mida_message_id'))->unique()->all();
            $plan['message_ids'] = array_values(array_unique(array_merge($plan['message_ids'], array_map('intval', $linked))));
            $planUserIds = $this->planOwnerIds($plan);

            return $this->locked(function () use ($id, $plan, $eraseMemoriesOnChange): int {
                $signature = $this->sourceSignature($id);
                $row = $this->lifecycle($id);
                if ($row?->pending_erasure) {
                    throw new \RuntimeException('Mida lifecycle operation pending.');
                }
                $lease = $this->gate()->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$this->erasureLock($id)]);
                if ((int) ($lease->acquired ?? 0) !== 1) {
                    throw new \RuntimeException('Mida lifecycle lock unavailable.');
                }
                try {
                    $version = $this->gate()->transaction(function () use ($id, $signature, $plan, $eraseMemoriesOnChange): int {
                        $this->gate()->table('mida_process_lifecycles')->insertOrIgnore([
                            'proposal_id' => $id, 'version' => 1, 'revoked' => false, 'created_at' => now(), 'updated_at' => now(),
                        ]);
                        $row = $this->gate()->table('mida_process_lifecycles')->where('proposal_id', $id)->lockForUpdate()->first();
                        if ($row->pending_erasure) {
                            throw new \RuntimeException('Mida lifecycle operation pending.');
                        }
                        $version = (int) $row->version + 1;
                        $this->gate()->table('mida_process_lifecycles')->where('proposal_id', $id)->update([
                            'version' => $version, 'revoked' => true,
                            'pending_erasure' => json_encode(['token' => $version, 'previous_version' => ! $row->revoked ? (int) $row->version : null, 'signature' => $signature, 'source_holder_ids' => $this->sourceHolderIds($id), 'plan' => $plan, 'erase_memories_on_change' => $eraseMemoriesOnChange], JSON_THROW_ON_ERROR),
                            'updated_at' => now(),
                        ]);

                        return $version;
                    });
                } catch (\Throwable $exception) {
                    $this->releaseErasure($id);
                    throw $exception;
                }

                return $version;
            }, [], $planUserIds);
        }, [$id]);
        $this->erasureLeases[$id] = $token;
        $connection = DB::connection();
        $level = $connection->transactionLevel();
        if ($transactionCallbacks && $level > 0) {
            $this->erasureCallbacks($id, $token, $connection, $level);
        }

        return $token;
    }

    /** Retryable after a crash: discovery IDs survive independently of the source. */
    public function finishErasure(int $id, int $token): void
    {
        if ((json_decode($this->lifecycle($id)?->pending_erasure ?? 'null', true)['kind'] ?? null) === 'consent_withdrawal') {
            $this->releaseErasure($id, $token);

            return;
        }
        if (DB::table('proposals')->where('id', $id)->exists()) {
            $this->rollbackErasure($id, $token);

            return;
        }
        try {
            $this->locked(function () use ($id, $token): void {
                $row = $this->lifecycle($id);
                $pending = json_decode($row?->pending_erasure ?? 'null', true);
                if (($pending['kind'] ?? null) === 'consent_withdrawal' || ($pending['token'] ?? null) !== $token) {
                    return;
                }
                $this->requireErasureLease($id);
                RgpdConsentWithdrawalService::applyMidaPurgePlan($id, $pending['plan'], true);
                $this->gate()->table('mida_process_lifecycles')->where('proposal_id', $id)->where('version', $token)
                    ->update(['pending_erasure' => null, 'version' => $token + 1, 'updated_at' => now(),
                        'revoked_receipts' => $this->erasedReceiptHashes($row, $pending['plan'])]);
            }, [$id], $this->pendingOwnerIds($id), $this->pendingLeadIds($id));
        } finally {
            $this->releaseErasure($id, $token);
        }
    }

    /** Never restore an old token, purged bytes, or a newer withdrawal's fence. */
    public function rollbackErasure(int $id, int $token): void
    {
        try {
            $this->locked(function () use ($id, $token): void {
                $row = $this->lifecycle($id);
                $pending = json_decode($row?->pending_erasure ?? 'null', true);
                if (($pending['kind'] ?? null) === 'consent_withdrawal' || ($pending['token'] ?? null) !== $token || (int) $row->version !== $token) {
                    return;
                }
                $this->requireErasureLease($id);
                $proposal = DB::table('proposals')->where('id', $id)->first();
                $allowed = $proposal && $proposal->stage !== 'Recusado RGPD';
                $unchanged = $allowed && hash_equals((string) $pending['signature'], (string) $this->sourceSignature($id));
                if (! $unchanged) {
                    // MyISAM may have deleted a holder even though the transaction rolled back.
                    // Older plans cannot prove that the source holders survived.
                    $missingHolders = ! isset($pending['source_holder_ids'])
                        || array_diff($pending['source_holder_ids'], $this->sourceHolderIds($id)) !== [];
                    RgpdConsentWithdrawalService::applyMidaPurgePlan($id, $pending['plan'], true,
                        ! $allowed || ($pending['erase_memories_on_change'] ?? false) || $missingHolders);
                } elseif ($pending['previous_version'] !== null) {
                    DB::table('mida_message_fragments')->where('proposal_id', $id)->where('state', 'active')
                        ->where('lifecycle_version', $pending['previous_version'])->update(['lifecycle_version' => $token + 1]);
                    $messageIds = array_map('intval', $pending['plan']['message_ids'] ?? []);
                    foreach (DB::table('mida_messages')->whereIn('id', $messageIds)->where('content_format', 'fragments')->get(['id', 'tool_calls']) as $message) {
                        $metadata = is_string($message->tool_calls) ? (json_decode($message->tool_calls, true) ?: []) : (array) $message->tool_calls;
                        $changed = false;
                        foreach (array_keys((array) ($metadata['fragment_sources'] ?? [])) as $position) {
                            $source = $metadata['fragment_sources'][$position];
                            if ((int) (($source['process_versions'][$id] ?? 0)) === (int) $pending['previous_version']
                                && DB::table('mida_message_fragments')->where('message_id', $message->id)->where('position', (int) $position)->where('state', 'active')->exists()) {
                                $metadata['fragment_sources'][$position]['process_versions'][$id] = $token + 1;
                                $changed = true;
                            }
                        }
                        if ($changed) {
                            DB::table('mida_messages')->where('id', $message->id)->update(['tool_calls' => json_encode($metadata, JSON_THROW_ON_ERROR)]);
                        }
                    }
                }
                $this->gate()->table('mida_process_lifecycles')->where('proposal_id', $id)->where('version', $token)->update([
                    'version' => $token + 1, 'revoked' => ! $allowed || $pending['previous_version'] === null,
                    'pending_erasure' => null, 'updated_at' => now(),
                    'revoked_receipts' => $unchanged ? ($row->revoked_receipts ?? null) : $this->erasedReceiptHashes($row, $pending['plan']),
                ]);
            }, [$id], $this->pendingOwnerIds($id), $this->pendingLeadIds($id));
        } finally {
            $this->releaseErasure($id, $token);
        }
    }

    /** Physical erasure must remain final for late turns after hard-delete too. */
    private function erasedReceiptHashes(object $lifecycle, array $plan): string
    {
        $hashes = array_values(array_unique(array_merge(
            json_decode($lifecycle->revoked_receipts ?? '[]', true, flags: JSON_THROW_ON_ERROR),
            $plan['argument_receipts'] ?? [],
        )));
        sort($hashes, SORT_STRING);

        return json_encode($hashes, JSON_THROW_ON_ERROR);
    }

    /** Explicit reconciliation refuses to steal an active operation's lease. */
    public function reconcileErasure(int $id): void
    {
        if ((json_decode($this->lifecycle($id)?->pending_erasure ?? 'null', true)['kind'] ?? null) === 'consent_withdrawal') {
            $this->retryWithdrawalPurge($id);

            return;
        }
        $lease = $this->gate()->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$this->erasureLock($id)]);
        if ((int) ($lease->acquired ?? 0) !== 1) {
            throw new \RuntimeException('Mida lifecycle operation pending.');
        }
        try {
            $row = $this->lifecycle($id);
            $pending = json_decode($row?->pending_erasure ?? 'null', true);
            if ($pending) {
                $this->finishErasure($id, (int) $pending['token']);
            }
        } finally {
            $this->releaseErasure($id);
        }
    }

    public function invalidateProcess(#[SensitiveParameter] Proposal $proposal, #[SensitiveParameter] callable $mutation, #[SensitiveParameter] ?\App\Models\AccountHolder $holder = null): mixed
    {
        $id = (int) $proposal->id;
        $plan = RgpdConsentWithdrawalService::midaPurgePlan($proposal, $holder);
        $token = $this->beginErasure($proposal, $plan, false, true);
        $deferred = false;
        try {
            $result = $mutation();
            $connection = DB::connection();
            if ($connection->transactionLevel() > 0) {
                // An enclosing transaction still owns the final outcome.
                $deferred = true;
                $this->erasureCallbacks($id, $token, $connection, $connection->transactionLevel());
            }

            return $result;
        } finally {
            // A changed source is purged; an unchanged rollback preserves existing bytes.
            if (! $deferred) {
                $this->rollbackErasure($id, $token);
            }
        }
    }

    private function erasureCallbacks(int $id, int $token, Connection $connection, int $level): void
    {
        $key = $id.':'.$token;
        $this->erasureTransactions[$key] = compact('connection', 'level', 'id', 'token');
        $connection->afterCommit(function () use ($key, $id, $token): void {
            unset($this->erasureTransactions[$key]);
            $this->finishErasure($id, $token);
        });
    }

    public function transactionRolledBack(TransactionRolledBack $event): void
    {
        foreach ($this->erasureTransactions as $key => $pending) {
            if ($event->connection === $pending['connection'] && $event->connection->transactionLevel() < $pending['level']) {
                unset($this->erasureTransactions[$key]);
                $this->rollbackErasure($pending['id'], $pending['token']);
            }
        }
    }

    private function sourceHolderIds(int $id): array
    {
        return DB::table('account_holders')->whereIn('funding_proposal_id',
            DB::table('funding_proposals')->where('proposal_id', $id)->select('id'))
            ->orderBy('id')->pluck('id')->map(fn ($holderId) => (int) $holderId)->all();
    }

    private function sourceSignature(int $id): ?string
    {
        $proposal = DB::table('proposals')->where('id', $id)->first();
        if (! $proposal) {
            return null;
        }
        $details = DB::table('funding_proposals')->where('proposal_id', $id)->get()->all();
        $holders = DB::table('account_holders')->whereIn('funding_proposal_id', array_column($details, 'id'))->orderBy('id')->get()->all();
        $consents = DB::table('proposal_rgpd_consents')->where('proposal_id', $id)->orderBy('id')->get()->all();

        return hash('sha256', json_encode([$proposal, $details, $holders, $consents], JSON_THROW_ON_ERROR));
    }

    private function erasureLock(int $id): string
    {
        return 'mida-erasure:'.substr(hash('sha256', $this->gate()->getDatabaseName()), 0, 16).':'.$id;
    }

    private function requireErasureLease(int $id): void
    {
        $lease = $this->gate()->selectOne('SELECT IS_USED_LOCK(?) AS owner, CONNECTION_ID() AS current_id', [$this->erasureLock($id)]);
        if ((int) ($lease->owner ?? 0) !== (int) $lease->current_id) {
            throw new \RuntimeException('Mida lifecycle operation pending.');
        }
    }

    private function releaseErasure(int $id, ?int $token = null): void
    {
        if ($token !== null && ($this->erasureLeases[$id] ?? null) !== $token) {
            return;
        }
        unset($this->erasureLeases[$id]);
        $this->gate()->select('SELECT RELEASE_LOCK(?)', [$this->erasureLock($id)]);
    }

    public function synchronized(callable $callback, array $processIds = []): mixed
    {
        return $this->locked($callback, $processIds);
    }

    public function lifecycleConnection(): Connection
    {
        return $this->gate();
    }

    public function snapshot(array $processIds, #[SensitiveParameter] User $user): array
    {
        return $this->locked(function () use ($processIds, $user): array {
            $result = [];
            foreach (array_unique(array_map('intval', $processIds)) as $processId) {
                if ($processId < 1 || ! $this->accessible($processId, $user)) {
                    continue;
                }
                $row = $this->lifecycle($processId);
                if ($row && $row->revoked) {
                    continue;
                }
                if (! $row) {
                    $this->gate()->table('mida_process_lifecycles')->insertOrIgnore(['proposal_id' => $processId, 'version' => 1, 'revoked' => false, 'created_at' => now(), 'updated_at' => now()]);
                    $current = $this->lifecycle($processId);
                    if ($current && ! $current->revoked) {
                        $result[$processId] = (int) $current->version;
                    }
                } else {
                    $result[$processId] = (int) $row->version;
                }
            }

            return $result;
        }, $processIds, [(int) $user->id]);
    }

    public function write(#[SensitiveParameter] MidaMessage $message, #[SensitiveParameter] array $fragments, #[SensitiveParameter] User $user, array $snapshots): int
    {
        $lockProcessIds = array_map('intval', array_keys($snapshots));
        $receiptEvidence = app(MidaToolEvidence::class);
        foreach ($fragments as $lockFragment) {
            $lockProcessIds[] = (int) ($lockFragment['proposal_id'] ?? 0);
            $lockProcessIds = array_merge($lockProcessIds, array_map('intval', $lockFragment['proposal_ids'] ?? []),
                $receiptEvidence->processIds((array) ($lockFragment['tool_evidence'] ?? [])));
        }
        // Validating a preview receipt replays it, and the replay takes its
        // process lock: acquire those before the owner lock (documented order).
        $lockProcessIds = array_merge($lockProcessIds, $receiptEvidence->metadataProcessIds((array) ($message->tool_calls ?? [])));

        // Replacing B in a shared A+B message also removes A's old links.
        $lockProcessIds = array_merge($lockProcessIds, DB::table('mida_message_proposals')->where('mida_message_id', $message->id)->pluck('proposal_id')->map(fn ($id) => (int) $id)->all(),
            $this->gate()->table('mida_message_proposals')->where('mida_message_id', $message->id)->pluck('proposal_id')->map(fn ($id) => (int) $id)->all());

        return $this->locked(function () use ($message, $fragments, $user, $snapshots, $lockProcessIds): int {
            if (! $this->messageIsWritable($message, $user)) {
                return 0;
            }
            $writeEpoch = $this->withdrawalEpoch();
            $evidence = app(MidaToolEvidence::class);
            $currentSources = DB::table('mida_message_proposals')->where('mida_message_id', $message->id)->lockForUpdate()->pluck('proposal_id')->map(fn ($id) => (int) $id)->all();
            if (array_diff($currentSources, $lockProcessIds) !== []) {
                throw new \RuntimeException('Mida lifecycle operation pending.');
            }
            // A retry replaces the whole partition set, including obsolete positions.
            // Delete content before discovery links; publish new links before bytes.
            $message->forceFill(['content' => null, 'content_format' => 'fragments'])->saveQuietly();
            DB::table('mida_email_fragment_sources')->whereIn('fragment_id', DB::table('mida_message_fragments')->where('message_id', $message->getKey())->select('id'))->delete();
            DB::table('mida_message_fragments')->where('message_id', $message->getKey())->delete();
            DB::table('mida_message_proposals')->where('mida_message_id', $message->getKey())->delete();
            $accepted = 0;
            $position = 0;
            $fragmentSources = [];
            $plannedPosition = 0;
            foreach ($fragments as $planned) {
                if ((string) ($planned['content'] ?? '') === '') {
                    continue;
                }
                if (! $evidence->valid($planned['tool_evidence'] ?? [], $user->fresh(['roles']) ?? $user)) {
                    $plannedPosition++;

                    continue;
                }
                $plannedPrimary = isset($planned['proposal_id']) ? (int) $planned['proposal_id'] : null;
                $plannedIds = array_values(array_unique(array_filter(array_map('intval', $planned['proposal_ids'] ?? []))));
                if ($plannedPrimary && ! in_array($plannedPrimary, $plannedIds, true)) {
                    $plannedIds[] = $plannedPrimary;
                }
                $plannedVersions = [];
                foreach ($plannedIds as $plannedId) {
                    $plannedVersions[$plannedId] = (int) ($snapshots[$plannedId] ?? 0);
                }
                $fragmentSources[(string) $plannedPosition] = [
                    'process_versions' => $plannedVersions,
                    'memory_versions' => array_map('intval', $planned['memory_versions'] ?? []),
                    'tool_evidence' => $planned['tool_evidence'] ?? [],
                ];
                $plannedPosition++;
            }
            $metadata = (array) ($message->tool_calls ?? []);
            $metadata['tool_evidence'] = array_values(array_filter($metadata['tool_evidence'] ?? [], fn ($receipt) => $evidence->valid([$receipt], $user)));
            $metadata['tool_lead_ids'] = $evidence->leadIds($metadata['tool_evidence']);
            $metadata['tool_real_estate_ids'] = $evidence->realEstateIds($metadata['tool_evidence']);
            $metadata['source_role'] = MidaProvenance::roleFingerprint($user);
            $metadata['fragment_sources'] = $fragmentSources;
            $metadata['fragment_memory_ids'] = collect($fragmentSources)->flatMap(fn ($source) => array_map('intval', array_keys($source['memory_versions'])))->unique()->values()->all();
            $message->forceFill(['tool_calls' => $metadata])->saveQuietly();
            $fragmentSources = [];
            foreach ($fragments as $fragment) {
                $proposalId = isset($fragment['proposal_id']) ? (int) $fragment['proposal_id'] : null;
                $proposalIds = array_values(array_unique(array_filter(array_map('intval', $fragment['proposal_ids'] ?? []))));
                if ($proposalId && ! in_array($proposalId, $proposalIds, true)) {
                    $proposalIds[] = $proposalId;
                }
                $content = (string) ($fragment['content'] ?? '');
                if ($content === '') {
                    continue;
                }
                $emailDependencies = $fragment['email_dependencies'] ?? null;
                if ($emailDependencies !== null && (! app(MidaEmailContext::class)->canRead($user, (int) $proposalId)
                    || ! app(MidaEmailContext::class)->valid($user, $emailDependencies))) {
                    $position++;

                    continue;
                }
                $version = $proposalId ? ($snapshots[$proposalId] ?? null) : null;
                if ($proposalId && (! $version || ! $this->accessible($proposalId, $user) || ! $this->valid($proposalId, (int) $version))) {
                    $position++;

                    continue;
                }
                $invalidUnion = false;
                foreach ($proposalIds as $unionId) {
                    $unionVersion = $snapshots[$unionId] ?? null;
                    if (! $unionVersion || ! $this->accessible($unionId, $user) || ! $this->valid($unionId, (int) $unionVersion)) {
                        $invalidUnion = true;
                        break;
                    }
                }
                if ($invalidUnion) {
                    $position++;

                    continue;
                }
                if (! $this->memoriesValid(array_map('intval', $fragment['memory_versions'] ?? []), $user)) {
                    $position++;

                    continue;
                }
                if (! app(MidaToolEvidence::class)->valid($fragment['tool_evidence'] ?? [], $user->fresh(['roles']) ?? $user)) {
                    $position++;

                    continue;
                }
                if (! $this->messageIsWritable($message, $user)) {
                    break;
                }
                foreach ($proposalIds as $linkedProposalId) {
                    DB::table('mida_message_proposals')->insertOrIgnore(['mida_message_id' => $message->getKey(), 'proposal_id' => $linkedProposalId]);
                }
                $fragmentId = DB::table('mida_message_fragments')->insertGetId([
                    'message_id' => $message->getKey(), 'position' => $position++, 'proposal_id' => $proposalId,
                    'content' => $content, 'state' => 'active', 'lifecycle_version' => $version,
                    'email_dependencies' => $emailDependencies === null ? null : json_encode($emailDependencies, JSON_THROW_ON_ERROR),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $fragmentProcessVersions = [];
                foreach ($proposalIds as $linkedProposalId) {
                    $fragmentProcessVersions[$linkedProposalId] = (int) ($snapshots[$linkedProposalId] ?? 0);
                }
                $fragmentSources[(string) ($position - 1)] = [
                    'process_versions' => $fragmentProcessVersions,
                    'memory_versions' => array_map('intval', $fragment['memory_versions'] ?? []),
                    'tool_evidence' => $fragment['tool_evidence'] ?? [],
                ] + (isset($fragment['kind']) ? ['kind' => $fragment['kind']] : []);
                foreach ($emailDependencies ?? [] as $source) {
                    DB::table('mida_email_fragment_sources')->insertOrIgnore(['fragment_id' => $fragmentId, 'source_type' => $source['source_type'], 'source_id' => $source['source_id']]);
                }
                $accepted++;
            }
            $validatedEpoch = $this->withdrawalEpoch();
            $changed = $writeEpoch !== $validatedEpoch;
            $fresh = $user->fresh(['roles']) ?? $user;
            $metadata = (array) ($message->tool_calls ?? []);
            $receiptValidity = [];
            $allReceipts = array_merge($metadata['tool_evidence'] ?? [], collect($fragmentSources)->pluck('tool_evidence')->flatten()->all());
            foreach (array_unique($allReceipts) as $receipt) {
                $receiptValidity[$receipt] = $evidence->valid([$receipt], $fresh);
            }
            $invalidPositions = [];
            foreach ($fragmentSources as $key => $source) {
                if (collect($source['tool_evidence'])->contains(fn ($receipt) => ! ($receiptValidity[$receipt] ?? false))
                    || ($changed && (! $this->processVersionsCurrent($source['process_versions']) || ! $this->memoriesValid($source['memory_versions'], $fresh)))) {
                    $invalidPositions[] = (int) $key;
                    unset($fragmentSources[$key]);
                }
            }
            if ($invalidPositions !== []) {
                DB::table('mida_message_fragments')->where('message_id', $message->id)->whereIn('position', $invalidPositions)
                    ->update(['content' => null, 'state' => 'purged', 'updated_at' => now()]);
            }
            // Planned metadata is crash discovery, never permission to retain
            // ciphertext from rejected partitions (including accepted == 0).
            $metadata['fragment_sources'] = $fragmentSources;
            $metadata['fragment_memory_ids'] = collect($fragmentSources)->flatMap(fn ($source) => array_map('intval', array_keys($source['memory_versions'])))->unique()->values()->all();
            $metadata['tool_evidence'] = array_values(array_filter($metadata['tool_evidence'] ?? [], fn ($receipt) => $receiptValidity[$receipt] ?? false));
            $metadata['tool_lead_ids'] = $evidence->leadIds($metadata['tool_evidence']);
            $metadata['tool_real_estate_ids'] = $evidence->realEstateIds($metadata['tool_evidence']);
            $message->forceFill(['tool_calls' => $metadata])->saveQuietly();
            if ($validatedEpoch !== $this->withdrawalEpoch()) {
                DB::table('mida_message_fragments')->where('message_id', $message->id)->update(['content' => null, 'state' => 'purged', 'updated_at' => now()]);
                $metadata['fragment_sources'] = [];
                $metadata['fragment_memory_ids'] = [];
                $metadata['tool_evidence'] = [];
                $metadata['tool_lead_ids'] = [];
                $metadata['tool_real_estate_ids'] = [];
                $message->forceFill(['tool_calls' => $metadata])->saveQuietly();

                return 0;
            }

            return count($fragmentSources);
        }, array_values(array_unique(array_filter($lockProcessIds))), [(int) $user->id]);
    }

    public function purge(int $processId, bool $deleteLinks = true, bool $keepErasure = false, array $legacyPlan = []): void
    {
        $this->locked(function () use ($processId, $deleteLinks, $keepErasure, $legacyPlan): void {
            // Discovery follows process acquisition: no A writer can publish a new
            // link between discovery and revocation. The autocommit gate sees
            // committed rows beyond an enclosing REPEATABLE READ snapshot;
            // the main connection also sees its own uncommitted/MyISAM rows.
            // Do not acquire database row locks before owner advisory locks.
            $affectedMessageIds = DB::table('mida_message_proposals')->where('proposal_id', $processId)->pluck('mida_message_id')
                ->merge($this->gate()->table('mida_message_proposals')->where('proposal_id', $processId)->pluck('mida_message_id'))->unique()->map(fn ($id) => (int) $id)->all();
            $affectedUserIds = $this->planOwnerIds(['message_ids' => array_merge($affectedMessageIds, $legacyPlan['message_ids'] ?? []), 'memory_ids' => $legacyPlan['memory_ids'] ?? []]);
            $this->locked(function () use ($processId, $deleteLinks, $keepErasure, $affectedMessageIds, $legacyPlan): void {
                $this->gate()->transaction(function () use ($processId, $keepErasure): void {
                    $this->gate()->table('mida_process_lifecycles')->insertOrIgnore([
                        'proposal_id' => $processId, 'version' => 1, 'revoked' => false, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $row = $this->gate()->table('mida_process_lifecycles')->where('proposal_id', $processId)->lockForUpdate()->first();
                    if (! $keepErasure && $row->pending_erasure && (json_decode($row->pending_erasure, true)['kind'] ?? null) !== 'consent_withdrawal') {
                        throw new \RuntimeException('Mida lifecycle operation pending.');
                    }
                    if ($keepErasure && (! $row->revoked || ! $row->pending_erasure)) {
                        throw new \RuntimeException('Mida lifecycle operation pending.');
                    }
                    // A withdrawal may publish independently of the locks held
                    // here. Never erase its retry plan during ordinary purge.
                    $pending = json_decode($row->pending_erasure ?? 'null', true);
                    if (! $keepErasure && ($pending['kind'] ?? null) !== 'consent_withdrawal') {
                        $this->gate()->table('mida_process_lifecycles')->where('proposal_id', $processId)->update([
                            'version' => (int) $row->version + 1, 'revoked' => true, 'pending_erasure' => null, 'updated_at' => now(),
                        ]);
                    }
                });
                // Fence first. Remove ambiguous legacy bytes before cleanup can
                // remove the memory anchors needed to rediscover them on retry.
                DB::table('mida_messages')->whereIn('id', $legacyPlan['message_ids'] ?? [])->where('content_format', 'legacy')
                    ->update(['content' => 'Removido', 'tool_calls' => null]);
                $legacy = DB::table('mida_messages')->where('content_format', 'legacy')
                    ->whereIn('id', DB::table('mida_message_proposals')->where('proposal_id', $processId)->select('mida_message_id'))->get();
                foreach ($legacy as $message) {
                    $title = trim((string) $message->content);
                    if (str_starts_with($title, '[Contexto:') && str_contains($title, '] ')) {
                        $title = \Illuminate\Support\Str::after($title, '] ');
                    }
                    if ($message->role === 'user') {
                        DB::table('mida_conversations')->where('id', $message->conversation_id)
                            ->where('title', \Illuminate\Support\Str::limit($title, 48))->update(['title' => 'Removido']);
                    }
                }
                // DML current read also catches writers committed after the withdrawal
                // transaction opened its repeatable-read snapshot (InnoDB deployments).
                DB::table('mida_messages as messages')
                    ->join('mida_message_proposals as links', 'links.mida_message_id', '=', 'messages.id')
                    ->where('links.proposal_id', $processId)->where('messages.content_format', 'legacy')
                    ->update(['messages.content' => 'Removido', 'messages.tool_calls' => null]);
                // A freely edited historical title has no separable provenance either.
                DB::table('mida_conversations as conversations')
                    ->join('mida_messages as messages', 'messages.conversation_id', '=', 'conversations.id')
                    ->join('mida_message_proposals as links', 'links.mida_message_id', '=', 'messages.id')
                    ->where('links.proposal_id', $processId)
                    ->whereNotIn('conversations.title', ['Nova conversa', 'New Conversation', 'Consulta de processos', 'Removido'])
                    ->update(['conversations.title' => 'Removido']);
                DB::table('mida_message_fragments')->where('proposal_id', $processId)->update(['content' => null, 'state' => 'purged', 'updated_at' => now()]);
                // Union dependencies are kept in technical metadata because the
                // legacy fragment row has one historical proposal_id column.
                $fragmentMessages = DB::table('mida_messages')->whereIn('id', $affectedMessageIds)->where('content_format', 'fragments')->lockForUpdate()->get(['id', 'tool_calls']);
                foreach ($fragmentMessages as $fragmentMessage) {
                    $meta = is_string($fragmentMessage->tool_calls) ? json_decode($fragmentMessage->tool_calls, true) : (array) $fragmentMessage->tool_calls;
                    $evidence = app(MidaToolEvidence::class);
                    $meta['tool_evidence'] = $evidence->withoutProcess($meta['tool_evidence'] ?? [], $processId);
                    $meta['tool_lead_ids'] = $evidence->leadIds($meta['tool_evidence']);
                    // LF-100712 — a impressão da ação de página (HMAC que inclui o
                    // id do processo aberto) sai com a retirada; fica só a marca.
                    if (is_array($meta['action_done'] ?? null)) {
                        unset($meta['action_done']['args_hash']);
                    }
                    $meta['tool_real_estate_ids'] = $evidence->realEstateIds($meta['tool_evidence']);
                    $positions = [];
                    foreach ((array) ($meta['fragment_sources'] ?? []) as $position => $source) {
                        if (array_key_exists((string) $processId, (array) ($source['process_versions'] ?? []))) {
                            $positions[] = (int) $position;
                            $meta['fragment_sources'][$position]['tool_evidence'] = [];
                        } else {
                            $meta['fragment_sources'][$position]['tool_evidence'] = $evidence->withoutProcess($source['tool_evidence'] ?? [], $processId);
                        }
                    }
                    if ($positions !== []) {
                        DB::table('mida_message_fragments')->where('message_id', $fragmentMessage->id)->whereIn('position', $positions)
                            ->update(['content' => null, 'state' => 'purged', 'updated_at' => now()]);
                    }
                    DB::table('mida_messages')->where('id', $fragmentMessage->id)->update(['tool_calls' => json_encode($meta, JSON_THROW_ON_ERROR)]);
                }
                DB::table('mida_email_fragment_sources')->whereIn('fragment_id', DB::table('mida_message_fragments')->where('proposal_id', $processId)->select('id'))->delete();
                if ($deleteLinks) {
                    DB::table('mida_message_proposals')->where('proposal_id', $processId)->delete();
                }
                // Pending and consumed write confirmations of this process: only
                // hashes and ids, but nothing may be confirmed after a withdrawal.
                app(MidaWriteGate::class)->purgeProcess($processId);
            }, [], array_values(array_unique($affectedUserIds)));
        }, [$processId]);
    }

    /**
     * Run a confirmed write under its process locks, taken before any row lock
     * (the documented order), so it never cross-waits with a withdrawal purge.
     */
    public function withProcessLocks(array $processIds, callable $callback): mixed
    {
        return $this->locked($callback, $processIds);
    }

    /**
     * Process locks, then lead locks (the documented order: process < lead <
     * user). Lead-only write actions (lead notes, status, claim, convert) and
     * a lead withdrawal's purge serialise on the lead key.
     */
    public function withWriteLocks(array $processIds, array $leadIds, callable $callback): mixed
    {
        return $this->locked($callback, $processIds, [], $leadIds);
    }

    public function current(int $processId, int $version, #[SensitiveParameter] User $user): bool
    {
        return $this->locked(fn () => $this->valid($processId, $version) && $this->accessible($processId, $user), [$processId], [(int) $user->id]);
    }

    public function deleteConversation(#[SensitiveParameter] \App\Models\MidaConversation $conversation, bool $purgeOwnerQuarantine = true): void
    {
        // Hold the same writer lock through explicit cleanup and transaction commit.
        $owner = (int) DB::table('mida_conversations')->where('id', $conversation->id)->value('user_id');
        $this->locked(function () use ($conversation, $purgeOwnerQuarantine): void {
            $previous = $conversation->purgeOwnerQuarantine;
            try {
                $conversation->purgeOwnerQuarantine = $purgeOwnerQuarantine;
                DB::transaction(fn () => $conversation->delete());
            } finally {
                $conversation->purgeOwnerQuarantine = $previous;
            }
        }, [], [$owner]);
    }

    public function purgeQuarantinedMemories(int $owner): void
    {
        $this->locked(function () use ($owner): void {
            $ids = DB::table('mida_memories')->where('user_id', $owner)->pluck('id')->map(fn ($id) => (int) $id)->all();
            // Lifecycle registration commits independently. A content transaction
            // must not misclassify a newly validated preference as legacy.
            $proven = $this->gate()->table('mida_memory_lifecycles')->whereIn('memory_id', $ids)->pluck('memory_id')->map(fn ($id) => (int) $id)->all();
            $quarantined = array_values(array_diff($ids, $proven));
            $this->mutateMemories($quarantined, fn () => DB::table('mida_memories')->where('user_id', $owner)->whereIn('id', $quarantined)->delete());
        }, [], [$owner]);
    }

    /** Snapshot the actual recalled rows, never store their private values as metadata. */
    public function memorySnapshot(#[SensitiveParameter] array $memories, #[SensitiveParameter] User $user): array
    {
        if ($memories === []) {
            return [];
        }

        return $this->locked(function () use ($memories, $user): array {
            $versions = [];
            $suspended = $memories === [] ? [] : $this->pendingDependencies('memory_ids');
            foreach ($memories as $memory) {
                $id = (int) $memory['id'];
                $current = DB::table('mida_memories')->where('id', $id)->where('user_id', $user->id)->first();
                $row = $this->gate()->table('mida_memory_lifecycles')->where('memory_id', $id)->first();
                if (! $current || ! $row || $current->key !== $memory['key'] || $current->value !== $memory['value'] || $row->revoked
                    || in_array($id, $suspended, true)) {
                    $versions[$id] = 0;

                    continue;
                }
                $versions[$id] = (int) $row->version;
            }

            return $versions;
        }, [], [(int) $user->id]);
    }

    private function memoriesValid(array $versions, #[SensitiveParameter] User $user): bool
    {
        $suspended = $versions === [] ? [] : $this->pendingDependencies('memory_ids');
        foreach ($versions as $id => $version) {
            $row = $this->gate()->table('mida_memory_lifecycles')->where('memory_id', $id)->first();
            if (in_array((int) $id, $suspended, true) || ! $version || ! $row || $row->revoked || (int) $row->version !== (int) $version
                || ! DB::table('mida_memories')->where('id', $id)->where('user_id', $user->id)->exists()) {
                return false;
            }
        }

        return true;
    }

    /** Only a validated preference write may establish a new memory source. */
    public function registerMemory(#[SensitiveParameter] \App\Models\MidaMemory $memory, #[SensitiveParameter] User $user): void
    {
        $this->locked(function () use ($memory, $user): void {
            $current = DB::table('mida_memories')->where('id', $memory->id)->where('user_id', $user->id)->first();
            if (! $current || app(MidaMemoryService::class)->reject($current->key, $current->value) !== null
                || in_array((int) $memory->id, $this->pendingDependencies('memory_ids'), true)) {
                throw new \RuntimeException('O contexto da Mida deixou de estar disponível.');
            }
            $this->gate()->table('mida_memory_lifecycles')->insertOrIgnore([
                'memory_id' => $memory->id, 'version' => 1, 'revoked' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }, [], [(int) $user->id]);
    }

    /** Memory tool writes must not execute from a prompt whose source was revoked. */
    public function memoryTool(array $versions, #[SensitiveParameter] User $user, #[SensitiveParameter] callable $callback, array $processVersions = []): mixed
    {
        return $this->locked(function () use ($versions, $user, $callback, $processVersions) {
            if (! $this->memoriesValid($versions, $user)) {
                throw new \RuntimeException('O contexto da Mida deixou de estar disponível.');
            }
            foreach ($processVersions as $id => $version) {
                if (! $version || ! $this->valid((int) $id, (int) $version) || ! $this->accessible((int) $id, $user)) {
                    throw new \RuntimeException('O contexto da Mida deixou de estar disponível.');
                }
            }

            return $callback();
        }, array_keys($processVersions), [(int) $user->id]);
    }

    /** Revoke before mutation: the gate commits independently of legacy/MyISAM content. */
    public function mutateMemories(array $ids, #[SensitiveParameter] callable $mutation, bool $revoked = true): mixed
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return $mutation();
        }
        $ownerIds = DB::table('mida_memories')->whereIn('id', array_map('intval', $ids))->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $dependsOnMemory = function ($query) use ($ids) {
            foreach (array_unique($ids) as $id) {
                $query->orWhereJsonContains('mida_messages.tool_calls->memory_ids', (int) $id)
                    ->orWhereJsonContains('mida_messages.tool_calls->fragment_memory_ids', (int) $id);
            }
        };
        $memoryOwnerRows = DB::table('mida_messages')->join('mida_conversations', 'mida_conversations.id', '=', 'mida_messages.conversation_id')->where($dependsOnMemory)->get(['mida_conversations.user_id']);
        $memoryOwnerRows = $memoryOwnerRows->merge($this->gate()->table('mida_messages')->join('mida_conversations', 'mida_conversations.id', '=', 'mida_messages.conversation_id')->where($dependsOnMemory)->get(['mida_conversations.user_id']));
        $ownerIds = array_merge($ownerIds, $this->gate()->table('mida_memories')->whereIn('id', $ids)->pluck('user_id')->map(fn ($id) => (int) $id)->all());
        foreach ($memoryOwnerRows as $memoryOwnerRow) {
            $ownerIds[] = (int) $memoryOwnerRow->user_id;
        }

        return $this->locked(function () use ($ids, $mutation, $revoked, $dependsOnMemory) {
            foreach (array_unique($ids) as $id) {
                $row = $this->gate()->table('mida_memory_lifecycles')->where('memory_id', $id)->first();
                $this->gate()->table('mida_memory_lifecycles')->updateOrInsert(['memory_id' => $id], ['version' => $row ? (int) $row->version + 1 : 2, 'revoked' => $revoked, 'created_at' => $row?->created_at ?? now(), 'updated_at' => now()]);
                // Only an explicit memory_ids link is a purge dependency. Legacy rows
                // without provenance are independent history and must survive ordinary
                // remember/forget/eviction operations (withdrawal has its own process
                // provenance path).
                $depends = fn ($query) => $query->whereJsonContains('messages.tool_calls->memory_ids', (int) $id);
                DB::table('mida_conversations as conversations')->join('mida_messages as messages', 'messages.conversation_id', '=', 'conversations.id')
                    ->where('messages.content_format', 'legacy')->where($depends)
                    ->whereNotIn('conversations.title', ['Nova conversa', 'New Conversation', 'Consulta de processos', 'Removido'])
                    ->update(['conversations.title' => 'Removido']);
                $messages = DB::table('mida_messages as messages')->join('mida_conversations as conversations', 'conversations.id', '=', 'messages.conversation_id')
                    ->where('messages.content_format', 'legacy')->where($depends);
                $messages->update(['messages.content' => 'Removido', 'messages.tool_calls' => null]);
                $fragmentMessages = DB::table('mida_messages')->where('content_format', 'fragments')->where($dependsOnMemory)->lockForUpdate()->get(['id', 'tool_calls']);
                foreach ($fragmentMessages as $fragmentMessage) {
                    $meta = is_string($fragmentMessage->tool_calls) ? json_decode($fragmentMessage->tool_calls, true) : (array) $fragmentMessage->tool_calls;
                    $positions = [];
                    foreach ((array) ($meta['fragment_sources'] ?? []) as $position => $source) {
                        if (array_intersect(array_map('intval', array_keys((array) ($source['memory_versions'] ?? []))), array_map('intval', $ids)) !== []) {
                            $positions[] = (int) $position;
                        }
                    }
                    if ($positions !== []) {
                        DB::table('mida_message_fragments')->where('message_id', $fragmentMessage->id)->whereIn('position', $positions)
                            ->update(['content' => null, 'state' => 'purged', 'updated_at' => now()]);
                        foreach ($positions as $position) {
                            $meta['fragment_sources'][$position]['tool_evidence'] = [];
                        }
                        // Keep recoverable arguments only for independent
                        // fragments that did not use the revoked memory.
                        $retained = collect($meta['fragment_sources'])->flatMap(fn ($source) => $source['tool_evidence'] ?? [])->unique()->values()->all();
                        $meta['tool_evidence'] = array_values(array_intersect($meta['tool_evidence'] ?? [], $retained));
                        $meta['tool_lead_ids'] = app(MidaToolEvidence::class)->leadIds($meta['tool_evidence']);
                        $meta['tool_real_estate_ids'] = app(MidaToolEvidence::class)->realEstateIds($meta['tool_evidence']);
                        DB::table('mida_messages')->where('id', $fragmentMessage->id)->update(['tool_calls' => json_encode($meta, JSON_THROW_ON_ERROR)]);
                    }
                }
            }

            return $mutation();
        }, [], $ownerIds);
    }

    /** Erase lead-derived bytes even when the lead acquired a process later. */
    /**
     * LF-1913 — the real-estate counterpart of purgeLeadEvidence: what Mida
     * read or proposed about these real-estate processes (owner, buyers,
     * offers) leaves the transcripts, and nothing may be confirmed for them.
     * Real-estate processes have no process lifecycle (versions, erasure
     * lease), so this follows the lead contract: receipts that name the
     * process go, the fragments they backed are purged, a message without
     * partition provenance (legacy or one fragment set) is removed whole, and
     * the conversation title goes («Removido»). Only conversation-owner locks
     * are taken, the same order as the lead purge.
     *
     * @return int messages changed
     */
    public function purgeRealEstateEvidence(array $realEstateIds): int
    {
        $realEstateIds = array_values(array_unique(array_filter(array_map('intval', $realEstateIds), static fn (int $id) => $id > 0)));
        if ($realEstateIds === []) {
            return 0;
        }
        app(MidaWriteGate::class)->purgeRealEstate($realEstateIds);
        $messageIds = DB::table('mida_messages')->where(function ($query) use ($realEstateIds): void {
            foreach ($realEstateIds as $id) {
                $query->orWhereJsonContains('tool_calls->tool_real_estate_ids', $id);
            }
        })->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($messageIds === []) {
            return 0;
        }
        $owners = DB::table('mida_messages')->join('mida_conversations', 'mida_conversations.id', '=', 'mida_messages.conversation_id')
            ->whereIn('mida_messages.id', $messageIds)->pluck('mida_conversations.user_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        return $this->locked(function () use ($messageIds, $realEstateIds): int {
            $evidence = app(MidaToolEvidence::class);
            $changed = 0;
            foreach (DB::table('mida_messages')->whereIn('id', $messageIds)->lockForUpdate()->get() as $message) {
                $meta = json_decode((string) $message->tool_calls, true) ?: [];
                $original = (array) ($meta['tool_evidence'] ?? []);
                $kept = $evidence->withoutRealEstate($original, $realEstateIds);
                $sources = (array) ($meta['fragment_sources'] ?? []);
                $named = $kept !== $original;
                foreach ($sources as $source) {
                    $receipts = (array) ($source['tool_evidence'] ?? []);
                    $named = $named || $evidence->withoutRealEstate($receipts, $realEstateIds) !== $receipts;
                }
                if (! $named) {
                    continue;
                }
                $changed++;
                if ($message->content_format !== 'fragments' || $sources === []) {
                    // Indivisible: nothing tells which part came from which source.
                    DB::table('mida_messages')->where('id', $message->id)->update(['content' => 'Removido', 'tool_calls' => null]);
                    DB::table('mida_message_fragments')->where('message_id', $message->id)
                        ->update(['content' => null, 'state' => 'purged', 'updated_at' => now()]);
                } else {
                    $positions = [];
                    foreach ($sources as $position => $source) {
                        $receipts = (array) ($source['tool_evidence'] ?? $original);
                        if ($evidence->withoutRealEstate($receipts, $realEstateIds) !== $receipts) {
                            $positions[] = (int) $position;
                            $meta['fragment_sources'][$position]['tool_evidence'] = [];
                        }
                    }
                    if ($positions !== []) {
                        DB::table('mida_message_fragments')->where('message_id', $message->id)->whereIn('position', $positions)
                            ->update(['content' => null, 'state' => 'purged', 'updated_at' => now()]);
                    }
                    $meta['tool_evidence'] = $kept;
                    $meta['tool_lead_ids'] = $evidence->leadIds($kept);
                    $meta['tool_real_estate_ids'] = $evidence->realEstateIds($kept);
                    DB::table('mida_messages')->where('id', $message->id)->update(['tool_calls' => json_encode($meta, JSON_THROW_ON_ERROR)]);
                }
                DB::table('mida_conversations')->where('id', $message->conversation_id)->update(['title' => 'Removido']);
            }

            return $changed;
        }, [], $owners);
    }

    public function purgeLeadEvidence(array $messageIds, array $leadIds): void
    {
        // Nothing may be confirmed for a withdrawn lead, with or without messages.
        // A withdrawal already holds these lead locks with its process lock;
        // a lead not in its plan is purged under whatever is held rather than
        // breaking the lock order (the purge itself never depends on the lock).
        $purge = fn () => app(MidaWriteGate::class)->purgeLeads($leadIds);
        $this->inLockOrder($leadIds) ? $this->locked($purge, [], [], $leadIds) : $purge();
        if ($messageIds === [] || $leadIds === []) {
            return;
        }
        $owners = DB::table('mida_messages')->join('mida_conversations', 'mida_conversations.id', '=', 'mida_messages.conversation_id')
            ->whereIn('mida_messages.id', $messageIds)->pluck('mida_conversations.user_id')->map(fn ($id) => (int) $id)->all();
        $this->locked(function () use ($messageIds, $leadIds): void {
            $evidence = app(MidaToolEvidence::class);
            foreach (DB::table('mida_messages')->whereIn('id', $messageIds)->get() as $message) {
                $meta = json_decode((string) $message->tool_calls, true) ?: [];
                $original = $meta['tool_evidence'] ?? [];
                $kept = $evidence->withoutLeads($original, $leadIds);
                if ($kept === $original) {
                    continue;
                }
                // LF-100644 — the receipt is the only pointer a retry has: clear
                // the title and the bytes first, drop the receipt last. Each
                // statement commits on its own (MyISAM/legacy tables), so a
                // failure in between leaves the receipt for the reconcile.
                DB::table('mida_conversations')->where('id', $message->conversation_id)->update(['title' => 'Removido']);
                if ($message->content_format !== 'fragments') {
                    DB::table('mida_messages')->where('id', $message->id)->update(['content' => 'Removido', 'tool_calls' => null]);
                } else {
                    $positions = [];
                    foreach ($meta['fragment_sources'] ?? [] as $position => $source) {
                        $receipts = $source['tool_evidence'] ?? $original;
                        if ($evidence->withoutLeads($receipts, $leadIds) !== $receipts) {
                            $positions[] = (int) $position;
                            $meta['fragment_sources'][$position]['tool_evidence'] = [];
                        }
                    }
                    DB::table('mida_message_fragments')->where('message_id', $message->id)->whereIn('position', $positions)
                        ->update(['content' => null, 'state' => 'purged', 'updated_at' => now()]);
                    $meta['tool_evidence'] = $kept;
                    $meta['tool_lead_ids'] = $evidence->leadIds($kept);
                    // LF-100712 (L1) — a impressão da ação (HMAC que pode incluir o
                    // nome e o telefone da lead no prefill) sai com ela; fica só a marca.
                    if (is_array($meta['action_done'] ?? null)) {
                        unset($meta['action_done']['args_hash']);
                    }
                    $meta['tool_real_estate_ids'] = $evidence->realEstateIds($kept);
                    DB::table('mida_messages')->where('id', $message->id)->update(['tool_calls' => json_encode($meta, JSON_THROW_ON_ERROR)]);
                }
            }
        }, [], $owners);
    }

    public function legacyTurn(#[SensitiveParameter] \App\Models\MidaConversation $conversation, #[SensitiveParameter] User $user, #[SensitiveParameter] string $question, #[SensitiveParameter] string $answer, int $tokens, array $versions, array $toolEvidence = [], array $extraMetadata = [], array $assistantMetadata = []): MidaMessage
    {
        return $this->locked(function () use ($conversation, $user, $question, $answer, $tokens, $versions, $toolEvidence, $extraMetadata, $assistantMetadata) {
            $fresh = $user->fresh();
            if (! $fresh || $fresh->hasRole('Inactive') || ! DB::table('mida_conversations')->where('id', $conversation->id)->where('user_id', $user->id)->exists()) {
                throw new \RuntimeException('A conversa já não está disponível.');
            }
            $valid = $this->memoriesValid($versions, $user) && MidaProvenance::roleFingerprint($fresh) === MidaProvenance::roleFingerprint($user);
            $valid = $valid && app(MidaToolEvidence::class)->valid($toolEvidence, $fresh);
            $metadata = ['source_role' => MidaProvenance::roleFingerprint($user), 'tool_evidence' => $toolEvidence,
                'tool_lead_ids' => app(MidaToolEvidence::class)->leadIds($toolEvidence), 'tool_real_estate_ids' => app(MidaToolEvidence::class)->realEstateIds($toolEvidence), 'memory_ids' => $valid ? array_map('intval', array_keys($versions)) : [], 'memory_versions' => $valid ? $versions : []] + $extraMetadata;
            $conversation->messages()->create(['role' => 'user', 'content' => $valid ? $question : 'Removido', 'tool_calls' => $metadata]);
            // LF-100712 — a marca de ação de página só na resposta, nunca na pergunta.
            $message = $conversation->messages()->create(['role' => 'assistant', 'content' => $valid ? $answer : 'Removido', 'tokens_used' => $tokens, 'tool_calls' => $metadata + ($valid ? $assistantMetadata : [])]);
            if (! $valid) {
                $conversation->update(['title' => 'Removido']);
            } else {
                $conversation->touch();
            }

            return $message;
        }, app(MidaToolEvidence::class)->processIds($toolEvidence), [(int) $user->id]);
    }

    /** Called only after generation; validate before inserting any private bytes. */
    public function question(#[SensitiveParameter] \App\Models\MidaConversation $conversation, #[SensitiveParameter] string $text, #[SensitiveParameter] User $user, array $ids, array $snapshots, array $memoryVersions = [], array $emailDependencies = [], array $emailProcesses = [], array $toolEvidence = []): MidaMessage
    {
        return $this->locked(function () use ($conversation, $text, $user, $ids, $snapshots, $memoryVersions, $emailDependencies, $emailProcesses, $toolEvidence): MidaMessage {
            if (! DB::table('mida_conversations')->where('id', $conversation->id)->where('user_id', $user->id)->exists()) {
                throw new \RuntimeException('A conversa já não está disponível.');
            }
            $accepted = [];
            $fresh = $user->fresh(['roles']);
            $redact = ! $this->memoriesValid($memoryVersions, $user) || ! $fresh
                || MidaProvenance::roleFingerprint($fresh) !== MidaProvenance::roleFingerprint($user);
            $redact = $redact || ! $fresh || ! app(MidaToolEvidence::class)->valid($toolEvidence, $fresh);
            $redact = $redact || ($emailDependencies !== [] && ! app(MidaEmailContext::class)->valid($user, $emailDependencies));
            foreach ($emailProcesses as $id) {
                $redact = $redact || ! app(MidaEmailContext::class)->canRead($user, (int) $id);
            }
            foreach (array_unique($ids) as $id) {
                if (! isset($snapshots[$id]) || ! $this->valid($id, $snapshots[$id]) || ! $this->accessible($id, $user)) {
                    $redact = true;
                } else {
                    $accepted[] = $id;
                }
            }
            $question = $conversation->messages()->create(['role' => 'user', 'content' => $redact ? 'Removido' : $text,
                'tool_calls' => ['source_role' => MidaProvenance::roleFingerprint($user), 'tool_evidence' => $toolEvidence,
                    'tool_lead_ids' => app(MidaToolEvidence::class)->leadIds($toolEvidence), 'tool_real_estate_ids' => app(MidaToolEvidence::class)->realEstateIds($toolEvidence), 'memory_ids' => $redact ? [] : array_map('intval', array_keys($memoryVersions)), 'memory_versions' => $redact ? [] : $memoryVersions, 'email_dependencies' => $emailDependencies, 'email_processes' => array_values($emailProcesses)]]);
            foreach ($accepted as $id) {
                DB::table('mida_message_proposals')->insertOrIgnore(['mida_message_id' => $question->id, 'proposal_id' => $id]);
            }

            return $question;
        }, array_merge($ids, app(MidaToolEvidence::class)->processIds($toolEvidence)), [(int) $user->id]);
    }

    public function rendered(int $messageId): string
    {
        return $this->renderMessages([$messageId])[$messageId] ?? '';
    }

    /** Prepare persisted bytes, then revalidate the content accessor at emission. */
    public function emitMessage(#[SensitiveParameter] MidaMessage $message, #[SensitiveParameter] User $user, #[SensitiveParameter] callable $callback): mixed
    {
        $processIds = DB::table('mida_message_proposals')->where('mida_message_id', $message->id)->pluck('proposal_id')->map(fn ($id) => (int) $id)->all();
        foreach ($message->tool_calls['fragment_sources'] ?? [] as $source) {
            $processIds = array_merge($processIds, array_map('intval', array_keys($source['process_versions'] ?? [])));
        }
        // The nested readMessages() below replays receipts under these locks.
        $processIds = array_merge($processIds, $this->receiptLockIds([(int) $message->id]));

        return $this->locked(function () use ($message, $user, $callback) {
            $fresh = MidaMessage::whereKey($message->id)->lockForUpdate()->first();
            $owner = $user->fresh();
            if (! $fresh || ! $owner || $owner->hasRole('Inactive')
                || ! DB::table('mida_conversations')->where('id', $fresh->conversation_id)->where('user_id', $user->id)->exists()) {
                throw new \RuntimeException('A conversa já não está disponível.');
            }

            // The emitter is a side effect, unlike JSON/prompt materialization.
            // Do not run it inside the batch cache: a withdrawal can publish
            // without this advisory lock. Outside readMessages, the content
            // accessor reloads the gate immediately before handing out bytes.
            $this->readMessages(new \Illuminate\Database\Eloquent\Collection([$fresh]), fn () => $fresh, $user);

            return $callback($fresh);
        }, $processIds, [(int) $user->id]);
    }

    /**
     * Run a short private emission step only while its conversation owner and
     * every captured source version are still valid. The callback must not call
     * Azure; callers pass provider work outside this fence and revalidate here.
     */
    public function emitValidated(
        \App\Models\MidaConversation $conversation,
        #[SensitiveParameter] User $user,
        array $processVersions,
        array $memoryVersions,
        #[SensitiveParameter] callable $callback,
    ): mixed {
        return $this->locked(function () use ($conversation, $user, $processVersions, $memoryVersions, $callback): mixed {
            if (! DB::table('mida_conversations')->where('id', $conversation->id)->where('user_id', $user->id)->exists()) {
                throw new \RuntimeException('A conversa já não está disponível.');
            }
            // The source-free SQLite eval harness has no persisted users or
            // lifecycle schema. Private contexts still require a real owner.
            if (DB::connection()->getDriverName() !== 'mysql' && $processVersions === [] && $memoryVersions === []) {
                return $callback();
            }
            $fresh = $user->fresh();
            if (! $fresh || $fresh->hasRole('Inactive') || MidaProvenance::roleFingerprint($fresh) !== MidaProvenance::roleFingerprint($user)
                || ! $this->memoriesValid($memoryVersions, $fresh)) {
                throw new \RuntimeException('O contexto da Mida deixou de estar disponível.');
            }
            foreach ($processVersions as $id => $version) {
                if (! $version || ! $this->valid((int) $id, (int) $version) || ! $this->accessible((int) $id, $fresh)) {
                    throw new \RuntimeException('O contexto da Mida deixou de estar disponível.');
                }
            }

            return $callback();
        }, array_keys($processVersions), DB::connection()->getDriverName() !== 'mysql' && $processVersions === [] && $memoryVersions === [] ? [] : [(int) $user->id]);
    }

    /** Serialize or capture a batch under its owner fence; never hold it over Azure. */
    public function readMessages(\Illuminate\Database\Eloquent\Collection $messages, #[SensitiveParameter] callable $callback, ?User $expectedOwner = null): mixed
    {
        $rows = DB::table('mida_messages')->join('mida_conversations', 'mida_conversations.id', '=', 'mida_messages.conversation_id')
            ->whereIn('mida_messages.id', $messages->modelKeys())->get(['mida_conversations.user_id', 'mida_messages.tool_calls']);
        $owners = $rows->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $receiptProcessIds = DB::connection()->getDriverName() === 'mysql' ? $this->receiptLockIdsFrom($rows->pluck('tool_calls')) : [];

        return $this->locked(function () use ($messages, $callback, $expectedOwner, $owners, $receiptProcessIds) {
            $epoch = $this->withdrawalEpoch($plans);
            $previousPlans = $this->readingWithdrawalPlans;
            $this->readingWithdrawalPlans = $plans;
            try {
                $this->prepareMessages($messages, $owners, $expectedOwner, $receiptProcessIds);
            } finally {
                $this->readingWithdrawalPlans = $previousPlans;
            }
            foreach ($messages->modelKeys() as $id) {
                $this->readingMessages[$id] = ($this->readingMessages[$id] ?? 0) + 1;
            }
            try {
                $result = $callback();
                // Publication of a withdrawal deliberately bypasses this owner
                // lock. The batch can cache bytes internally, but JSON/prompt
                // materialized during a changed epoch must never escape it.
                // Never repeat the callback: it may have side effects.
                if ($epoch !== $this->withdrawalEpoch()) {
                    throw new \RuntimeException('O contexto da Mida deixou de estar disponível.');
                }

                return $result;
            } finally {
                foreach ($messages->modelKeys() as $id) {
                    if (--$this->readingMessages[$id] === 0) {
                        unset($this->readingMessages[$id]);
                    }
                }
            }
        }, $receiptProcessIds, DB::connection()->getDriverName() === 'mysql' ? $owners : []);
    }

    public function isReadingMessage(int $messageId): bool
    {
        return isset($this->readingMessages[$messageId]);
    }

    /** Resolve a newly loaded history in batches; callers deliver via readMessages. */
    public function prepareMessages(\Illuminate\Database\Eloquent\Collection $messages, ?array $ownerIds = null, ?User $expectedOwner = null, ?array $receiptProcessIds = null): void
    {
        if ($messages->isEmpty()) {
            return;
        }

        MidaPrivateQueries::run(function () use ($messages, $ownerIds, $expectedOwner, $receiptProcessIds): void {
            if ($ownerIds === null || $receiptProcessIds === null) {
                $rows = DB::table('mida_messages')->join('mida_conversations', 'mida_conversations.id', '=', 'mida_messages.conversation_id')
                    ->whereIn('mida_messages.id', $messages->modelKeys())->get(['mida_conversations.user_id', 'mida_messages.tool_calls']);
                $ownerIds ??= $rows->pluck('user_id')->map(fn ($id) => (int) $id)->all();
                // Receipt validation replays process previews/reads, which take
                // their process locks: those come before the owner locks.
                $receiptProcessIds ??= DB::connection()->getDriverName() === 'mysql' ? $this->receiptLockIdsFrom($rows->pluck('tool_calls')) : [];
            }
            $this->locked(function () use ($messages, $expectedOwner): void {
                $ids = $messages->modelKeys();
                // A previously loaded model must not restore bytes whose links and
                // metadata were removed by a concurrent cleanup.
                $current = DB::table('mida_messages')->join('mida_conversations', 'mida_conversations.id', '=', 'mida_messages.conversation_id')
                    ->whereIn('mida_messages.id', $ids)->select('mida_messages.*', 'mida_conversations.user_id as owner_id')
                    ->lockForUpdate()->get()->keyBy('id');
                // A receipt published after the pre-lock discovery would be
                // replayed out of lock order and then erased as invalid. Fail
                // the read instead (retryable), never the stored history.
                if (! $this->holdsProcessLocks($this->receiptLockIdsFrom($current->pluck('tool_calls')))) {
                    throw new \RuntimeException('Mida lifecycle operation pending.');
                }
                foreach ($messages as $message) {
                    $row = $current[$message->id] ?? null;
                    $message->setRawAttributes(array_merge($message->getAttributes(), [
                        'content' => $row?->content ?? 'Removido',
                        'content_format' => $row?->content_format ?? 'legacy',
                        'tool_calls' => $row?->tool_calls,
                    ]), true);
                }
                $links = DB::table('mida_message_proposals')->whereIn('mida_message_id', $ids)->lockForUpdate()->get()->groupBy('mida_message_id');
                $fragmentIds = $messages->filter(fn ($m) => $m->getRawOriginal('content_format') === 'fragments')->modelKeys();
                $parts = $fragmentIds === [] ? collect() : DB::table('mida_message_fragments')->whereIn('message_id', $fragmentIds)
                    ->where('state', 'active')->whereNotNull('content')->orderBy('position')->lockForUpdate()->get()->groupBy('message_id');
                // Use the current-read metadata already loaded above. A separate
                // consistent read inside REPEATABLE READ could resurrect old
                // receipts after cleanup committed and cleared its retry marker.
                $messageTools = $current->only($fragmentIds)->map(fn ($row) => is_string($row->tool_calls) ? (json_decode($row->tool_calls, true) ?: []) : ((array) $row->tool_calls));
                $metadataProcessIds = $messageTools->flatMap(fn ($tools) => collect((array) ($tools['fragment_sources'] ?? []))->flatMap(fn ($source) => array_keys((array) ($source['process_versions'] ?? []))));
                $processIds = $links->flatten(1)->pluck('proposal_id')->merge($parts->flatten(1)->pluck('proposal_id'))->merge($metadataProcessIds)->filter()->unique()->all();
                $metadataMemoryIds = $messageTools->flatMap(fn ($tools) => collect((array) ($tools['fragment_sources'] ?? []))->flatMap(fn ($source) => array_keys((array) ($source['memory_versions'] ?? []))));
                $memoryIds = $messages->flatMap(fn ($m) => array_merge(array_keys($m->tool_calls['memory_versions'] ?? []), $m->tool_calls['memory_ids'] ?? []))->merge($metadataMemoryIds)->unique()->all();
                $needsOwner = DB::connection()->getDriverName() === 'mysql' || $processIds !== [] || $memoryIds !== [] || $fragmentIds !== [];
                $owners = $needsOwner ? $current->pluck('owner_id', 'id') : collect();
                if ($expectedOwner && $owners->contains(fn ($id) => (int) $id !== (int) $expectedOwner->id)) {
                    throw new \RuntimeException('A conversa já não está disponível.');
                }
                $users = $needsOwner ? User::with('roles')->whereIn('id', $owners->unique()->all())->get()->keyBy('id') : collect();
                $lifecycles = $processIds === [] ? collect() : $this->gate()->table('mida_process_lifecycles')->whereIn('proposal_id', $processIds)->get()->keyBy('proposal_id');
                $memoryStates = $memoryIds === [] ? collect() : $this->gate()->table('mida_memory_lifecycles')->whereIn('memory_id', $memoryIds)->get()->keyBy('memory_id');
                // During schema rollback the pending-erasure column is removed
                // before fragments. Never restore memory-derived bytes without
                // that gate; process lifecycle versions still validate normally.
                $pendingSchema = DB::connection()->getDriverName() !== 'mysql'
                    || ($lifecycles->isNotEmpty() ? property_exists($lifecycles->first(), 'pending_erasure')
                        : $this->gate()->getSchemaBuilder()->hasColumn('mida_process_lifecycles', 'pending_erasure'));
                $pending = DB::connection()->getDriverName() === 'mysql' && $pendingSchema
                    ? $this->gate()->table('mida_process_lifecycles')->whereNotNull('pending_erasure')->pluck('pending_erasure')->map(fn ($value) => json_decode($value, true)['plan'])
                    : collect();
                $withdrawalPlans = $this->withdrawalPlans();
                $pending = $pending->merge($withdrawalPlans->values());
                $pendingMessages = array_fill_keys($pending->pluck('message_ids')->flatten()->all(), true);
                $pendingMemories = array_fill_keys($pending->pluck('memory_ids')->flatten()->all(), true);
                $memories = $memoryIds === [] ? collect() : DB::table('mida_memories')->whereIn('id', $memoryIds)->lockForUpdate()->get(['id', 'user_id'])->keyBy('id');
                $access = [];
                foreach ($users as $owner) {
                    if (! $owner->hasRole('Inactive') && $processIds !== []) {
                        $access[$owner->id] = array_fill_keys(app(MidaToolRegistry::class)->readableProcessIds($owner, $processIds), true);
                    }
                }
                $withdrawals = array_fill_keys($withdrawalPlans->keys()->all(), true);
                $canRead = function ($id, $owner) use ($access, $lifecycles, $withdrawals): bool {
                    if (! $owner || $owner->hasRole('Inactive') || ($lifecycles[$id]->revoked ?? false) || isset($withdrawals[$id])) {
                        return false;
                    }

                    return isset($access[$owner->id][$id]);
                };
                foreach ($messages as $message) {
                    $owner = $users[$owners[$message->id] ?? 0] ?? null;
                    $sourceRole = $message->tool_calls['source_role'] ?? null;
                    $roleValid = $owner && ($sourceRole !== null
                        ? hash_equals((string) $sourceRole, MidaProvenance::roleFingerprint($owner))
                        : \App\Support\ProcessManagementAccess::offersDocumentReview($owner));
                    $visible = ! $needsOwner || ($owner && ! $owner->hasRole('Inactive'));
                    $toolEvidence = $message->tool_calls['tool_evidence'] ?? [];
                    $receiptValidity = [];
                    foreach ($toolEvidence as $receipt) {
                        $receiptValidity[$receipt] = $owner && $roleValid && app(MidaToolEvidence::class)->valid([$receipt], $owner);
                    }
                    if ($message->getRawOriginal('content_format') !== 'fragments' && $toolEvidence !== []
                        && (! $owner || ! $roleValid || ! app(MidaToolEvidence::class)->valid($toolEvidence, $owner))) {
                        // A changed/deleted source is never resurrected by restoring
                        // permissions later. Erase both bytes and encrypted arguments.
                        DB::table('mida_message_fragments')->where('message_id', $message->id)->update(['content' => null, 'state' => 'purged', 'updated_at' => now()]);
                        DB::table('mida_messages')->where('id', $message->id)->update(['content' => 'Removido', 'tool_calls' => null]);
                        DB::table('mida_conversations')->where('id', $message->conversation_id)->update(['title' => 'Removido']);
                        $message->resolveVisibleContent('Removido');

                        continue;
                    }
                    // Never assign today's version to bytes captured before
                    // provenance existed. Unknown history remains quarantined.
                    $knownMemoryIds = array_map('intval', array_keys($message->tool_calls['memory_versions'] ?? []));
                    if (array_diff(array_map('intval', $message->tool_calls['memory_ids'] ?? []), $knownMemoryIds) !== []) {
                        $visible = false;
                    }
                    foreach (($message->tool_calls['memory_versions'] ?? []) as $id => $version) {
                        $state = $memoryStates[$id] ?? null;
                        $memory = $memories[$id] ?? null;
                        if (! $pendingSchema || isset($pendingMemories[$id]) || ! $owner || $owner->hasRole('Inactive') || ! $state || $state->revoked || (int) $state->version !== (int) $version
                                || ! $memory || (int) $memory->user_id !== (int) $owner->id) {
                            $visible = false;
                        }
                    }
                    if ($message->getRawOriginal('content_format') === 'fragments') {
                        $invalidPositions = [];
                        $invalidReceipts = array_fill_keys(array_keys(array_filter($receiptValidity, static fn ($valid) => ! $valid)), true);
                        $shown = ($parts[$message->id] ?? collect())->filter(function ($part) use ($owner, $roleValid, $canRead, $lifecycles, $messageTools, $memoryStates, $memories, $pendingMemories, $pendingSchema, $receiptValidity, &$invalidPositions, &$invalidReceipts): bool {
                            if (! $owner || $owner->hasRole('Inactive') || ! $this->emailVisible($part, $owner)) {
                                return false;
                            }

                            $source = $messageTools[$part->message_id]['fragment_sources'][(string) $part->position] ?? null;
                            $receipts = $source['tool_evidence'] ?? $messageTools[$part->message_id]['tool_evidence'] ?? [];
                            $invalid = false;
                            foreach ($receipts as $receipt) {
                                if (! ($receiptValidity[$receipt] ?? app(MidaToolEvidence::class)->valid([$receipt], $owner))) {
                                    $invalidReceipts[$receipt] = true;
                                    $invalid = true;
                                }
                            }
                            if ($invalid) {
                                $invalidPositions[] = (int) $part->position;

                                return false;
                            }
                            if (! $roleValid && ($part->proposal_id !== null || ! empty($source['process_versions']))) {
                                return false;
                            }
                            if ($source) {
                                foreach ((array) ($source['memory_versions'] ?? []) as $memoryId => $memoryVersion) {
                                    $memoryState = $memoryStates[$memoryId] ?? null;
                                    $memory = $memories[$memoryId] ?? null;
                                    if (! $pendingSchema || isset($pendingMemories[$memoryId]) || ! $memoryState || $memoryState->revoked || (int) $memoryState->version !== (int) $memoryVersion
                                        || ! $memory || (int) $memory->user_id !== (int) $owner->id) {
                                        return false;
                                    }
                                }
                            }
                            foreach (array_keys((array) ($source['process_versions'] ?? [])) as $sourceId) {
                                $sourceVersion = (int) (($source['process_versions'][$sourceId] ?? 0));
                                if (! $sourceVersion || ! $canRead((int) $sourceId, $owner) || ! isset($lifecycles[$sourceId]) || (int) $lifecycles[$sourceId]->version !== $sourceVersion) {
                                    return false;
                                }
                            }

                            return $part->proposal_id === null || ($canRead($part->proposal_id, $owner)
                                && isset($lifecycles[$part->proposal_id]) && (int) $lifecycles[$part->proposal_id]->version === (int) $part->lifecycle_version);
                        });
                        // LF-1863: row lines the visible answer already lists are not repeated;
                        // once the answer is withdrawn or invalid, the rows left are the answer.
                        $kind = fn ($part) => $messageTools[$part->message_id]['fragment_sources'][(string) $part->position]['kind'] ?? null;
                        if ($shown->contains(fn ($part) => $kind($part) === 'answer')) {
                            $shown = $shown->reject(fn ($part) => $kind($part) === 'row');
                        }
                        $text = $shown->pluck('content')->implode("\n\n");
                        if ($invalidReceipts !== []) {
                            $meta = $message->tool_calls ?? [];
                            foreach ($invalidPositions as $position) {
                                $meta['fragment_sources'][$position]['tool_evidence'] = [];
                            }
                            DB::table('mida_message_fragments')->where('message_id', $message->id)->whereIn('position', $invalidPositions)
                                ->update(['content' => null, 'state' => 'purged', 'updated_at' => now()]);
                            $meta['tool_evidence'] = array_values(array_filter($meta['tool_evidence'] ?? [], fn ($receipt) => ! isset($invalidReceipts[$receipt])));
                            $meta['tool_lead_ids'] = app(MidaToolEvidence::class)->leadIds($meta['tool_evidence']);
                            $meta['tool_real_estate_ids'] = app(MidaToolEvidence::class)->realEstateIds($meta['tool_evidence']);
                            DB::table('mida_messages')->where('id', $message->id)->update(['tool_calls' => json_encode($meta, JSON_THROW_ON_ERROR)]);
                            DB::table('mida_conversations')->where('id', $message->conversation_id)->update(['title' => 'Removido']);
                            $message->setAttribute('tool_calls', $meta);
                        }
                        $message->resolveVisibleContent($visible && $text !== '' ? $text : 'Removido');
                    } else {
                        if (($links[$message->id] ?? collect())->isEmpty() && ! array_key_exists('memory_ids', $message->tool_calls ?? [])) {
                            $visible = false;
                        }
                        $emailDependencies = $message->tool_calls['email_dependencies'] ?? [];
                        $emailProcesses = $message->tool_calls['email_processes'] ?? [];
                        if ($emailDependencies !== [] || $emailProcesses !== []) {
                            $emails = app(MidaEmailContext::class);
                            if (! $owner || ! $emails->valid($owner, $emailDependencies)
                                || collect($emailProcesses)->contains(fn ($id) => ! $emails->canRead($owner, (int) $id))) {
                                DB::table('mida_messages')->where('id', $message->id)->update(['content' => 'Removido']);
                                $visible = false;
                            }
                        }
                        if (isset($pendingMessages[$message->id])) {
                            $visible = false;
                        }
                        foreach ($links[$message->id] ?? [] as $link) {
                            $visible = $visible && $roleValid && $canRead($link->proposal_id, $owner);
                        }
                        $message->resolveVisibleContent($visible ? $message->getRawOriginal('content') : 'Removido');
                    }
                }
            }, $receiptProcessIds, DB::connection()->getDriverName() === 'mysql' ? $ownerIds : []);
        });
    }

    /** Batch fragment rendering while retaining per-message owner isolation. */
    public function renderMessages(array $messageIds): array
    {
        return MidaPrivateQueries::run(function () use ($messageIds): array {
            $ids = array_values(array_unique(array_filter(array_map('intval', $messageIds), fn ($id) => $id > 0)));
            $result = array_fill_keys($ids, '');
            if ($ids === []) {
                return $result;
            }
            $messages = MidaMessage::whereIn('id', $ids)->get();

            return $this->readMessages($messages, function () use ($messages, $result): array {
                foreach ($messages as $message) {
                    $result[$message->id] = $message->content === 'Removido' ? '' : (string) $message->content;
                }

                return $result;
            });
        });
    }

    public function emailVisible(object $part, User $user): bool
    {
        if (($part->email_dependencies ?? null) === null) {
            return true;
        }
        if (! app(MidaEmailContext::class)->canRead($user, (int) $part->proposal_id)
            || ! app(MidaEmailContext::class)->valid($user, json_decode($part->email_dependencies, true) ?? [])) {
            $this->locked(fn () => app(MidaEmailLifecycle::class)->purgeFragment((int) $part->id));

            return false;
        }

        return true;
    }

    public function legacyVisible(int $messageId, array $versions): bool
    {
        // Compatibility API: resolve current persisted provenance, never trust
        // versions supplied by an old in-memory model or an unversioned anchor.
        $message = MidaMessage::find($messageId);
        if (! $message) {
            return false;
        }

        return $this->readMessages(new \Illuminate\Database\Eloquent\Collection([$message]), fn () => $message->content !== 'Removido');
    }

    private function valid(int $proposalId, int $version): bool
    {
        $row = $this->lifecycle($proposalId);

        return $row && ! $row->revoked && (int) $row->version === $version;
    }

    /** The gate observes committed withdrawals beyond a caller's repeatable-read snapshot. */
    private function withdrawalPlans(): \Illuminate\Support\Collection
    {
        if ($this->readingWithdrawalPlans !== null) {
            return $this->readingWithdrawalPlans;
        }
        if (DB::connection()->getDriverName() !== 'mysql') {
            return collect();
        }

        return DB::table('rgpd_withdrawal_erasures')->pluck('mida_plan', 'proposal_id')
            ->union($this->gate()->table('rgpd_withdrawal_erasures')->pluck('mida_plan', 'proposal_id'))
            ->map(fn ($plan) => json_decode($plan, true, 512, JSON_THROW_ON_ERROR));
    }

    private function pendingDependencies(string $kind): array
    {
        // Source-free eval harnesses do not install the MySQL lifecycle schema.
        if (DB::connection()->getDriverName() !== 'mysql') {
            return [];
        }

        return $this->gate()->table('mida_process_lifecycles')->whereNotNull('pending_erasure')->pluck('pending_erasure')
            ->map(fn ($value) => json_decode($value, true)['plan'])
            ->merge($this->withdrawalPlans()->values())
            ->flatMap(fn ($plan) => $plan[$kind] ?? [])->map(fn ($id) => (int) $id)->all();
    }

    private function lifecycle(int $proposalId): ?object
    {
        return $this->gate()->table('mida_process_lifecycles')->where('proposal_id', $proposalId)->first();
    }

    private function pendingOwnerIds(int $proposalId): array
    {
        $row = $this->lifecycle($proposalId);
        $plan = json_decode($row?->pending_erasure ?? 'null', true)['plan'] ?? [];

        return $this->planOwnerIds($plan);
    }

    /** The leads of a pending withdrawal plan: their locks are taken with the process lock (process < lead < user). */
    private function pendingLeadIds(int $proposalId): array
    {
        $plan = json_decode($this->lifecycle($proposalId)?->pending_erasure ?? 'null', true)['plan'] ?? [];

        return array_map('intval', $plan['lead_ids'] ?? []);
    }

    private function planOwnerIds(array $plan): array
    {
        $ids = array_map('intval', $plan['memory_ids'] ?? []);
        $messageIds = array_values(array_unique(array_merge($plan['message_ids'] ?? [], $plan['argument_message_ids'] ?? [])));
        $memoryOwners = DB::table('mida_memories')->whereIn('id', $ids)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $messageOwners = DB::table('mida_messages')->join('mida_conversations', 'mida_conversations.id', '=', 'mida_messages.conversation_id')
            ->whereIn('mida_messages.id', $messageIds)->pluck('mida_conversations.user_id')->map(fn ($id) => (int) $id)->all();

        $memoryOwners = array_merge($memoryOwners, $this->gate()->table('mida_memories')->whereIn('id', $ids)->pluck('user_id')->map(fn ($id) => (int) $id)->all());
        $messageOwners = array_merge($messageOwners, $this->gate()->table('mida_messages')->join('mida_conversations', 'mida_conversations.id', '=', 'mida_messages.conversation_id')
            ->whereIn('mida_messages.id', $messageIds)->pluck('mida_conversations.user_id')->map(fn ($id) => (int) $id)->all());

        return array_values(array_unique(array_merge($memoryOwners, $messageOwners)));
    }

    private function accessible(int $proposalId, #[SensitiveParameter] User $user): bool
    {
        if (DB::connection()->getDriverName() === 'mysql'
            && (DB::table('rgpd_withdrawal_erasures')->where('proposal_id', $proposalId)->exists()
                || $this->gate()->table('rgpd_withdrawal_erasures')->where('proposal_id', $proposalId)->exists())) {
            return false;
        }
        $fresh = $user->fresh();
        if ($fresh) {
            $fresh->unsetRelation('roles');
        }

        return $fresh && ! $fresh->hasRole('Inactive')
            && MidaProvenance::roleFingerprint($fresh) === MidaProvenance::roleFingerprint($user)
            && app(MidaToolRegistry::class)->canReadProcess($fresh, $proposalId);
    }

    private function messageIsWritable(#[SensitiveParameter] MidaMessage $message, #[SensitiveParameter] User $user): bool
    {
        $fresh = $user->fresh();
        if (! $fresh || $fresh->hasRole('Inactive') || MidaProvenance::roleFingerprint($fresh) !== MidaProvenance::roleFingerprint($user)) {
            return false;
        }
        $row = DB::table('mida_messages')->where('id', $message->getKey())->first();

        return $row !== null && DB::table('mida_conversations')->where('id', $row->conversation_id)->where('user_id', $user->getKey())->exists();
    }

    /** Processes named by the stored receipts of these messages (lock discovery only). */
    private function receiptLockIds(array $messageIds): array
    {
        return $messageIds === [] ? [] : $this->receiptLockIdsFrom(DB::table('mida_messages')->whereIn('id', $messageIds)->pluck('tool_calls'));
    }

    private function receiptLockIdsFrom(\Illuminate\Support\Collection $metadata): array
    {
        $evidence = app(MidaToolEvidence::class);

        return $metadata->filter()->flatMap(fn ($tools) => $evidence->metadataProcessIds(is_string($tools) ? (json_decode($tools, true) ?: []) : (array) $tools))
            ->unique()->values()->all();
    }

    private function holdsProcessLocks(array $processIds): bool
    {
        if ($processIds === [] || DB::connection()->getDriverName() !== 'mysql') {
            return true;
        }
        $prefix = $this->lockPrefix();
        foreach ($processIds as $id) {
            if ((int) $id > 0 && ! isset($this->heldResourceLocks[$prefix.'process:'.(int) $id])) {
                return false;
            }
        }

        return true;
    }

    private function lockPrefix(): string
    {
        return 'mida-rgpd:'.substr(hash('sha256', $this->gate()->getDatabaseName()), 0, 16).':';
    }

    private function gate(): Connection
    {
        $source = DB::connection();
        $name = 'mida_lifecycle_gate';
        $effective = $source->getConfig();
        // Reconnect the independent alias, never the source transaction.
        $effective['name'] = $name;
        if (config('database.connections.'.$name) !== $effective
            && ($this->heldResourceLocks !== [] || $this->erasureLeases !== [])) {
            throw new \RuntimeException('Cannot change the Mida lifecycle connection while locks are held.');
        }
        // A second SQLite :memory: PDO is a different, empty database. Public
        // source-free eval turns must use the actual active connection. Private
        // resource locks below still require MySQL and never silently fail open.
        if ($source->getDriverName() !== 'mysql') {
            return $source;
        }
        if (config('database.connections.'.$name) !== $effective) {
            DB::purge($name);
            config(['database.connections.'.$name => $effective]);
        }

        return DB::connection($name);
    }

    private function locked(#[SensitiveParameter] callable $callback, array $processIds = [], array $userIds = [], array $leadIds = []): mixed
    {
        $connection = $this->gate();
        $prefix = $this->lockPrefix();
        $keys = [];
        foreach (array_unique(array_map('intval', $processIds)) as $id) {
            if ($id > 0) {
                $keys[] = $prefix.'process:'.$id;
            }
        }
        foreach (array_unique(array_map('intval', $leadIds)) as $id) {
            if ($id > 0) {
                $keys[] = $prefix.'lead:'.$id;
            }
        }
        foreach (array_unique(array_map('intval', $userIds)) as $id) {
            if ($id > 0) {
                $keys[] = $prefix.'user:'.$id;
            }
        }
        // Order: every process, then every lead, then every user.
        $order = static fn (string $a, string $b): int => self::lockRank($a) <=> self::lockRank($b) ?: strcmp($a, $b);
        usort($keys, $order);
        if ($keys !== [] && $connection->getDriverName() !== 'mysql') {
            throw new \RuntimeException('Private Mida lifecycle locks require MySQL.');
        }
        $heldKeys = array_keys($this->heldResourceLocks);
        // A key below one already held (a confirmed convert_lead holds its
        // lead lock and then snapshots the process it just created) is only
        // TRIED, without waiting: a lock that never waits cannot close a
        // deadlock cycle. Busy means unavailable, as a timeout does.
        $tryOnly = [];
        if ($heldKeys !== [] && $keys !== []) {
            usort($heldKeys, $order);
            $highestHeld = end($heldKeys);
            foreach ($keys as $key) {
                if (! isset($this->heldResourceLocks[$key]) && $order($key, $highestHeld) < 0) {
                    $tryOnly[$key] = true;
                }
            }
        }
        $acquired = [];
        try {
            foreach ($keys as $name) {
                if (isset($this->heldResourceLocks[$name])) {
                    $this->heldResourceLocks[$name]++;
                    $acquired[] = $name;

                    continue;
                }
                $lock = $connection->selectOne('SELECT GET_LOCK(?, ?) AS acquired', [$name, isset($tryOnly[$name]) ? 0 : self::LOCK_TIMEOUT]);
                if (! $lock || (int) $lock->acquired !== 1) {
                    throw new \RuntimeException('Mida lifecycle lock unavailable.');
                }
                $this->heldResourceLocks[$name] = 1;
                $acquired[] = $name;
            }

            return MidaPrivateQueries::run($callback);
        } finally {
            foreach (array_reverse($acquired) as $name) {
                $this->releaseResourceLock($name, $connection);
            }
        }
    }

    /** Can these lead locks be taken now without breaking the lock order? */
    private function inLockOrder(array $leadIds): bool
    {
        $prefix = $this->lockPrefix();
        $held = array_keys($this->heldResourceLocks);
        foreach (array_unique(array_map('intval', $leadIds)) as $id) {
            $key = $prefix.'lead:'.$id;
            if ($id <= 0 || isset($this->heldResourceLocks[$key])) {
                continue;
            }
            foreach ($held as $other) {
                if (self::lockRank($other) > 1 || (self::lockRank($other) === 1 && strcmp($other, $key) > 0)) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function lockRank(string $key): int
    {
        return str_contains($key, ':process:') ? 0 : (str_contains($key, ':lead:') ? 1 : 2);
    }

    private function releaseResourceLock(string $name, Connection $connection): void
    {
        if (($this->heldResourceLocks[$name] ?? 0) > 1) {
            $this->heldResourceLocks[$name]--;

            return;
        }
        unset($this->heldResourceLocks[$name]);
        $connection->select('SELECT RELEASE_LOCK(?)', [$name]);
    }
}

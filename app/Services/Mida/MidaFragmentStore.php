<?php

namespace App\Services\Mida;

use App\Models\MidaMessage;
use App\Models\Proposal;
use App\Models\User;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use SensitiveParameter;

/** Durable, process-scoped storage for newly generated Mida response fragments. */
final class MidaFragmentStore
{
    private const LOCK_TIMEOUT = 2;

    private array $erasureLeases = [];

    /** Suspend access durably, without destroying bytes before the delete outcome. */
    public function beginErasure(#[SensitiveParameter] Proposal $proposal, ?array $plan = null, bool $transactionCallbacks = true): int
    {
        $id = (int) $proposal->id;
        $plan ??= RgpdConsentWithdrawalService::midaPurgePlan($proposal);
        $signature = $this->sourceSignature($id);
        $token = $this->locked(function () use ($id, $plan, $signature): int {
            $row = $this->lifecycle($id);
            if ($row?->pending_erasure) {
                throw new \RuntimeException('Mida lifecycle operation pending.');
            }
            $lease = $this->gate()->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$this->erasureLock($id)]);
            if ((int) ($lease->acquired ?? 0) !== 1) {
                throw new \RuntimeException('Mida lifecycle lock unavailable.');
            }
            $version = $row ? (int) $row->version + 1 : 2;
            try {
                $this->gate()->table('mida_process_lifecycles')->updateOrInsert(['proposal_id' => $id], [
                    'version' => $version, 'revoked' => true,
                    'pending_erasure' => json_encode(['token' => $version, 'previous_version' => $row ? (! $row->revoked ? (int) $row->version : null) : 1, 'signature' => $signature, 'plan' => $plan], JSON_THROW_ON_ERROR),
                    'created_at' => $row?->created_at ?? now(), 'updated_at' => now(),
                ]);
            } catch (\Throwable $exception) {
                $this->releaseErasure($id);
                throw $exception;
            }

            return $version;
        });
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
        if (DB::table('proposals')->where('id', $id)->exists()) {
            $this->rollbackErasure($id, $token);

            return;
        }
        try {
            $this->locked(function () use ($id, $token): void {
                $row = $this->lifecycle($id);
                $pending = json_decode($row?->pending_erasure ?? 'null', true);
                if (($pending['token'] ?? null) !== $token) {
                    return;
                }
                $this->requireErasureLease($id);
                RgpdConsentWithdrawalService::applyMidaPurgePlan($id, $pending['plan'], true);
                $this->gate()->table('mida_process_lifecycles')->where('proposal_id', $id)->where('version', $token)
                    ->update(['pending_erasure' => null, 'version' => $token + 1, 'updated_at' => now()]);
            });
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
                if (($pending['token'] ?? null) !== $token || (int) $row->version !== $token) {
                    return;
                }
                $this->requireErasureLease($id);
                $proposal = DB::table('proposals')->where('id', $id)->first();
                $allowed = $proposal && $proposal->stage !== 'Recusado RGPD';
                $unchanged = $allowed && hash_equals((string) $pending['signature'], (string) $this->sourceSignature($id));
                if (! $unchanged) {
                    // MyISAM may have deleted a holder even though the transaction rolled back.
                    RgpdConsentWithdrawalService::applyMidaPurgePlan($id, $pending['plan'], true);
                } elseif ($pending['previous_version'] !== null) {
                    DB::table('mida_message_fragments')->where('proposal_id', $id)->where('state', 'active')
                        ->where('lifecycle_version', $pending['previous_version'])->update(['lifecycle_version' => $token + 1]);
                }
                $this->gate()->table('mida_process_lifecycles')->where('proposal_id', $id)->where('version', $token)->update([
                    'version' => $token + 1, 'revoked' => ! $allowed || $pending['previous_version'] === null,
                    'pending_erasure' => null, 'updated_at' => now(),
                ]);
            });
        } finally {
            $this->releaseErasure($id, $token);
        }
    }

    /** Explicit reconciliation refuses to steal an active operation's lease. */
    public function reconcileErasure(int $id): void
    {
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
        $token = $this->beginErasure($proposal, $plan, false);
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
        $resolved = false;
        Event::listen(TransactionRolledBack::class, function ($event) use ($connection, $level, $id, $token, &$resolved): void {
            if (! $resolved && $event->connection === $connection && $connection->transactionLevel() < $level) {
                $resolved = true;
                $this->rollbackErasure($id, $token);
            }
        });
        $connection->afterCommit(fn () => $this->finishErasure($id, $token));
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
                    $this->gate()->table('mida_process_lifecycles')->insert(['proposal_id' => $processId, 'version' => 1, 'revoked' => false, 'created_at' => now(), 'updated_at' => now()]);
                    $result[$processId] = 1;
                } else {
                    $result[$processId] = (int) $row->version;
                }
            }

            return $result;
        });
    }

    public function write(#[SensitiveParameter] MidaMessage $message, #[SensitiveParameter] array $fragments, #[SensitiveParameter] User $user, array $snapshots): int
    {
        return $this->locked(function () use ($message, $fragments, $user, $snapshots): int {
            if (! $this->messageIsWritable($message, $user)) {
                return 0;
            }
            // A retry replaces the whole partition set, including obsolete positions.
            // Delete content before discovery links; publish new links before bytes.
            $message->forceFill(['content' => null, 'content_format' => 'fragments'])->saveQuietly();
            DB::table('mida_message_fragments')->where('message_id', $message->getKey())->delete();
            DB::table('mida_message_proposals')->where('mida_message_id', $message->getKey())->delete();
            $accepted = 0;
            $position = 0;
            foreach ($fragments as $fragment) {
                $proposalId = isset($fragment['proposal_id']) ? (int) $fragment['proposal_id'] : null;
                $content = (string) ($fragment['content'] ?? '');
                if ($content === '') {
                    continue;
                }
                $version = $proposalId ? ($snapshots[$proposalId] ?? null) : null;
                if ($proposalId && (! $version || ! $this->accessible($proposalId, $user) || ! $this->valid($proposalId, (int) $version))) {
                    $position++;

                    continue;
                }
                if (! $this->messageIsWritable($message, $user)) {
                    return $accepted;
                }
                if ($proposalId) {
                    DB::table('mida_message_proposals')->insertOrIgnore(['mida_message_id' => $message->getKey(), 'proposal_id' => $proposalId]);
                }
                DB::table('mida_message_fragments')->insert([
                    'message_id' => $message->getKey(), 'position' => $position++, 'proposal_id' => $proposalId,
                    'content' => $content, 'state' => 'active', 'lifecycle_version' => $version,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $accepted++;
            }

            return $accepted;
        });
    }

    public function purge(int $processId, bool $deleteLinks = true, bool $keepErasure = false): void
    {
        $this->locked(function () use ($processId, $deleteLinks, $keepErasure): void {
            $row = $this->lifecycle($processId);
            if ($keepErasure && (! $row?->revoked || ! $row?->pending_erasure)) {
                throw new \RuntimeException('Mida lifecycle operation pending.');
            }
            $version = $row ? ((int) $row->version + 1) : 2;
            if (! $keepErasure) {
                $this->gate()->table('mida_process_lifecycles')->updateOrInsert(['proposal_id' => $processId], ['version' => $version, 'revoked' => true, 'pending_erasure' => null, 'updated_at' => now(), 'created_at' => $row?->created_at ?? now()]);
            }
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
            if ($deleteLinks) {
                DB::table('mida_message_proposals')->where('proposal_id', $processId)->delete();
            }
        });
    }

    public function current(int $processId, int $version, #[SensitiveParameter] User $user): bool
    {
        return $this->locked(fn () => $this->valid($processId, $version) && $this->accessible($processId, $user));
    }

    public function deleteConversation(#[SensitiveParameter] \App\Models\MidaConversation $conversation): void
    {
        // Hold the same writer lock through explicit cleanup and transaction commit.
        $this->locked(fn () => DB::transaction(fn () => $conversation->delete()));
    }

    /** Snapshot the actual recalled rows, never store their private values as metadata. */
    public function memorySnapshot(#[SensitiveParameter] array $memories, #[SensitiveParameter] User $user): array
    {
        return $this->locked(function () use ($memories, $user): array {
            $versions = [];
            $suspended = $memories === [] ? [] : $this->pendingDependencies('memory_ids');
            foreach ($memories as $memory) {
                $id = (int) $memory['id'];
                $current = DB::table('mida_memories')->where('id', $id)->where('user_id', $user->id)->first();
                $row = $this->gate()->table('mida_memory_lifecycles')->where('memory_id', $id)->first();
                if (! $current || $current->key !== $memory['key'] || $current->value !== $memory['value'] || ($row && $row->revoked)
                    || in_array($id, $suspended, true)) {
                    $versions[$id] = 0;

                    continue;
                }
                if (! $row) {
                    $this->gate()->table('mida_memory_lifecycles')->insert(['memory_id' => $id, 'version' => 1, 'revoked' => false, 'created_at' => now(), 'updated_at' => now()]);
                }
                $versions[$id] = $row ? (int) $row->version : 1;
            }

            return $versions;
        });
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
        });
    }

    /** Revoke before mutation: the gate commits independently of legacy/MyISAM content. */
    public function mutateMemories(array $ids, #[SensitiveParameter] callable $mutation, bool $revoked = true): mixed
    {
        return $this->locked(function () use ($ids, $mutation, $revoked) {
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
            }

            return $mutation();
        });
    }

    public function legacyTurn(#[SensitiveParameter] \App\Models\MidaConversation $conversation, #[SensitiveParameter] User $user, #[SensitiveParameter] string $question, #[SensitiveParameter] string $answer, int $tokens, array $versions): MidaMessage
    {
        return $this->locked(function () use ($conversation, $user, $question, $answer, $tokens, $versions) {
            $fresh = $user->fresh();
            if (! $fresh || $fresh->hasRole('Inactive') || ! DB::table('mida_conversations')->where('id', $conversation->id)->where('user_id', $user->id)->exists()) {
                throw new \RuntimeException('A conversa já não está disponível.');
            }
            $valid = $this->memoriesValid($versions, $user);
            $metadata = ['memory_ids' => $valid ? array_map('intval', array_keys($versions)) : [], 'memory_versions' => $valid ? $versions : []];
            $conversation->messages()->create(['role' => 'user', 'content' => $valid ? $question : 'Removido', 'tool_calls' => $metadata]);
            $message = $conversation->messages()->create(['role' => 'assistant', 'content' => $valid ? $answer : 'Removido', 'tokens_used' => $tokens, 'tool_calls' => $metadata]);
            if (! $valid) {
                $conversation->update(['title' => 'Removido']);
            } else {
                $conversation->touch();
            }

            return $message;
        });
    }

    /** Called only after generation; validate before inserting any private bytes. */
    public function question(#[SensitiveParameter] \App\Models\MidaConversation $conversation, #[SensitiveParameter] string $text, #[SensitiveParameter] User $user, array $ids, array $snapshots, array $memoryVersions = []): MidaMessage
    {
        return $this->locked(function () use ($conversation, $text, $user, $ids, $snapshots, $memoryVersions): MidaMessage {
            if (! DB::table('mida_conversations')->where('id', $conversation->id)->where('user_id', $user->id)->exists()) {
                throw new \RuntimeException('A conversa já não está disponível.');
            }
            $accepted = [];
            $redact = ! $this->memoriesValid($memoryVersions, $user);
            foreach (array_unique($ids) as $id) {
                if (! isset($snapshots[$id]) || ! $this->valid($id, $snapshots[$id]) || ! $this->accessible($id, $user)) {
                    $redact = true;
                } else {
                    $accepted[] = $id;
                }
            }
            $question = $conversation->messages()->create(['role' => 'user', 'content' => $redact ? 'Removido' : $text,
                'tool_calls' => ['memory_ids' => $redact ? [] : array_map('intval', array_keys($memoryVersions)), 'memory_versions' => $redact ? [] : $memoryVersions]]);
            foreach ($accepted as $id) {
                DB::table('mida_message_proposals')->insertOrIgnore(['mida_message_id' => $question->id, 'proposal_id' => $id]);
            }

            return $question;
        });
    }

    public function rendered(int $messageId): string
    {
        return $this->renderMessages([$messageId])[$messageId] ?? '';
    }

    /** Resolve a newly loaded history in batches; do not cache across requests. */
    public function prepareMessages(\Illuminate\Database\Eloquent\Collection $messages): void
    {
        MidaPrivateQueries::run(function () use ($messages): void {
            $ids = $messages->modelKeys();
            $links = DB::table('mida_message_proposals')->whereIn('mida_message_id', $ids)->get()->groupBy('mida_message_id');
            $fragmentIds = $messages->filter(fn ($m) => $m->getRawOriginal('content_format') === 'fragments')->modelKeys();
            $parts = $fragmentIds === [] ? collect() : DB::table('mida_message_fragments')->whereIn('message_id', $fragmentIds)
                ->where('state', 'active')->whereNotNull('content')->orderBy('position')->get()->groupBy('message_id');
            $processIds = $links->flatten(1)->pluck('proposal_id')->merge($parts->flatten(1)->pluck('proposal_id'))->filter()->unique()->all();
            $memoryIds = $messages->flatMap(fn ($m) => array_keys($m->tool_calls['memory_versions'] ?? []))->unique()->all();
            $needsOwner = $processIds !== [] || $memoryIds !== [] || $fragmentIds !== [];
            $owners = $needsOwner ? DB::table('mida_messages')->join('mida_conversations', 'mida_conversations.id', '=', 'mida_messages.conversation_id')
                ->whereIn('mida_messages.id', $ids)->pluck('mida_conversations.user_id', 'mida_messages.id') : collect();
            $users = $needsOwner ? User::with('roles')->whereIn('id', $owners->unique()->all())->get()->keyBy('id') : collect();
            $lifecycles = $processIds === [] ? collect() : $this->gate()->table('mida_process_lifecycles')->whereIn('proposal_id', $processIds)->get()->keyBy('proposal_id');
            $memoryStates = $memoryIds === [] ? collect() : $this->gate()->table('mida_memory_lifecycles')->whereIn('memory_id', $memoryIds)->get()->keyBy('memory_id');
            $pending = DB::connection()->getDriverName() === 'mysql'
                ? $this->gate()->table('mida_process_lifecycles')->whereNotNull('pending_erasure')->pluck('pending_erasure')->map(fn ($value) => json_decode($value, true)['plan'])
                : collect();
            $pendingMessages = array_fill_keys($pending->pluck('message_ids')->flatten()->all(), true);
            $pendingMemories = array_fill_keys($pending->pluck('memory_ids')->flatten()->all(), true);
            $memories = $memoryIds === [] ? collect() : DB::table('mida_memories')->whereIn('id', $memoryIds)->get(['id', 'user_id'])->keyBy('id');
            $access = [];
            foreach ($users as $owner) {
                if (! $owner->hasRole('Inactive') && $processIds !== []) {
                    $access[$owner->id] = array_fill_keys(app(MidaToolRegistry::class)->readableProcessIds($owner, $processIds), true);
                }
            }
            $canRead = function ($id, $owner) use ($access, $lifecycles): bool {
                if (! $owner || $owner->hasRole('Inactive') || ($lifecycles[$id]->revoked ?? false)) {
                    return false;
                }

                return isset($access[$owner->id][$id]);
            };
            foreach ($messages as $message) {
                $owner = $users[$owners[$message->id] ?? 0] ?? null;
                $visible = true;
                foreach (($message->tool_calls['memory_versions'] ?? []) as $id => $version) {
                    $state = $memoryStates[$id] ?? null;
                    $memory = $memories[$id] ?? null;
                    if (isset($pendingMemories[$id]) || ! $owner || $owner->hasRole('Inactive') || ! $state || $state->revoked || (int) $state->version !== (int) $version
                        || ! $memory || (int) $memory->user_id !== (int) $owner->id) {
                        $visible = false;
                    }
                }
                if ($message->getRawOriginal('content_format') === 'fragments') {
                    $text = ($parts[$message->id] ?? collect())->filter(function ($part) use ($owner, $canRead, $lifecycles): bool {
                        if (! $owner || $owner->hasRole('Inactive')) {
                            return false;
                        }

                        return $part->proposal_id === null || ($canRead($part->proposal_id, $owner)
                            && isset($lifecycles[$part->proposal_id]) && (int) $lifecycles[$part->proposal_id]->version === (int) $part->lifecycle_version);
                    })->pluck('content')->implode("\n\n");
                    $message->resolveVisibleContent($visible && $text !== '' ? $text : 'Removido');
                } else {
                    if (isset($pendingMessages[$message->id])) {
                        $visible = false;
                    }
                    foreach ($links[$message->id] ?? [] as $link) {
                        $visible = $visible && $canRead($link->proposal_id, $owner);
                    }
                    $message->resolveVisibleContent($visible ? $message->getRawOriginal('content') : 'Removido');
                }
            }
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
            $owners = DB::table('mida_messages')->join('mida_conversations', 'mida_conversations.id', '=', 'mida_messages.conversation_id')
                ->whereIn('mida_messages.id', $ids)->pluck('mida_conversations.user_id', 'mida_messages.id');
            $users = [];
            foreach ($owners->unique() as $ownerId) {
                $users[(int) $ownerId] = User::find($ownerId);
            }
            $parts = DB::table('mida_message_fragments')->whereIn('message_id', $ids)->where('state', 'active')->whereNotNull('content')->orderBy('message_id')->orderBy('position')->get();
            foreach ($parts as $part) {
                $owner = isset($owners[$part->message_id]) ? ($users[(int) $owners[$part->message_id]] ?? null) : null;
                if (! $owner || $owner->hasRole('Inactive')) {
                    continue;
                }
                if ($part->proposal_id !== null && (! $this->valid((int) $part->proposal_id, (int) $part->lifecycle_version) || ! $this->accessible((int) $part->proposal_id, $owner))) {
                    continue;
                }
                $result[$part->message_id] = $result[$part->message_id] === '' ? $part->content : $result[$part->message_id]."\n\n".$part->content;
            }

            return $result;
        });
    }

    public function legacyVisible(int $messageId, array $versions): bool
    {
        return MidaPrivateQueries::run(function () use ($messageId, $versions): bool {
            if (in_array($messageId, $this->pendingDependencies('message_ids'), true)) {
                return false;
            }
            $ids = DB::table('mida_message_proposals')->where('mida_message_id', $messageId)->pluck('proposal_id');
            // A source-free legacy message has no lifecycle dependency. The
            // caller authorizes the conversation; eval users need not exist.
            if ($versions === [] && $ids->isEmpty()) {
                return true;
            }
            $owner = DB::table('mida_messages')->join('mida_conversations', 'mida_conversations.id', '=', 'mida_messages.conversation_id')
                ->where('mida_messages.id', $messageId)->value('mida_conversations.user_id');
            $user = $owner ? User::find($owner) : null;

            if (! $user || $user->hasRole('Inactive') || ! $this->memoriesValid($versions, $user)) {
                return false;
            }
            foreach ($ids as $id) {
                $row = $this->lifecycle((int) $id);
                if (($row && $row->revoked) || ! $this->accessible((int) $id, $user)) {
                    return false;
                }
            }

            return true;
        });
    }

    private function valid(int $proposalId, int $version): bool
    {
        $row = $this->lifecycle($proposalId);

        return $row && ! $row->revoked && (int) $row->version === $version;
    }

    private function pendingDependencies(string $kind): array
    {
        // Source-free eval harnesses do not install the MySQL lifecycle schema.
        if (DB::connection()->getDriverName() !== 'mysql') {
            return [];
        }

        return $this->gate()->table('mida_process_lifecycles')->whereNotNull('pending_erasure')->pluck('pending_erasure')
            ->flatMap(fn ($value) => json_decode($value, true)['plan'][$kind] ?? [])->map(fn ($id) => (int) $id)->all();
    }

    private function lifecycle(int $proposalId): ?object
    {
        return $this->gate()->table('mida_process_lifecycles')->where('proposal_id', $proposalId)->first();
    }

    private function accessible(int $proposalId, #[SensitiveParameter] User $user): bool
    {
        $fresh = $user->fresh();
        if ($fresh) {
            $fresh->unsetRelation('roles');
        }

        return $fresh && ! $fresh->hasRole('Inactive') && app(MidaToolRegistry::class)->canReadProcess($fresh, $proposalId);
    }

    private function messageIsWritable(#[SensitiveParameter] MidaMessage $message, #[SensitiveParameter] User $user): bool
    {
        $fresh = $user->fresh();
        if (! $fresh || $fresh->hasRole('Inactive')) {
            return false;
        }
        $row = DB::table('mida_messages')->where('id', $message->getKey())->first();

        return $row !== null && DB::table('mida_conversations')->where('id', $row->conversation_id)->where('user_id', $user->getKey())->exists();
    }

    private function gate(): Connection
    {
        $name = 'mida_lifecycle_gate';
        if (! config('database.connections.'.$name)) {
            config(['database.connections.'.$name => config('database.connections.'.config('database.default'))]);
        }

        return DB::connection($name);
    }

    private function locked(#[SensitiveParameter] callable $callback): mixed
    {
        $name = 'mida-rgpd:'.(string) config('database.connections.'.config('database.default').'.database');
        $connection = $this->gate();
        $lock = $connection->selectOne('SELECT GET_LOCK(?, ?) AS acquired', [$name, self::LOCK_TIMEOUT]);
        if (! $lock || (int) $lock->acquired !== 1) {
            throw new \RuntimeException('Mida lifecycle lock unavailable.');
        }
        try {
            return MidaPrivateQueries::run($callback);
        } finally {
            $connection->select('SELECT RELEASE_LOCK(?)', [$name]);
        }
    }
}

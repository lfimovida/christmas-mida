<?php

namespace App\Services\Mida;

use App\Models\MidaMessage;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/** Durable, process-scoped storage for newly generated Mida response fragments. */
final class MidaFragmentStore
{
    private const LOCK_TIMEOUT = 10;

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

    public function purge(int $processId, bool $deleteLinks = true): void
    {
        $this->locked(function () use ($processId, $deleteLinks): void {
            $row = $this->lifecycle($processId);
            $version = $row ? ((int) $row->version + 1) : 2;
            $this->gate()->table('mida_process_lifecycles')->updateOrInsert(['proposal_id' => $processId], ['version' => $version, 'revoked' => true, 'updated_at' => now(), 'created_at' => $row?->created_at ?? now()]);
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
            foreach ($memories as $memory) {
                $id = (int) $memory['id'];
                $current = DB::table('mida_memories')->where('id', $id)->where('user_id', $user->id)->first();
                $row = $this->gate()->table('mida_memory_lifecycles')->where('memory_id', $id)->first();
                if (! $current || $current->key !== $memory['key'] || $current->value !== $memory['value'] || ($row && $row->revoked)) {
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
        foreach ($versions as $id => $version) {
            $row = $this->gate()->table('mida_memory_lifecycles')->where('memory_id', $id)->first();
            if (! $version || ! $row || $row->revoked || (int) $row->version !== (int) $version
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
                $memory = DB::table('mida_memories')->where('id', $id)->first();
                $row = $this->gate()->table('mida_memory_lifecycles')->where('memory_id', $id)->first();
                $this->gate()->table('mida_memory_lifecycles')->updateOrInsert(['memory_id' => $id], ['version' => $row ? (int) $row->version + 1 : 2, 'revoked' => $revoked, 'created_at' => $row?->created_at ?? now(), 'updated_at' => now()]);
                $depends = function ($query) use ($id, $memory) {
                    $query->whereJsonContains('messages.tool_calls->memory_ids', (int) $id);
                    if ($memory) {
                        // Historical prompts injected all of the owner's memories. Without
                        // source metadata their indivisible legacy text cannot be partitioned.
                        $query->orWhere(fn ($legacy) => $legacy->whereNull('messages.tool_calls')
                            ->where('conversations.user_id', $memory->user_id)->where('messages.created_at', '>=', $memory->created_at));
                    }
                };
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
        return MidaPrivateQueries::run(function () use ($messageId): string {
            $ownerId = DB::table('mida_messages')->join('mida_conversations', 'mida_conversations.id', '=', 'mida_messages.conversation_id')
                ->where('mida_messages.id', $messageId)->value('mida_conversations.user_id');
            $owner = $ownerId ? User::find($ownerId) : null;
            if (! $owner || $owner->hasRole('Inactive')) {
                return '';
            }
            $parts = DB::table('mida_message_fragments')->where('message_id', $messageId)->where('state', 'active')->whereNotNull('content')->orderBy('position')->get();

            return $parts->filter(fn ($part) => $part->proposal_id === null || ($this->valid((int) $part->proposal_id, (int) $part->lifecycle_version) && $this->accessible((int) $part->proposal_id, $owner)))->pluck('content')->implode("\n\n");
        });
    }

    public function legacyVisible(int $messageId, array $versions): bool
    {
        return MidaPrivateQueries::run(function () use ($messageId, $versions): bool {
            $owner = DB::table('mida_messages')->join('mida_conversations', 'mida_conversations.id', '=', 'mida_messages.conversation_id')
                ->where('mida_messages.id', $messageId)->value('mida_conversations.user_id');
            $user = $owner ? User::find($owner) : null;

            if (! $user || $user->hasRole('Inactive') || ! $this->memoriesValid($versions, $user)) {
                return false;
            }
            foreach (DB::table('mida_message_proposals')->where('mida_message_id', $messageId)->pluck('proposal_id') as $id) {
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

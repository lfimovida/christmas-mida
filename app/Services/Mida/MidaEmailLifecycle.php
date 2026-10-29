<?php

namespace App\Services\Mida;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Durable source revisions, independent of the process and of MyISAM cascades. */
final class MidaEmailLifecycle
{
    public function revision(string $type, int $id): int
    {
        return (int) (app(MidaFragmentStore::class)->lifecycleConnection()->table('mida_email_source_lifecycles')->where('source_type', $type)->where('source_id', $id)->value('version') ?? 1);
    }

    public function invalidate(string $type, int $id): void
    {
        if (! Schema::hasTable('mida_email_source_lifecycles')) {
            return;
        }
        $table = match ($type) {
            'process_email' => 'process_emails', 'proposal_email_log' => 'proposal_email_logs',
            default => throw new \InvalidArgumentException('Unknown email source.'),
        };
        $processIds = DB::table($table)->where('id', $id)->pluck('proposal_id')->filter()->map(fn ($value) => (int) $value)->all();
        app(MidaFragmentStore::class)->synchronized(fn () => $this->invalidateLocked($type, $id), $processIds);
    }

    private function invalidateLocked(string $type, int $id): void
    {
        $gate = app(MidaFragmentStore::class)->lifecycleConnection();
        $gate->table('mida_email_source_lifecycles')->insertOrIgnore(['source_type' => $type, 'source_id' => $id, 'version' => 1]);
        $gate->table('mida_email_source_lifecycles')->where('source_type', $type)->where('source_id', $id)->increment('version');
        foreach (DB::table('mida_email_fragment_sources')->where('source_type', $type)->where('source_id', $id)->pluck('fragment_id') as $fragmentId) {
            $this->purgeFragment((int) $fragmentId);
        }
    }

    public function purgeFragment(int $id): void
    {
        DB::table('mida_message_fragments')->where('id', $id)->update(['content' => null, 'state' => 'purged', 'updated_at' => now()]);
        DB::table('mida_email_fragment_sources')->where('fragment_id', $id)->delete();
    }

    public function conversationHasEmails(int $conversationId): bool
    {
        return DB::table('mida_message_fragments')->join('mida_messages', 'mida_messages.id', '=', 'mida_message_fragments.message_id')
            ->where('mida_messages.conversation_id', $conversationId)->whereNotNull('email_dependencies')->exists();
    }

    public function dependencies(int $conversationId, int $processId): array
    {
        $row = DB::table('mida_message_fragments')->join('mida_messages', 'mida_messages.id', '=', 'mida_message_fragments.message_id')
            ->where('mida_messages.conversation_id', $conversationId)->where('proposal_id', $processId)
            ->whereNotNull('email_dependencies')->orderByDesc('mida_messages.id')->first(['state', 'email_dependencies']);

        return $row?->state === 'active' ? (json_decode($row->email_dependencies, true) ?? []) : [];
    }

    public function latestProcess(int $conversationId): ?int
    {
        // Include purged fragments: never fall back to an earlier process after invalidation.
        $id = DB::table('mida_message_fragments')->join('mida_messages', 'mida_messages.id', '=', 'mida_message_fragments.message_id')
            ->where('mida_messages.conversation_id', $conversationId)->whereNotNull('email_dependencies')
            ->orderByDesc('mida_messages.id')->value('proposal_id');

        return $id === null ? null : (int) $id;
    }
}

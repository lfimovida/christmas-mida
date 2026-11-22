<?php

namespace App\Services\Mida;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/** Server-owned receipts for tools outside the process/memory lifecycle contract. */
final class MidaToolEvidence
{
    // Only these database readers may be replayed. Never replay a network search
    // or a mutation while rendering history or validating a provider response.
    private const READERS = [
        'list_policies', 'get_policy', 'list_notifications', 'list_leads',
        'get_commission_summary', 'list_commission_months', 'list_commission_policies',
        'get_wallet_status', 'get_debt_and_retention', 'get_policy_risk_counts',
        'list_at_risk_policies', 'search_policy_holder', 'get_process_pipeline_counts',
        'get_leads_pipeline_counts', 'list_team_members', 'get_production_summary',
        // LF-1871
        'list_escriturados',
        'get_academy_progress', 'list_upcoming_trainings',
        // LF-100886
        'list_my_trainees',
        // LF-1559
        'get_house',
        // LF-101042
        'list_news',
        // LF-101011
        'get_day_digest',
    ];

    public function manualStamp(): string
    {
        return hash('sha256', json_encode([
            DB::table('manual_articles')->orderBy('id')->get()->all(),
            DB::table('manual_article_chunks')->orderBy('id')->get()->all(),
            DB::table('manual_article_role')->orderBy('article_id')->orderBy('role_id')->get()->all(),
        ], JSON_THROW_ON_ERROR));
    }

    public function internalStamp(): string
    {
        // Current reads also reject revocations committed after a caller's RR snapshot.
        return hash('sha256', json_encode([
            DB::table('mida_data_sources')->where('type', 'internal_document')->orderBy('id')->lockForUpdate()->get(['id', 'name', 'enabled'])->all(),
            DB::table('mida_internal_documents')->orderBy('id')->lockForUpdate()->get()->all(),
            DB::table('mida_internal_document_chunks')->orderBy('id')->lockForUpdate()->get()->all(),
        ], JSON_THROW_ON_ERROR));
    }

    public function capture(string $tool, #[SensitiveParameter] array $args, #[SensitiveParameter] array $result, User $user, ?string $manualStamp = null): ?string
    {
        // These tools have no dry-run protocol. Their existing memory lifecycle
        // is authoritative; replaying them would mutate state during a read.
        if (! ($result['ok'] ?? false) || in_array($tool, ['remember', 'forget'], true)) {
            return null;
        }
        $registry = app(MidaToolRegistry::class);
        $kind = match (true) {
            in_array($tool, self::READERS, true) => 'read',
            $tool === 'search_user_manual' => 'manual',
            $tool === 'search_internal_docs' => 'internal',
            $registry->isWriteTool($tool) => 'preview',
            default => null,
        };
        if ($kind === null) {
            return null;
        }
        // Model arguments are private conversation data. Keep them encrypted in
        // the message itself, with its retention; never copy them into telemetry.
        $args = array_filter($args, static fn ($key) => ! is_string($key) || ! str_starts_with($key, '_'), ARRAY_FILTER_USE_KEY);
        $wasPreview = ($args['dry_run'] ?? true) !== false;
        if ($kind === 'preview') {
            $args['dry_run'] = true;
        }
        $payload = ['tool' => $tool, 'args' => $args, 'kind' => $kind, 'owner' => (int) $user->id,
            'role' => MidaProvenance::roleFingerprint($user)];
        $payload['process_ids'] = array_map('intval', array_keys($result['process_versions'] ?? []));
        // LF-1913: real-estate processes have no process lifecycle; the tool
        // names the ones it read or touched so a withdrawal can find this receipt.
        $payload['real_estate_ids'] = self::realEstateIdsOf($result);
        $payload['digest'] = match (true) {
            $kind === 'read', $kind === 'preview' && $wasPreview => $this->digest($result),
            $kind === 'manual' => $manualStamp ?? throw new \RuntimeException('O contexto da Mida deixou de estar disponível.'),
            $kind === 'internal' => $manualStamp ?? throw new \RuntimeException('O contexto da Mida deixou de estar disponível.'),
            default => $this->currentDigest($payload, $user),
        };
        $decoded = json_decode($result['content'], true);
        $payload['lead_ids'] = $tool === 'list_leads' ? array_map('intval', array_column($decoded['leads'] ?? [], 'id'))
            : (isset(MidaToolRegistry::LEAD_ARGUMENT[$tool]) || $tool === 'create_lead'
                ? array_values(array_filter([(int) ($decoded['lead_id'] ?? $args['lead_id'] ?? 0)])) : []);
        if ($kind === 'preview') {
            $payload['record'] = $registry->evidenceRecord($tool, $args, is_array($decoded) ? $decoded : [], $user);
            if ($wasPreview && isset($result['write_action_id'])) {
                $payload['action_id'] = (int) $result['write_action_id'];
            }
        }

        return Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /** A row receipt contains identifiers and a hash, never its private payload. */
    public function captureRow(string $tool, #[SensitiveParameter] array $row, array $processIds, User $user): string
    {
        if (! in_array($tool, ['list_leads', 'list_notifications'], true)) {
            throw new \RuntimeException('Invalid MIDA source receipt.');
        }

        return Crypt::encryptString(json_encode(['tool' => $tool, 'kind' => 'row', 'row_id' => (string) $row['id'],
            'owner' => (int) $user->id, 'role' => MidaProvenance::roleFingerprint($user),
            'process_ids' => array_map('intval', $processIds), 'lead_ids' => $tool === 'list_leads' ? [(int) $row['id']]
                : MidaToolRegistry::notificationLeadIds((array) ($row['data'] ?? [])),
            'digest' => hash('sha256', json_encode($row, JSON_THROW_ON_ERROR))], JSON_THROW_ON_ERROR));
    }

    /** Remove recoverable private arguments together with their revoked source. */
    public function withoutProcess(#[SensitiveParameter] array $receipts, int $processId): array
    {
        $kept = [];
        foreach ($receipts as $receipt) {
            try {
                $payload = json_decode(Crypt::decryptString($receipt), true, flags: JSON_THROW_ON_ERROR);
                $processes = array_map('intval', $payload['process_ids'] ?? []);
                if (! in_array($processId, $processes, true)) {
                    $kept[] = $receipt;
                } elseif (count(array_unique($processes)) > 1 && $payload['kind'] === 'read'
                    && in_array($payload['tool'], ['list_leads', 'list_notifications'], true)) {
                    $kept[] = 'revoked-source';
                }
            } catch (\Throwable) {
                // Do not retain unreadable private ciphertext or turn its loss
                // into authorisation for the content it previously protected.
                $kept[] = 'revoked-source';
            }
        }

        return $kept;
    }

    /** Leads can be converted into processes after a conversation was written. */
    public function withoutLeads(#[SensitiveParameter] array $receipts, array $leadIds): array
    {
        return array_values(array_filter($receipts, function ($receipt) use ($leadIds): bool {
            try {
                $payload = json_decode(Crypt::decryptString($receipt), true, flags: JSON_THROW_ON_ERROR);

                return array_intersect(array_map('intval', $payload['lead_ids'] ?? []), array_map('intval', $leadIds)) === [];
            } catch (\Throwable) {
                return false;
            }
        }));
    }

    /** Arguments produced from a private prompt inherit that prompt's origins. */
    public function bindProcessContext(#[SensitiveParameter] array $receipts, array $processIds): array
    {
        return array_map(function ($receipt) use ($processIds): string {
            $payload = json_decode(Crypt::decryptString($receipt), true, flags: JSON_THROW_ON_ERROR);
            if (! array_key_exists('args', $payload) || $processIds === []) {
                return $receipt;
            }
            $payload['process_ids'] = array_values(array_unique(array_merge($payload['process_ids'] ?? [], array_map('intval', $processIds))));

            return Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR));
        }, $receipts);
    }

    /** Drop the preview receipts of these write actions (superseded by the turn's own write). */
    public function withoutActions(#[SensitiveParameter] array $receipts, array $actionIds): array
    {
        if ($actionIds === []) {
            return $receipts;
        }

        return array_values(array_filter($receipts, function ($receipt) use ($actionIds) {
            try {
                $payload = json_decode(Crypt::decryptString($receipt), true, flags: JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                return true;
            }

            return ! (($payload['kind'] ?? null) === 'preview' && in_array((int) ($payload['action_id'] ?? 0), $actionIds, true));
        }));
    }

    /** LF-1913: the real-estate processes a tool result declares (`real_estate_process_ids`). */
    public static function realEstateIdsOf(#[SensitiveParameter] array $result): array
    {
        return array_values(array_unique(array_filter(array_map('intval', (array) ($result['real_estate_process_ids'] ?? [])), static fn (int $id) => $id > 0)));
    }

    /** LF-1913: receipts that name none of these real-estate processes. Unreadable ones go (fail closed). */
    public function withoutRealEstate(#[SensitiveParameter] array $receipts, array $realEstateIds): array
    {
        $realEstateIds = array_map('intval', $realEstateIds);

        return array_values(array_filter($receipts, function ($receipt) use ($realEstateIds): bool {
            try {
                $payload = json_decode(Crypt::decryptString($receipt), true, flags: JSON_THROW_ON_ERROR);

                return array_intersect(array_map('intval', $payload['real_estate_ids'] ?? []), $realEstateIds) === [];
            } catch (\Throwable) {
                return false;
            }
        }));
    }

    /** LF-1913: the plain index kept next to tool_lead_ids, so a purge finds messages without decrypting. */
    public function realEstateIds(#[SensitiveParameter] array $receipts): array
    {
        $ids = [];
        foreach ($receipts as $receipt) {
            try {
                $payload = json_decode(Crypt::decryptString($receipt), true, flags: JSON_THROW_ON_ERROR);
                $ids = array_merge($ids, $payload['real_estate_ids'] ?? []);
            } catch (\Throwable) {
                // As leadIds(): fail-closed elsewhere.
            }
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    public function leadIds(#[SensitiveParameter] array $receipts): array
    {
        $ids = [];
        foreach ($receipts as $receipt) {
            try {
                $payload = json_decode(Crypt::decryptString($receipt), true, flags: JSON_THROW_ON_ERROR);
                $ids = array_merge($ids, $payload['lead_ids'] ?? []);
            } catch (\Throwable) {
                // Invalid receipts remain fail-closed in valid(), without
                // preventing cleanup of independently discoverable sources.
            }
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * Processes whose locks valid() may need. Replaying a process preview or
     * read takes the process lock (MidaFragmentStore::snapshot), and the lock
     * hierarchy is processes before users. Callers that validate receipts under
     * a user lock must therefore take these process locks first.
     */
    public function processIds(#[SensitiveParameter] array $receipts): array
    {
        $ids = [];
        foreach ($receipts as $receipt) {
            try {
                $payload = json_decode(Crypt::decryptString((string) $receipt), true, flags: JSON_THROW_ON_ERROR);
                $ids = array_merge($ids, $payload['process_ids'] ?? []);
            } catch (\Throwable) {
                // An unreadable receipt stays fail-closed in valid().
            }
        }

        return array_values(array_unique(array_filter(array_map('intval', $ids), static fn ($id) => $id > 0)));
    }

    /** The same, for every receipt stored in a message's metadata. */
    public function metadataProcessIds(#[SensitiveParameter] array $metadata): array
    {
        return $this->processIds($this->receipts($metadata));
    }

    public function valid(#[SensitiveParameter] array $receipts, User $user): bool
    {
        foreach ($receipts as $receipt) {
            try {
                $payload = json_decode(Crypt::decryptString($receipt), true, flags: JSON_THROW_ON_ERROR);
                $registry = app(MidaToolRegistry::class);
                $store = app(MidaFragmentStore::class);
                $processIds = array_map('intval', $payload['process_ids'] ?? []);
                if ((int) ($payload['owner'] ?? 0) !== (int) $user->id
                    || ! hash_equals($payload['role'], MidaProvenance::roleFingerprint($user))
                    || ! $registry->mayUseTool($payload['tool'], $user)
                    || ($processIds !== [] && $store->withdrawnProcessIds($processIds) !== [])
                    || array_intersect(array_map('intval', $payload['lead_ids'] ?? []), $store->pendingWithdrawalLeadIds()) !== []
                    || in_array(hash('sha256', $receipt), $store->pendingWithdrawalReceiptHashes(), true)
                    || ! $this->sourceCurrent($payload, $user)) {
                    return false;
                }
            } catch (\Throwable) {
                return false;
            }
        }

        return true;
    }

    /**
     * Discover private search arguments even when their query found no record.
     *
     * $terms are the people's full names; $exactTerms (the process numbers)
     * match on their own. LF-101119: a name is not unique, so with the
     * people's $identifiers (NIF, email, phone) a receipt whose arguments
     * carry an email or a 9-digit number and NONE of them is one of these
     * people's is a homonym's (someone else's client) and stays. Arguments
     * with the name alone are still erased: there is nothing to tell them
     * apart, and an erasure that misses the person is the worse mistake.
     */
    public function argumentPurgePlan(#[SensitiveParameter] array $terms, #[SensitiveParameter] array $identifiers = [], #[SensitiveParameter] array $exactTerms = []): array
    {
        $clean = static fn (array $values) => array_values(array_filter(array_map(static fn ($term) => trim((string) $term), $values)));
        $terms = $clean($terms);
        $exactTerms = $clean($exactTerms);
        $known = self::identifierSet($identifiers);
        $ids = [];
        $hashes = [];
        if ($terms === [] && $exactTerms === []) {
            return ['argument_message_ids' => [], 'argument_receipts' => []];
        }
        MidaPrivateQueries::run(function () use ($terms, $exactTerms, $known, &$ids, &$hashes): void {
            DB::table('mida_messages')->whereNotNull('tool_calls')->orderBy('id')->chunkById(100, function ($messages) use ($terms, $exactTerms, $known, &$ids, &$hashes): void {
                foreach ($messages as $message) {
                    $metadata = json_decode((string) $message->tool_calls, true) ?: [];
                    foreach ($this->receipts($metadata) as $receipt) {
                        try {
                            $payload = json_decode(Crypt::decryptString($receipt), true, flags: JSON_THROW_ON_ERROR);
                            if (! empty($payload['process_ids']) || ! empty($payload['lead_ids']) || empty($payload['args'])) {
                                continue;
                            }
                            $arguments = json_encode($payload['args'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                            if (self::mentions($arguments, $exactTerms)
                                || (self::mentions($arguments, $terms) && ! self::carriesOnlyOthersIdentifiers($arguments, $known))) {
                                $ids[] = (int) $message->id;
                                $hashes[] = hash('sha256', $receipt);
                            }
                        } catch (\Throwable) {
                            // An unreadable receipt remains unusable; never log its bytes.
                        }
                    }
                }
            });
        });

        return ['argument_message_ids' => array_values(array_unique($ids)), 'argument_receipts' => array_values(array_unique($hashes))];
    }

    /** @param array<int, string> $terms */
    private static function mentions(string $arguments, array $terms): bool
    {
        foreach ($terms as $term) {
            if (preg_match('/(?<![\pL\pN])'.preg_quote($term, '/').'(?![\pL\pN])/iu', $arguments)) {
                return true;
            }
        }

        return false;
    }

    /**
     * LF-101119 — the emails (lower case) and 9-digit numbers (NIF or phone,
     * the last 9 digits so +351 and spacing do not matter) in a text.
     *
     * @return array<int, string>
     */
    private static function identifiersIn(string $text): array
    {
        preg_match_all('/[\pL\pN._%+-]+@[\pL\pN.-]+\.[\pL]{2,}/u', $text, $emails);
        // A run of digits, spaces, dots and dashes between digits: «912 345 678», «+351 912345678».
        preg_match_all('/(?<!\d)\d(?:[\d .-]*\d)?(?!\d)/', $text, $runs);
        $numbers = [];
        foreach ($runs[0] as $run) {
            $digits = preg_replace('/\D/', '', $run);
            if (strlen($digits) === 9 || (strlen($digits) === 12 && str_starts_with($digits, '351'))) {
                $numbers[] = substr($digits, -9);
            }
        }

        return array_values(array_unique(array_merge(array_map('mb_strtolower', $emails[0]), $numbers)));
    }

    /** @return array<int, string> the people's identifiers, normalised as identifiersIn() reads them */
    private static function identifierSet(array $identifiers): array
    {
        $set = [];
        foreach ($identifiers as $value) {
            $set = array_merge($set, self::identifiersIn(trim((string) $value)));
        }

        return array_values(array_unique($set));
    }

    /** The arguments name someone by email or number, and none of it is these people's: a homonym. */
    private static function carriesOnlyOthersIdentifiers(string $arguments, array $known): bool
    {
        if ($known === []) {
            return false;
        }
        $carried = self::identifiersIn($arguments);

        return $carried !== [] && array_intersect($carried, $known) === [];
    }

    /** Find copies committed after discovery without persisting private arguments. */
    public function argumentMessageIdsForHashes(array $receiptHashes): array
    {
        if ($receiptHashes === []) {
            return [];
        }
        $ids = [];
        // Own uncommitted writes and committed copies from another owner both count.
        foreach ([DB::connection(), DB::connection('mida_lifecycle_gate')] as $connection) {
            $connection->table('mida_messages')->whereNotNull('tool_calls')->chunkById(100, function ($messages) use ($receiptHashes, &$ids): void {
                foreach ($messages as $message) {
                    $metadata = json_decode((string) $message->tool_calls, true) ?: [];
                    foreach ($this->receipts($metadata) as $receipt) {
                        if (in_array(hash('sha256', $receipt), $receiptHashes, true)) {
                            $ids[] = (int) $message->id;
                            break;
                        }
                    }
                }
            });
        }

        return array_values(array_unique($ids));
    }

    /** Erase only the matched ciphertext and the fragments derived from it. */
    public function purgeArguments(array $messageIds, array $receiptHashes): void
    {
        if ($messageIds === [] || $receiptHashes === []) {
            return;
        }
        $owners = DB::table('mida_messages')->join('mida_conversations', 'mida_conversations.id', '=', 'mida_messages.conversation_id')
            ->whereIn('mida_messages.id', $messageIds)->pluck('mida_conversations.user_id', 'mida_messages.id');
        foreach ($owners->groupBy(static fn ($owner) => (int) $owner)->sortKeys() as $owner => $unused) {
            app(MidaFragmentStore::class)->withOwnerLock((int) $owner, function () use ($owners, $owner, $messageIds, $receiptHashes): void {
                $ownedIds = $owners->filter(static fn ($id) => (int) $id === (int) $owner)->keys()->all();
                foreach (DB::table('mida_messages')->whereIn('id', array_intersect($messageIds, $ownedIds))->get() as $message) {
                    $metadata = json_decode((string) $message->tool_calls, true) ?: [];
                    $matches = static fn ($receipt) => is_string($receipt) && in_array(hash('sha256', $receipt), $receiptHashes, true);
                    if (array_filter($this->receipts($metadata), $matches) === []) {
                        continue;
                    }
                    if ($message->content_format !== 'fragments') {
                        DB::table('mida_messages')->where('id', $message->id)->update(['content' => 'Removido', 'tool_calls' => null]);

                        continue;
                    }
                    $positions = [];
                    foreach ($metadata['fragment_sources'] ?? [] as $position => $source) {
                        if (array_filter((array) ($source['tool_evidence'] ?? $metadata['tool_evidence'] ?? []), $matches) !== []) {
                            $positions[] = (int) $position;
                            $metadata['fragment_sources'][$position]['tool_evidence'] = [];
                        }
                    }
                    // Older messages without partition provenance are indivisible.
                    $parts = DB::table('mida_message_fragments')->where('message_id', $message->id);
                    if (empty($metadata['fragment_sources'])) {
                        $parts->update(['content' => null, 'state' => 'purged', 'updated_at' => now()]);
                    } elseif ($positions !== []) {
                        $parts->whereIn('position', $positions)->update(['content' => null, 'state' => 'purged', 'updated_at' => now()]);
                    }
                    $metadata['tool_evidence'] = array_values(array_filter((array) ($metadata['tool_evidence'] ?? []), static fn ($receipt) => ! $matches($receipt)));
                    $metadata['tool_lead_ids'] = $this->leadIds($metadata['tool_evidence']);
                    $metadata['tool_real_estate_ids'] = $this->realEstateIds($metadata['tool_evidence']);
                    DB::table('mida_messages')->where('id', $message->id)->update(['tool_calls' => json_encode($metadata, JSON_THROW_ON_ERROR)]);
                }
            });
        }
    }

    private function receipts(array $metadata): array
    {
        $receipts = (array) ($metadata['tool_evidence'] ?? []);
        foreach ($metadata['fragment_sources'] ?? [] as $source) {
            $receipts = array_merge($receipts, (array) ($source['tool_evidence'] ?? []));
        }

        return array_values(array_unique(array_filter($receipts, 'is_string')));
    }

    private function currentDigest(#[SensitiveParameter] array $payload, User $user): string
    {
        $tool = $payload['tool'];
        if ($payload['kind'] === 'row' && in_array($tool, ['list_leads', 'list_notifications'], true)) {
            return hash('sha256', json_encode(app(MidaToolRegistry::class)->evidenceReadRow($tool, $payload['row_id'], $user), JSON_THROW_ON_ERROR));
        }
        if ($payload['kind'] === 'manual' && $tool === 'search_user_manual') {
            // Invalidation is database-only: never call the paid embedder again.
            return $this->manualStamp();
        }
        if ($payload['kind'] === 'internal' && $tool === 'search_internal_docs') {
            return $this->internalStamp();
        }
        $registry = app(MidaToolRegistry::class);
        if ($payload['kind'] === 'read' && in_array($tool, self::READERS, true)) {
            return $this->digest($registry->execute($tool, $payload['args'], $user));
        }
        if ($payload['kind'] === 'preview' && $registry->isWriteTool($tool)
            && ($payload['args']['dry_run'] ?? null) === true) {
            return $this->digest($registry->execute($tool, $payload['args'], $user));
        }
        throw new \RuntimeException('Invalid MIDA source receipt.');
    }

    /**
     * The source still matches the receipt. A preview whose own confirmed write
     * changed it («de: média» became «alta») was consumed, not revoked: it also
     * matches the state that write produced (MidaWriteGate), and only that one.
     * Owner, role, tool, withdrawal and tombstone checks run before this.
     */
    private function sourceCurrent(#[SensitiveParameter] array $payload, User $user): bool
    {
        $registry = app(MidaToolRegistry::class);
        $consumed = null;
        if ($payload['kind'] === 'preview' && isset($payload['action_id'])) {
            $consumed = app(MidaWriteGate::class)->consumedAction((int) $payload['action_id'], (int) $payload['owner']);
        }
        $current = $this->currentDigest($payload, $user);
        if (! hash_equals($payload['digest'], $current)
            && ! ($consumed && is_string($consumed->consumed_digest) && hash_equals($consumed->consumed_digest, MidaWriteGate::keyed($current)))) {
            return false;
        }
        if (empty($payload['record'])) {
            return true;
        }
        $record = $registry->evidenceRecordDigest($payload['record'], $user);

        return $record !== null && (hash_equals($payload['record']['digest'], $record)
            || ($consumed && is_string($consumed->consumed_record) && hash_equals($consumed->consumed_record, MidaWriteGate::keyed($record))));
    }

    /** The comparable form of a tool result (ok + decoded content). */
    public function resultDigest(#[SensitiveParameter] array $result): string
    {
        return $this->digest($result);
    }

    private function digest(#[SensitiveParameter] array $result): string
    {
        return hash('sha256', json_encode(['ok' => $result['ok'], 'content' => json_decode($result['content'], true, flags: JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR));
    }
}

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
        // LF-1953 — validated by VISIBILITY_READERS, not by replay.
        'list_insurance_proposals',
    ];

    /**
     * LF-1953 (Francisco's review of #1643) — readers whose answer names
     * insurance clients but whose result churns all day (a «pendentes» list).
     * Replaying them on every reopen would erase the history each time a
     * status moves (the LF-1954 complaint). Their receipt instead keeps the
     * proposals it listed (`insurance_proposal_ids`) and stays valid while
     * the user still sees each of them with the same policyholder: lost access,
     * a deleted proposal or an RGPD-anonymised holder removes the answer.
     */
    private const VISIBILITY_READERS = ['list_insurance_proposals'];

    /** LF-1954 — the stamp version new manual receipts carry (see manualStamp()). */
    public const MANUAL_STAMP_VERSION = 2;

    /** LF-1954 — what a manual answer depends on: what the articles say and who may read them. */
    public const MANUAL_STAMP_COLUMNS = ['id', 'slug', 'title', 'category', 'feature_key', 'summary', 'body', 'is_general', 'include_in_mida', 'status'];

    /**
     * LF-1954 (André 23/11) — the manual as the user was shown it. Before, the
     * hash covered whole rows, chunks included: every deploy runs
     * `mida:ingest-manual` (docker/entrypoint.sh), which recreates every chunk
     * (new ids, embeddings, timestamps), so after each deploy every turn
     * answered from the manual failed its receipt on the next read and was
     * erased for good («Removido»: reopening a conversation lost its
     * messages). Chunks are derived from the articles, and timestamps, order
     * and authorship change nothing the user read. Article content, status
     * and roles still invalidate: those are what the receipt protects.
     */
    public function manualStamp(): string
    {
        return hash('sha256', json_encode([
            'v' => self::MANUAL_STAMP_VERSION,
            DB::table('manual_articles')->orderBy('id')->get(self::MANUAL_STAMP_COLUMNS)->all(),
            DB::table('manual_article_role')->orderBy('article_id')->orderBy('role_id')->get(['article_id', 'role_id'])->all(),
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
        // LF-1953: the insurance proposals whose client the answer may name, so
        // an insurance RGPD erasure finds this message (InsuranceRgpdErasure::midaPlan).
        $payload['insurance_proposal_ids'] = self::insuranceProposalIdsOf($result);
        if ($kind === 'manual') {
            $payload['stamp'] = self::MANUAL_STAMP_VERSION;
        }
        $payload['digest'] = match (true) {
            $kind === 'read' && in_array($tool, self::VISIBILITY_READERS, true) => $this->visibilityStamp($payload['insurance_proposal_ids'], $user),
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

    /** LF-1953: the insurance proposals a tool result declares (`insurance_proposal_ids`). */
    public static function insuranceProposalIdsOf(#[SensitiveParameter] array $result): array
    {
        return array_values(array_unique(array_filter(array_map('intval', (array) ($result['insurance_proposal_ids'] ?? [])), static fn (int $id) => $id > 0)));
    }

    /**
     * LF-1953: the messages whose receipts name this insurance proposal. An
     * erasure is rare, so it decrypts (as argumentPurgePlan does) instead of
     * keeping one more plain index in every metadata writer. Unreadable
     * receipts are skipped here; valid() already fails them closed.
     *
     * @return list<int>
     */
    public function messageIdsForInsuranceProposal(int $proposalId): array
    {
        $ids = [];
        MidaPrivateQueries::run(function () use ($proposalId, &$ids): void {
            DB::table('mida_messages')->whereNotNull('tool_calls')->orderBy('id')->chunkById(100, function ($messages) use ($proposalId, &$ids): void {
                foreach ($messages as $message) {
                    foreach ($this->receipts((array) json_decode((string) $message->tool_calls, true)) as $receipt) {
                        try {
                            $payload = json_decode(Crypt::decryptString($receipt), true, flags: JSON_THROW_ON_ERROR);
                        } catch (\Throwable) {
                            continue;
                        }
                        if (in_array($proposalId, array_map('intval', $payload['insurance_proposal_ids'] ?? []), true)) {
                            $ids[] = (int) $message->id;
                            break;
                        }
                    }
                }
            });
        });

        return $ids;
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
     * match on their own. LF-101119: a name is not unique, but a call is kept
     * as a namesake's ONLY on positive proof: every mention of the name is the
     * whole value of a `*name` argument whose own group (`owner_name` →
     * `owner_nif`/`owner_taxpayer_number`/`owner_email`/`owner_phone`,
     * bare `name` → `nif`/`email`/`phone`) carries a NIF that is not
     * theirs, and none of these people's identifiers appears anywhere in the
     * call. Free text, other keys' numbers, a group with only a phone/email,
     * or no known identifiers at all: erased. An erasure
     * that misses the person is the worse mistake.
     *
     * LF-101144: $personNifs = each person's own NIFs (current AND historical:
     * consent, stored plan), one list per person, [] when none is on file. A
     * group's NIF proves «another person» only when EVERY person has a known
     * NIF and the group's is none of them; a person without a NIF, or a NIF
     * since corrected, leaves the call erased.
     *
     * @param  list<list<string|null>>  $personNifs
     */
    public function argumentPurgePlan(#[SensitiveParameter] array $terms, #[SensitiveParameter] array $identifiers = [], #[SensitiveParameter] array $exactTerms = [], #[SensitiveParameter] array $personNifs = []): array
    {
        $clean = static fn (array $values) => array_values(array_filter(array_map(static fn ($term) => trim((string) $term), $values)));
        $terms = $clean($terms);
        $exactTerms = $clean($exactTerms);
        $nifsPerPerson = array_map(static fn ($nifs) => self::identifierSet((array) $nifs), $personNifs);
        // Every person's NIF known, or no NIF proves anything (fail closed).
        $everyNifKnown = $nifsPerPerson !== [] && ! in_array([], $nifsPerPerson, true);
        $known = self::identifierSet(array_merge($identifiers, ...array_values($nifsPerPerson)));
        if (! $everyNifKnown) {
            $known = [];
        }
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
                        } catch (\Throwable) {
                            // An unreadable receipt remains unusable; never log its bytes.
                            continue;
                        }
                        try {
                            if (! empty($payload['process_ids']) || ! empty($payload['lead_ids']) || empty($payload['args'])) {
                                continue;
                            }
                            $arguments = json_encode($payload['args'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                            $erase = self::mentions($arguments, $exactTerms)
                                || (self::mentions($arguments, $terms) && ! self::provenNamesake($payload['args'], $arguments, $terms, $known));
                        } catch (\Throwable) {
                            // LF-101119: a readable payload that could not be judged is erased (fail closed).
                            $erase = true;
                        }
                        if ($erase) {
                            $ids[] = (int) $message->id;
                            $hashes[] = hash('sha256', $receipt);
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

    /** LF-101119 — the keys of a `<prefix>name` argument's own group that tell a person apart. */
    private const IDENTIFIER_KEYS = ['nif', 'taxpayer_number', 'email', 'phone', 'phone_number'];

    /** LF-101119 — of those, the keys whose different value proves another person. */
    private const NIF_KEYS = ['nif', 'taxpayer_number'];

    /**
     * LF-101119 — one identifier normalised: an email in lower case, or a
     * phone/NIF as its 9 digits (+351, 00351 and spacing dropped). Anything
     * else is not an identifier (null).
     */
    private static function normaliseIdentifier(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }
        $value = trim((string) $value);
        if (preg_match('/^[\pL\pN._%+-]+@[\pL\pN.-]+\.[\pL]{2,}$/u', $value)) {
            return mb_strtolower($value);
        }
        if (! preg_match('/^\+?[\d .()-]+$/', $value)) {
            return null;
        }
        $digits = preg_replace('/\D/', '', $value);
        if (strlen($digits) === 14 && str_starts_with($digits, '00351')) {
            $digits = substr($digits, 5);
        } elseif (strlen($digits) === 12 && str_starts_with($digits, '351')) {
            $digits = substr($digits, 3);
        }

        return strlen($digits) === 9 ? $digits : null;
    }

    /**
     * LF-101119 — every email and 9-digit number (NIF or phone; +351/00351
     * and spacing dropped) anywhere in a text, normalised as
     * normaliseIdentifier() reads them.
     *
     * @return array<int, string>
     */
    private static function identifiersIn(string $text): array
    {
        preg_match_all('/[\pL\pN._%+-]+@[\pL\pN.-]+\.[\pL]{2,}/u', $text, $emails);
        preg_match_all('/(?<!\d)\+?\d(?:[\d .-]*\d)?(?!\d)/', $text, $runs);
        $found = array_map('mb_strtolower', $emails[0]);
        foreach ($runs[0] as $run) {
            if (($id = self::normaliseIdentifier($run)) !== null) {
                $found[] = $id;
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * LF-101119 — does the text carry any of these identifiers? Substring
     * match, so a known number glued to another digit («298765432 2») or an
     * email inside a longer token still counts (a1 delta LOW, t3z). Erring
     * towards true only erases more.
     *
     * @param array<int, string> $known
     */
    private static function carriesAnyOf(string $text, array $known): bool
    {
        if (array_intersect(self::identifiersIn($text), $known) !== []) {
            return true;
        }
        $lower = mb_strtolower($text);
        preg_match_all('/\d(?:[\d .()+-]*\d)?/', $text, $runs);
        $digitRuns = array_map(static fn ($run) => preg_replace('/\D/', '', $run), $runs[0]);
        foreach ($known as $id) {
            if (str_contains($id, '@')) {
                if (str_contains($lower, $id)) {
                    return true;
                }

                continue;
            }
            foreach ($digitRuns as $digits) {
                if (str_contains($digits, $id)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return array<int, string> the people's identifiers, normalised */
    private static function identifierSet(array $identifiers): array
    {
        return array_values(array_unique(array_filter(array_map(self::normaliseIdentifier(...), $identifiers))));
    }

    /**
     * LF-101119 — true only when every mention of the names in the arguments
     * is the whole value of a `*name` key whose group carries identifiers,
     * none of them these people's. Any other mention (free text, a key,
     * part of a longer value) leaves it unproven.
     *
     * @param array<int, string> $terms
     * @param array<int, string> $known
     */
    private static function provenNamesake(array $args, string $encoded, array $terms, array $known): bool
    {
        // Any of these people's own identifiers anywhere in the call (another
        // key, free text) vetoes the proof (a2 delta LOW, t3y).
        if ($known === [] || self::carriesAnyOf($encoded, $known)) {
            return false;
        }
        $proven = 0;
        $ok = true;
        $walk = function (array $level) use (&$walk, $terms, $known, &$proven, &$ok): void {
            foreach ($level as $key => $value) {
                if (self::mentions((string) $key, $terms)) {
                    $ok = false;

                    return;
                }
                if (is_array($value)) {
                    $walk($value);
                    if (! $ok) {
                        return;
                    }

                    continue;
                }
                if (! is_string($value) || ! self::mentions($value, $terms)) {
                    continue;
                }
                $whole = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value)));
                $isName = in_array($whole, array_map(static fn ($t) => mb_strtolower(preg_replace('/\s+/u', ' ', $t)), $terms), true);
                if (! $isName || ! is_string($key) || ! preg_match('/^(.*?)(name|nome)$/i', $key, $m)) {
                    $ok = false;

                    return;
                }
                $group = [];
                $nifs = [];
                foreach (self::IDENTIFIER_KEYS as $suffix) {
                    if (array_key_exists($m[1].$suffix, $level) && ($id = self::normaliseIdentifier($level[$m[1].$suffix])) !== null) {
                        $group[] = $id;
                        if (in_array($suffix, self::NIF_KEYS, true)) {
                            $nifs[] = $id;
                        }
                    }
                }
                // Only a different NIF proves another person; a second phone
                // or email can be the same person's (a1 delta LOW, t3z).
                if ($nifs === [] || array_intersect($group, $known) !== []) {
                    $ok = false;

                    return;
                }
                $proven++;
            }
        };
        $walk($args);

        return $ok && $proven > 0;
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
            // LF-1954 — a receipt from before the stamp v2 hashed the chunks,
            // which the deploy that ships v2 recreates anyway: it could never
            // match again, and failing it would erase that history on its
            // next read. Owner, role fingerprint, tool permission and
            // withdrawals were checked before this; only the article
            // content/roles comparison is skipped for those old receipts.
            if ((int) ($payload['stamp'] ?? 1) < self::MANUAL_STAMP_VERSION) {
                return $payload['digest'];
            }

            // Invalidation is database-only: never call the paid embedder again.
            return $this->manualStamp();
        }
        if ($payload['kind'] === 'internal' && $tool === 'search_internal_docs') {
            return $this->internalStamp();
        }
        if ($payload['kind'] === 'read' && in_array($tool, self::VISIBILITY_READERS, true)) {
            return $this->visibilityStamp(array_map('intval', $payload['insurance_proposal_ids'] ?? []), $user);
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

    /**
     * LF-1953: which of these insurance proposals the user still sees in «Rever
     * Propostas», each with its current policyholder name. Hashed, never stored.
     */
    private function visibilityStamp(array $proposalIds, User $user): string
    {
        $proposalIds = array_values(array_unique(array_map('intval', $proposalIds)));
        sort($proposalIds);
        $visible = $proposalIds === [] ? [] : \App\Support\ReviewProposalsAccess::visibleProposalsQuery($user)
            ->whereIn('proposals.id', $proposalIds)
            ->with(['insuranceProposal:id,proposal_id', 'insuranceProposal.policyHolder:id,insurance_proposal_id,name'])
            ->get(['proposals.id'])
            ->mapWithKeys(fn ($p) => [(int) $p->id => (string) $p->insuranceProposal?->policyHolder?->name])
            ->sortKeys()->all();

        return hash('sha256', json_encode(['v' => 1, 'listed' => $proposalIds, 'visible' => $visible], JSON_THROW_ON_ERROR));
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

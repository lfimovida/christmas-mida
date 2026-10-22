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
        'get_academy_progress', 'list_upcoming_trainings',
    ];

    public function manualStamp(): string
    {
        return hash('sha256', json_encode([
            DB::table('manual_articles')->orderBy('id')->get()->all(),
            DB::table('manual_article_chunks')->orderBy('id')->get()->all(),
            DB::table('manual_article_role')->orderBy('article_id')->orderBy('role_id')->get()->all(),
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
        $payload['digest'] = match (true) {
            $kind === 'read', $kind === 'preview' && $wasPreview => $this->digest($result),
            $kind === 'manual' => $manualStamp ?? throw new \RuntimeException('O contexto da Mida deixou de estar disponível.'),
            default => $this->currentDigest($payload, $user),
        };
        $decoded = json_decode($result['content'], true);
        $payload['lead_ids'] = $tool === 'list_leads' ? array_map('intval', array_column($decoded['leads'] ?? [], 'id'))
            : (isset(MidaToolRegistry::LEAD_ARGUMENT[$tool]) || $tool === 'create_lead'
                ? array_values(array_filter([(int) ($decoded['lead_id'] ?? $args['lead_id'] ?? 0)])) : []);
        if ($kind === 'preview') {
            $payload['record'] = $registry->evidenceRecord($tool, $args, is_array($decoded) ? $decoded : [], $user);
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
            'process_ids' => array_map('intval', $processIds), 'lead_ids' => $tool === 'list_leads' ? [(int) $row['id']] : [],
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

    public function valid(#[SensitiveParameter] array $receipts, User $user): bool
    {
        foreach ($receipts as $receipt) {
            try {
                $payload = json_decode(Crypt::decryptString($receipt), true, flags: JSON_THROW_ON_ERROR);
                $registry = app(MidaToolRegistry::class);
                if ((int) ($payload['owner'] ?? 0) !== (int) $user->id
                    || ! hash_equals($payload['role'], MidaProvenance::roleFingerprint($user))
                    || ! $registry->mayUseTool($payload['tool'], $user)
                    || ! hash_equals($payload['digest'], $this->currentDigest($payload, $user))) {
                    return false;
                }
                if (! empty($payload['record']) && ! $registry->evidenceRecordValid($payload['record'], $user)) {
                    return false;
                }
            } catch (\Throwable) {
                return false;
            }
        }

        return true;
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

    private function digest(#[SensitiveParameter] array $result): string
    {
        return hash('sha256', json_encode(['ok' => $result['ok'], 'content' => json_decode($result['content'], true, flags: JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR));
    }
}

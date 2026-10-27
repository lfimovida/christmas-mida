<?php

namespace App\Services\Mida;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * Server-side confirmation for Mida write tools.
 *
 * The model alone used to decide when to call a write tool with dry_run=false,
 * so a prompt injection or a misbehaving model could write without the user
 * ever seeing a preview. A write now executes only by consuming a preview that:
 *  - this chat issued and delivered to the same user in the same conversation,
 *    in an earlier turn (a preview and its write never share a turn);
 *  - is bound to the same tool and the same arguments (keyed hash);
 *  - has not expired (TTL) and was not consumed (conditional update, in the
 *    same transaction as the write: a double confirm or a retry writes once);
 *  - still describes the source: access, withdrawal and process state are
 *    re-validated by replaying the preview and comparing it with what was shown;
 *  - is confirmed by the user's own message in the current turn.
 *
 * remember/forget are not write tools here. They act only on the requesting
 * user's own preferences, never on customer data: remember is refused whenever
 * the prompt carries process data or tool results (MidaChatService), and
 * forget is an erasure path, which must never wait for a confirmation.
 */
final class MidaWriteGate
{
    public const TTL_MINUTES = 10;

    public const NO_PREVIEW = 'Esta ação não foi executada: a Mida só grava depois de mostrar uma pré-visualização (dry_run=true) ao utilizador nesta conversa e de ele a confirmar. Faça primeiro a pré-visualização e peça confirmação.';

    public const CHANGED_ARGUMENTS = 'Esta ação não foi executada: os dados não correspondem à pré-visualização que o utilizador confirmou. Mostre uma nova pré-visualização com estes dados e peça confirmação.';

    public const EXPIRED = 'Esta ação não foi executada: a pré-visualização expirou. Mostre uma nova pré-visualização e peça confirmação.';

    public const NOT_CONFIRMED = 'Esta ação não foi executada: o utilizador ainda não a confirmou. Mostre a pré-visualização e peça-lhe que confirme (por exemplo, «sim, confirmo»).';

    public const SOURCE_CHANGED = 'Esta ação não foi executada: a informação do registo mudou desde a pré-visualização ou deixou de estar disponível. Mostre uma nova pré-visualização e peça confirmação.';

    public const ALREADY_USED = 'Esta ação não foi executada outra vez: essa confirmação já foi usada.';

    /** Arguments that carry the decision, independent of order and dry_run. */
    public static function argumentsHash(string $tool, #[SensitiveParameter] array $args): string
    {
        $args = array_filter($args, static fn ($key) => ! is_string($key) || (! str_starts_with($key, '_') && $key !== 'dry_run'), ARRAY_FILTER_USE_KEY);
        $canonical = static function (array $value) use (&$canonical): array {
            ksort($value);
            foreach ($value as $key => $item) {
                if (is_array($item)) {
                    $value[$key] = $canonical($item);
                }
            }

            return $value;
        };

        return hash_hmac('sha256', json_encode([$tool, $canonical($args)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    /** Record a successful preview; returns null when the result is not a preview. */
    public function issue(string $tool, #[SensitiveParameter] array $args, #[SensitiveParameter] array $result, User $user, ?int $conversationId): ?int
    {
        $decoded = json_decode((string) ($result['content'] ?? ''), true);
        if (! $this->available() || $conversationId === null || ! ($result['ok'] ?? false) || ! is_array($decoded) || ($decoded['dry_run'] ?? null) !== true) {
            return null;
        }
        // Unconsumed previews have no use one day after expiring.
        DB::table('mida_write_actions')->whereNull('consumed_at')->where('expires_at', '<', now()->subDay())->delete();

        return (int) DB::table('mida_write_actions')->insertGetId([
            'user_id' => (int) $user->id,
            'conversation_id' => $conversationId,
            'tool' => $tool,
            'args_hash' => self::argumentsHash($tool, $args),
            'preview_digest' => app(MidaToolEvidence::class)->resultDigest($result),
            'process_ids' => json_encode(array_values(array_map('intval', array_keys($result['process_versions'] ?? [])))),
            'lead_ids' => json_encode(self::leadIds($tool, $args, $decoded)),
            'expires_at' => now()->addMinutes(self::TTL_MINUTES),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** The preview reached the user: the answer that carried it was persisted and is visible. */
    public function markPresented(array $actionIds, int $messageId, User $user, int $conversationId): void
    {
        if ($actionIds === [] || ! $this->available()) {
            return;
        }
        DB::table('mida_write_actions')->whereIn('id', array_map('intval', $actionIds))
            ->where('user_id', (int) $user->id)->where('conversation_id', $conversationId)
            ->whereNull('presented_at')->whereNull('consumed_at')
            ->update(['presented_at' => now(), 'presented_message_id' => $messageId, 'updated_at' => now()]);
    }

    /**
     * Find the preview this write confirms and re-validate it.
     *
     * @return object|string the action row, or the refusal shown to the model
     */
    public function authorize(string $tool, #[SensitiveParameter] array $args, User $user, ?int $conversationId, #[SensitiveParameter] ?string $userText): object|string
    {
        // Without the table (an unmigrated or source-free harness) nothing can
        // be confirmed: fail closed.
        if ($conversationId === null || ! $this->available()) {
            return self::NO_PREVIEW;
        }
        $base = fn () => DB::table('mida_write_actions')->where('user_id', (int) $user->id)
            ->where('conversation_id', $conversationId)->where('tool', $tool)
            ->whereNotNull('presented_at')->whereNull('consumed_at');
        $hash = self::argumentsHash($tool, $args);
        $action = $base()->where('args_hash', $hash)->where('expires_at', '>', now())->orderByDesc('id')->first();
        if (! $action) {
            if ($base()->where('args_hash', $hash)->exists()) {
                return self::EXPIRED;
            }
            if ($base()->where('expires_at', '>', now())->exists()) {
                return self::CHANGED_ARGUMENTS;
            }
            if (DB::table('mida_write_actions')->where('user_id', (int) $user->id)->where('conversation_id', $conversationId)
                ->where('tool', $tool)->where('args_hash', $hash)->whereNotNull('consumed_at')->exists()) {
                return self::ALREADY_USED;
            }

            return self::NO_PREVIEW;
        }
        if ($userText === null || ! MidaProvenance::isConfirmation($userText)) {
            return self::NOT_CONFIRMED;
        }
        $store = app(MidaFragmentStore::class);
        $processIds = array_map('intval', json_decode($action->process_ids, true) ?: []);
        $leadIds = array_map('intval', json_decode($action->lead_ids, true) ?: []);
        if (($processIds !== [] && $store->withdrawnProcessIds($processIds) !== [])
            || array_intersect($leadIds, $store->pendingWithdrawalLeadIds()) !== []) {
            return self::SOURCE_CHANGED;
        }
        // Access, consent and the state the user saw are all in the preview.
        $replay = app(MidaToolRegistry::class)->execute($tool, ['dry_run' => true] + $args, $user);
        if (! ($replay['ok'] ?? false) || ! hash_equals($action->preview_digest, app(MidaToolEvidence::class)->resultDigest($replay))) {
            return self::SOURCE_CHANGED;
        }

        return $action;
    }

    private ?bool $available = null;

    private function available(): bool
    {
        return $this->available ??= \Illuminate\Support\Facades\Schema::hasTable('mida_write_actions');
    }

    /** Atomic: only one caller can consume a given preview. Call inside the write's transaction. */
    public function consume(object $action): bool
    {
        return DB::table('mida_write_actions')->where('id', $action->id)->whereNull('consumed_at')
            ->where('expires_at', '>', now())->update(['consumed_at' => now(), 'updated_at' => now()]) === 1;
    }

    /** What the source looks like after the write, for the consumed preview receipt. */
    public function recordConsumedState(object $action, ?string $digest, ?string $record): void
    {
        DB::table('mida_write_actions')->where('id', $action->id)->whereNotNull('consumed_at')
            ->update(['consumed_digest' => $digest, 'consumed_record' => $record, 'updated_at' => now()]);
    }

    /** A preview receipt whose own confirmed write changed the source it showed. */
    public function consumedAction(int $actionId, int $ownerId): ?object
    {
        if (! $this->available()) {
            return null;
        }

        return DB::table('mida_write_actions')->where('id', $actionId)->where('user_id', $ownerId)
            ->whereNotNull('consumed_at')->first();
    }

    private static function leadIds(string $tool, array $args, array $decoded): array
    {
        if (! isset(MidaToolRegistry::LEAD_ARGUMENT[$tool])) {
            return [];
        }

        return array_values(array_filter([(int) ($decoded['lead_id'] ?? $args['lead_id'] ?? 0)]));
    }
}

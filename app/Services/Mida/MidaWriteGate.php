<?php

namespace App\Services\Mida;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use SensitiveParameter;

/**
 * Server-side confirmation for Mida write tools.
 *
 * The model alone used to decide when to call a write tool with dry_run=false,
 * so a prompt injection or a misbehaving model could write without the user
 * ever seeing a preview. A write now executes only by consuming a preview that:
 *  - this chat issued and delivered to the same user in the same conversation,
 *    in an earlier turn (a preview and its write never share a turn). The
 *    server renders the action (tool, target, fields, reference M-XXXX) into
 *    the answer itself, and a preview counts as delivered only when that exact
 *    block is in the answer the user sees, whatever the model wrote;
 *  - is the action the user chose: the reference they typed, or else the one
 *    action presented in the immediately previous answer. The model's
 *    arguments never pick it. Any user message that is not a confirmation
 *    cancels every pending action of the conversation («não», a new topic),
 *    and a newer preview of the same tool supersedes the older one;
 *  - is bound to the same tool and the same arguments (keyed hash);
 *  - has not expired (TTL) and was not consumed (conditional update, in the
 *    same transaction as the write: a double confirm or a retry writes once);
 *  - still describes the source: access, withdrawal and process state are
 *    re-validated by replaying the preview and comparing it with what was shown;
 *  - is confirmed by the user's own, unambiguous message in the current turn
 *    (MidaConfirmation: no negation, condition or other request).
 *
 * The table must be InnoDB: consumption rolls back with a failed write. On
 * MyISAM the conditional UPDATE is still atomic per statement (table lock),
 * but a rollback is silently ignored, so every write is refused there.
 *
 * remember/forget are not write tools here. They act only on the requesting
 * user's own preferences, never on customer data: remember is refused whenever
 * the prompt carries process data, tool results or untrusted tool content
 * (MidaChatService), and forget is an erasure path, which never waits for a
 * confirmation.
 */
final class MidaWriteGate
{
    public const TTL_MINUTES = 10;

    public const NO_PREVIEW = 'Esta ação não foi executada: a Mida só grava depois de mostrar uma pré-visualização (dry_run=true) ao utilizador nesta conversa e de ele a confirmar. Faça primeiro a pré-visualização e peça confirmação.';

    public const CHANGED_ARGUMENTS = 'Esta ação não foi executada: os dados não correspondem à pré-visualização que o utilizador confirmou. Mostre uma nova pré-visualização com estes dados e peça confirmação.';

    public const EXPIRED = 'Esta ação não foi executada: a pré-visualização expirou. Mostre uma nova pré-visualização e peça confirmação.';

    public const NOT_CONFIRMED = 'Esta ação não foi executada: o utilizador ainda não a confirmou de forma inequívoca. Peça-lhe que confirme só a ação apresentada (por exemplo, «confirmo M-XXXX»), sem outras condições ou pedidos.';

    public const SOURCE_CHANGED = 'Esta ação não foi executada: a informação do registo mudou desde a pré-visualização ou deixou de estar disponível. Mostre uma nova pré-visualização e peça confirmação.';

    public const ALREADY_USED = 'Esta ação não foi executada outra vez: essa confirmação já foi usada.';

    public const AMBIGUOUS = 'Esta ação não foi executada: há várias ações por confirmar. Peça ao utilizador que confirme uma de cada vez, indicando a referência (por exemplo, «confirmo M-XXXX»).';

    public const NOT_CHOSEN = 'Esta ação não foi executada: não é a ação que o utilizador confirmou. Execute apenas a ação confirmada, ou mostre uma nova pré-visualização e peça confirmação.';

    public const SUPERSEDED = 'Esta ação não foi executada: deixou de estar pendente (o utilizador recusou-a, mudou de assunto ou foi substituída por uma pré-visualização mais recente). Só a execute se o utilizador a voltar a pedir: mostre uma nova pré-visualização e peça confirmação.';

    public const STALE = 'Esta ação não foi executada: o registo foi alterado entretanto e já não está como na pré-visualização. Mostre uma nova pré-visualização e peça confirmação.';

    /** What the user reads when a confirmed write was refused as STALE and the turn cannot go on. */
    public const STALE_PUBLIC = 'O registo mudou entretanto e nada foi alterado. Peça-me uma nova pré-visualização.';

    public const BUSY = 'Esta ação não foi executada: o registo está a ser alterado neste momento (por exemplo, por uma retirada de consentimento). Tente novamente dentro de instantes.';

    public const NOT_VISIBLE ='Esta ação não foi executada: a pré-visualização já não está visível para o utilizador. Mostre uma nova pré-visualização e peça confirmação.';

    public const REFERENCE_REQUIRED = 'Esta ação não foi executada: um «sim» não executa ações. Peça ao utilizador que toque em «Confirmar» na ação ou escreva «confirmo M-XXXX».';

    public const VOICE_NOT_ACCEPTED = 'Esta ação não foi executada: uma confirmação por voz não executa ações. Peça ao utilizador que toque em «Confirmar» na ação ou escreva «confirmo M-XXXX».';

    public const UNAVAILABLE ='Esta ação não está disponível neste momento: o registo de confirmações da Mida não está configurado. Use a respetiva área da plataforma.';

    /** Unambiguous characters for the short action reference. */
    private const REFERENCE_ALPHABET = 'ACDEFHJKLMNPRTUVWXY34679';

    /** mida_write_action_targets.kind for a real-estate process (LF-1913; the column is string(16)). */
    public const TARGET_REAL_ESTATE = 'real_estate';

    private const TITLES = [
        'add_process_note' => 'Adicionar nota ao processo',
        'decide_real_estate_offer' => 'Decidir uma proposta de compra no processo de Imobiliário',
        'create_real_estate_process' => 'Criar processo de Imobiliário',
        'request_real_estate_property_documents' => 'Pedir os documentos do imóvel ao proprietário (Imobiliário)',
        'remind_real_estate_owner' => 'Enviar agora o lembrete ao proprietário (Imobiliário)',
        'update_real_estate_priority' => 'Mudar a prioridade do processo de Imobiliário',
        'update_real_estate_pending_side' => 'Mudar a pendência do processo de Imobiliário',
        'send_real_estate_offers_to_owner' => 'Enviar as propostas ao proprietário para escolher (Imobiliário)',
        'manage_real_estate_offer_link' => 'Abrir ou fechar o link de propostas dos compradores (Imobiliário)',
        'send_real_estate_rgpd' => 'Enviar o pedido RGPD ao proprietário (Imobiliário)',
        'add_real_estate_offer' => 'Registar proposta de compra no processo de Imobiliário',
        'create_house' => 'Criar imóvel (rascunho)',
        'add_real_estate_note' => 'Adicionar nota ao processo de Imobiliário',
        'update_process_priority' => 'Alterar a prioridade do processo',
        'update_process_stage' => 'Alterar a etapa do processo',
        'assign_process' => 'Atribuir o processo',
        'cancel_policy' => 'Anular a apólice',
        'reactivate_policy' => 'Reativar a apólice',
        'add_lead_note' => 'Adicionar nota à lead',
        'mark_notification_read' => 'Marcar notificações como lidas',
        'create_credit_process' => 'Criar processo de crédito',
        'update_process_funding_details' => 'Alterar os dados do financiamento',
        'update_process_pending_side' => 'Alterar o lado pendente do processo',
        'add_process_account_holder' => 'Adicionar titular ao processo',
        'update_process_credit_manager' => 'Alterar a gestora de crédito do processo',
        'create_lead' => 'Criar lead',
        'update_lead_status' => 'Alterar o estado da lead',
        'record_lead_contact_attempt' => 'Registar tentativa de contacto',
        'claim_lead' => 'Ficar com a lead',
        'convert_lead' => 'Converter a lead',
        'start_insurance_proposal' => 'Iniciar proposta de seguro',
    ];

    private const LABELS = [
        'process' => 'Processo', 'note' => 'Nota', 'from' => 'De', 'to' => 'Para', 'motivo' => 'Motivo',
        'atenção' => 'Atenção', 'assign_to' => 'Atribuir a', 'lead' => 'Lead', 'status' => 'Estado',
        'policy' => 'Apólice', 'name' => 'Nome', 'email' => 'Email', 'phone' => 'Telefone',
    ];

    private ?bool $available = null;

    private ?string $engine = null;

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

    /**
     * Digests of client-derived content (previews, blocks, post-write state)
     * are stored keyed with the APP_KEY, like the arguments: a plain SHA-256
     * of a short note or a process number is guessable.
     */
    public static function keyed(?string $digest): ?string
    {
        return $digest === null ? null : hash_hmac('sha256', 'mida-write-action:'.$digest, (string) config('app.key'));
    }

    /**
     * Record a successful preview.
     *
     * @return array{id: int, reference: string, block: string}|null null when the result is not a preview
     */
    public function issue(string $tool, #[SensitiveParameter] array $args, #[SensitiveParameter] array $result, User $user, ?int $conversationId): ?array
    {
        $decoded = json_decode((string) ($result['content'] ?? ''), true);
        if (! $this->available() || $conversationId === null || ! ($result['ok'] ?? false) || ! is_array($decoded) || ($decoded['dry_run'] ?? null) !== true) {
            return null;
        }
        $reference = $this->newReference($conversationId);
        $block = self::block($tool, $reference, is_array($decoded['preview'] ?? null) ? $decoded['preview'] : []);

        $processIds = array_values(array_map('intval', array_keys($result['process_versions'] ?? [])));
        $leadIds = self::leadIds($tool, $args, $decoded);
        $realEstateIds = MidaToolEvidence::realEstateIdsOf($result);
        $id = app(MidaFragmentStore::class)->withWriteLocks($processIds, $leadIds, fn () => DB::transaction(function () use ($user, $conversationId, $tool, $args, $result, $processIds, $leadIds, $realEstateIds, $reference, $block) {
            $id = (int) DB::table('mida_write_actions')->insertGetId([
            'user_id' => (int) $user->id,
            'conversation_id' => $conversationId,
            'tool' => $tool,
            'args_hash' => self::argumentsHash($tool, $args),
            'preview_digest' => self::keyed(app(MidaToolEvidence::class)->resultDigest($result)),
            'process_ids' => json_encode($processIds),
            'lead_ids' => json_encode($leadIds),
            'reference' => $reference,
            'record_digest' => self::recordDigest($tool, $args, $processIds, $leadIds),
            'block_hash' => self::keyed(hash('sha256', $block)),
            'expires_at' => now()->addMinutes(self::TTL_MINUTES),
            'created_at' => now(),
            'updated_at' => now(),
            ]);
            // Indexed targets: a withdrawal finds its rows without scanning.
            $targets = array_merge(array_map(fn ($pid) => ['action_id' => $id, 'kind' => 'process', 'target_id' => $pid], $processIds),
                array_map(fn ($lid) => ['action_id' => $id, 'kind' => 'lead', 'target_id' => $lid], $leadIds),
                // LF-1913: a real-estate withdrawal finds its pending and consumed confirmations.
                array_map(fn ($rid) => ['action_id' => $id, 'kind' => self::TARGET_REAL_ESTATE, 'target_id' => $rid], $realEstateIds));
            if ($targets !== []) {
                DB::table('mida_write_action_targets')->insert($targets);
            }

            return $id;
        }));
        // LF-1953 (Francisco's fran-int run, M-964J): only the arguments' hash is stored, so a
        // typed «confirmo M-XXXX» relied on the model rebuilding the call from the block, and a
        // block without the record id (one notification: type + date) cannot give it back.
        // The exact call is kept, encrypted, for the preview's life (confirmationHint()).
        Cache::put(self::ARGS_KEY.$id, Crypt::encryptString(json_encode(['tool' => $tool,
            'args' => array_filter($args, static fn ($key) => ! is_string($key) || (! str_starts_with($key, '_') && $key !== 'dry_run'), ARRAY_FILTER_USE_KEY)],
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), now()->addMinutes(self::TTL_MINUTES));

        return ['id' => $id, 'reference' => $reference, 'block' => $block];
    }

    private const ARGS_KEY = 'mida.write_action.args.';

    /**
     * LF-1953 — the person typed (or tapped) «confirmo M-XXXX» for ONE action that is shown,
     * pending and unexpired in this conversation: the model is told the exact call the preview
     * was issued for, so it does not have to rebuild it from the block (a voice preview's
     * block is all the history holds). authorize() still checks the reference, the
     * arguments' hash, the source and that the block is visible: the note grants nothing.
     */
    public function confirmationHint(#[SensitiveParameter] string $userText, User $user, int $conversationId): ?string
    {
        $references = MidaConfirmation::parse($userText);
        if ($references === null || count($references) !== 1 || ! $this->available()) {
            return null;
        }
        $action = DB::table('mida_write_actions')->where('user_id', (int) $user->id)->where('conversation_id', $conversationId)
            ->where('reference', $references[0])->whereNotNull('presented_at')->whereNull('consumed_at')
            ->whereNull('superseded_at')->where('expires_at', '>', now())->first();
        $stored = $action === null ? null : Cache::get(self::ARGS_KEY.$action->id);
        if (! is_string($stored)) {
            return null;
        }
        try {
            $call = json_decode(Crypt::decryptString($stored), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }
        if (! is_array($call) || ($call['tool'] ?? null) !== $action->tool || ! is_array($call['args'] ?? null)) {
            return null;
        }

        return 'O utilizador confirmou a ação '.$action->reference.'. Para a executar, chame agora a ferramenta '.$action->tool
            .' exatamente com estes argumentos e dry_run=false, sem mudar nenhum: '
            .json_encode($call['args'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).'. Não peça outra confirmação.';
    }

    /**
     * A preview issued earlier in this same turn can stand for an identical
     * second call: same user, conversation, tool and arguments, the same
     * preview payload (so the same block) and the row still pending and not
     * yet presented. Anything else, including a row a confirmed write of this
     * turn superseded, needs a new preview.
     *
     * @param  array{id: int, reference: string, block: string}  $issued
     */
    public function reusable(array $issued, string $tool, #[SensitiveParameter] array $args, #[SensitiveParameter] array $result, User $user, ?int $conversationId): bool
    {
        $decoded = json_decode((string) ($result['content'] ?? ''), true);
        if (! $this->available() || $conversationId === null || ! ($result['ok'] ?? false) || ! is_array($decoded) || ($decoded['dry_run'] ?? null) !== true) {
            return false;
        }
        $block = self::block($tool, $issued['reference'], is_array($decoded['preview'] ?? null) ? $decoded['preview'] : []);
        if (! hash_equals($issued['block'], $block)) {
            return false;
        }
        $action = DB::table('mida_write_actions')->where('id', $issued['id'])
            ->where('user_id', (int) $user->id)->where('conversation_id', $conversationId)->where('tool', $tool)
            ->whereNull('presented_at')->whereNull('consumed_at')->whereNull('superseded_at')
            ->where('expires_at', '>', now())->first();

        return $action !== null
            && hash_equals((string) $action->args_hash, self::argumentsHash($tool, $args))
            && hash_equals((string) $action->preview_digest, (string) self::keyed(app(MidaToolEvidence::class)->resultDigest($result)))
            && hash_equals((string) $action->record_digest, self::recordDigest($tool, $args,
                array_values(array_map('intval', array_keys($result['process_versions'] ?? []))), self::leadIds($tool, $args, $decoded)));
    }

    /**
     * What the user sees of an action, rendered by the server from the tool's
     * own preview payload (never from the model's text).
     */
    public static function block(string $tool, string $reference, #[SensitiveParameter] array $preview): string
    {
        $lines = ['**Ação por confirmar ('.$reference.'): '.(self::TITLES[$tool] ?? str_replace('_', ' ', $tool)).'**'];
        foreach ($preview as $key => $value) {
            if ($value === null || $value === '' || $value === []) {
                continue;
            }
            $label = self::LABELS[$key] ?? ucfirst(str_replace('_', ' ', (string) $key));
            $text = is_bool($value) ? ($value ? 'sim' : 'não')
                : (is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $lines[] = '- '.$label.': '.preg_replace('/\s*\R\s*/u', ' ', $text);
        }
        // fran-int (#1657/#1663): after the field list a single newline glued this line to the last
        // bullet in the widget's Markdown; a blank line makes it its own paragraph.
        $lines[] = '';
        $lines[] = 'Nada foi alterado. Para executar, toque em «Confirmar» ou escreva «confirmo '.$reference.'».';

        return implode("\n", $lines);
    }

    /**
     * LF-100947 — the model's own text without imitations of the lines only
     * the server writes: an action block («**Ação por confirmar (M-XXXX): …**»
     * with its «- …» lines and «Nada foi alterado…») and an executed notice
     * («Ação M-XXXX executada: …»). Injected text (a lead name, a process
     * note) could otherwise make Mida print a fake block next to the real
     * one, and the widget makes a «Confirmar» button from every block header.
     * Matched anywhere in a line, any case, «c»/«a» for «ç»/«ã»; the real
     * blocks are appended after this runs (MidaChatService), as Mida Meet
     * already strips them before speaking (MeetingAssistant).
     */
    public static function withoutLookalikes(string $text): string
    {
        $stripped = preg_replace([
            '/[*_]*A[çc][ãa]o\h+por\h+confirmar\h*\(\h*M-[A-Z0-9]{4}\h*\)\h*:[^\n]*(?:\n\h*[-*•][^\n]*)*(?:(?:\n\h*)+Nada\h+foi\h+alterado\b[^\n]*)?/iu',
            '/[*_]*A[çc][ãa]o\h+M-[A-Z0-9]{4}\h+executada\b[^\n]*/iu',
        ], '', $text);
        if ($stripped === null || $stripped === $text) {
            return $text;
        }

        return trim(preg_replace("/\n{3,}/", "\n\n", $stripped) ?? $stripped);
    }

    /**
     * The preview reached the user: the persisted, visible answer contains its
     * server-rendered block byte for byte. An omitted, truncated or altered
     * block presents nothing. A newly presented action supersedes the older
     * presented previews of the same tool in the conversation.
     *
     * @param  array<int, string>  $blocks  action id => block
     * @return list<int> the presented action ids
     */
    public function markPresented(array $blocks, #[SensitiveParameter] string $delivered, int $messageId, User $user, int $conversationId): array
    {
        if ($blocks === [] || ! $this->available()) {
            return [];
        }

        return $this->underConversationLocks($conversationId, (int) $user->id, array_keys($blocks),
            fn () => $this->present($blocks, $delivered, $messageId, $user, $conversationId));
    }

    /**
     * A user message that is not a confirmation («não, deixa estar», a new
     * question) cancels every pending action of the conversation: only a
     * fresh preview can be confirmed after it.
     *
     * @return list<string> the references of the cancelled actions the user
     *                      had been shown and could still confirm (the turn
     *                      tells them, cancelledNotice())
     */
    public function beginTurn(#[SensitiveParameter] string $userText, User $user, int $conversationId): array
    {
        if (! $this->available() || MidaConfirmation::parse($userText) !== null) {
            return [];
        }

        return $this->underConversationLocks($conversationId, (int) $user->id, [], function () use ($user, $conversationId): array {
            $pending = fn () => DB::table('mida_write_actions')
                ->where('user_id', (int) $user->id)->where('conversation_id', $conversationId)
                ->whereNull('consumed_at')->whereNull('superseded_at');
            $shown = $pending()->whereNotNull('presented_at')->where('expires_at', '>', now())
                ->orderBy('id')->pluck('reference')->map(fn ($reference) => (string) $reference)->all();
            $pending()->update(['superseded_at' => now(), 'updated_at' => now()]);

            return $shown;
        });
    }

    /**
     * LF-100582: cancel one pending action of this user's conversation (a
     * meeting's spoken «não», or its confirmation window passing).
     */
    public function supersede(int $actionId, User $user, int $conversationId): void
    {
        if (! $this->available()) {
            return;
        }
        $this->underConversationLocks($conversationId, (int) $user->id, [$actionId], fn () => DB::table('mida_write_actions')
            ->where('id', $actionId)->where('user_id', (int) $user->id)->where('conversation_id', $conversationId)
            ->whereNull('consumed_at')->whereNull('superseded_at')
            ->update(['superseded_at' => now(), 'updated_at' => now()]));
    }

    /** The server's own line for previews that a non-confirmation cancelled (beginTurn). */
    public static function cancelledNotice(array $references): ?string
    {
        if ($references === []) {
            return null;
        }
        if (count($references) === 1) {
            return 'A ação '.$references[0].' por confirmar foi cancelada.';
        }
        $last = array_pop($references);

        return 'As ações '.implode(', ', $references).' e '.$last.' por confirmar foram canceladas.';
    }

    /**
     * The server's own record of confirmed writes that committed, one line
     * each: shown whatever happens to the rest of the turn.
     *
     * @param  list<array{reference: string, tool: string}>  $writes
     */
    public static function executedNotice(array $writes): ?string
    {
        if ($writes === []) {
            return null;
        }

        return implode("\n\n", array_map(fn (array $write) => 'Ação '.$write['reference'].' executada: '
            .(self::TITLES[$write['tool']] ?? str_replace('_', ' ', $write['tool'])).'.', $writes));
    }

    /**
     * Updates to unconsumed rows run under the process locks of those rows,
     * like the withdrawal purge, so a purge never meets a row changed after
     * it read the ids (MariaDB snapshot isolation, 1020).
     */
    private function underConversationLocks(int $conversationId, int $userId, array $extraIds, callable $callback): mixed
    {
        $ids = DB::table('mida_write_actions')->where('user_id', $userId)->where('conversation_id', $conversationId)
            ->whereNull('consumed_at')->pluck('id')->merge($extraIds)->map(fn ($id) => (int) $id)->unique()->all();
        $targets = $ids === [] ? collect() : DB::table('mida_write_action_targets')->whereIn('action_id', $ids)->get(['kind', 'target_id']);
        $of = fn (string $kind) => $targets->where('kind', $kind)->pluck('target_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        return app(MidaFragmentStore::class)->withWriteLocks($of('process'), $of('lead'), $callback);
    }

    /** @return list<int> */
    private function present(array $blocks, #[SensitiveParameter] string $delivered, int $messageId, User $user, int $conversationId): array
    {
        $presented = [];
        foreach ($blocks as $id => $block) {
            if ($block === '' || ! str_contains($delivered, $block)) {
                continue;
            }
            $action = DB::table('mida_write_actions')->where('id', (int) $id)
                ->where('user_id', (int) $user->id)->where('conversation_id', $conversationId)
                ->whereNull('presented_at')->whereNull('consumed_at')->first();
            if (! $action || ! hash_equals((string) $action->block_hash, self::keyed(hash('sha256', $block)))) {
                continue;
            }
            DB::table('mida_write_actions')->where('user_id', (int) $user->id)->where('conversation_id', $conversationId)
                ->where('tool', $action->tool)->whereNotNull('presented_at')->whereNull('consumed_at')->whereNull('superseded_at')
                ->where('presented_message_id', '<', $messageId)
                ->update(['superseded_at' => now(), 'updated_at' => now()]);
            DB::table('mida_write_actions')->where('id', $action->id)
                ->update(['presented_at' => now(), 'presented_message_id' => $messageId, 'updated_at' => now()]);
            $presented[] = (int) $action->id;
        }

        return $presented;
    }

    /**
     * Find the action the user confirmed and re-validate it against this call.
     *
     * @return object|string the action row, or the refusal shown to the model
     */
    public function authorize(string $tool, #[SensitiveParameter] array $args, User $user, ?int $conversationId, #[SensitiveParameter] ?string $userText, array $client = []): object|string
    {
        // Without the table (an unmigrated or source-free harness) nothing can
        // be confirmed: fail closed. A non-transactional table cannot roll a
        // consumption back with its write: refuse every write.
        if ($conversationId === null) {
            return self::NO_PREVIEW;
        }
        if (! $this->available()) {
            return $this->tableExists() ? self::UNAVAILABLE : self::NO_PREVIEW;
        }
        $rows = fn () => DB::table('mida_write_actions')->where('user_id', (int) $user->id)->where('conversation_id', $conversationId);
        $hash = self::argumentsHash($tool, $args);
        $pending = $rows()->whereNotNull('presented_at')->whereNull('consumed_at')->whereNull('superseded_at')
            ->where('expires_at', '>', now())->orderBy('id')->get();
        $references = $userText === null ? null : MidaConfirmation::parse($userText);
        if ($pending->isEmpty()) {
            $same = $rows()->where('tool', $tool)->where('args_hash', $hash)->whereNotNull('presented_at');
            if ((clone $same)->whereNotNull('consumed_at')->exists()) {
                return self::ALREADY_USED;
            }
            if ($references === null) {
                return (clone $same)->exists() ? self::NOT_CONFIRMED : self::NO_PREVIEW;
            }
            if ((clone $same)->whereNotNull('superseded_at')->exists()) {
                return self::SUPERSEDED;
            }
            if ($same->exists()) {
                return self::EXPIRED;
            }

            return self::NO_PREVIEW;
        }
        // The user's own words choose the action; the model's arguments never do.
        if ($references === null || count($references) > 1) {
            return self::NOT_CONFIRMED;
        }
        // Hands-free speech hears bystanders and drops the «?» of «pode
        // confirmar»: a spoken turn never executes. The user types or taps.
        if (! empty($client['voice'])) {
            return self::VOICE_NOT_ACCEPTED;
        }
        if ($references !== []) {
            $action = $pending->firstWhere('reference', $references[0]);
            if (! $action) {
                return $rows()->where('reference', $references[0])->whereNotNull('superseded_at')->whereNull('consumed_at')->exists()
                    ? self::SUPERSEDED : self::NOT_CONFIRMED;
            }
        } else {
            // A bare «sim» never executes a write (Francisco @330dc2cbb F1):
            // nothing in model-written prose can be trusted to say what it
            // answers. The chat answers it with tapOrReference(); a model that
            // calls the write anyway gets this refusal.
            return self::REFERENCE_REQUIRED;
        }
        if ($action->tool !== $tool) {
            return self::NOT_CHOSEN;
        }
        if (! hash_equals($action->args_hash, $hash)) {
            return self::CHANGED_ARGUMENTS;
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
        if (! ($replay['ok'] ?? false) || ! hash_equals($action->preview_digest, self::keyed(app(MidaToolEvidence::class)->resultDigest($replay)))) {
            return self::SOURCE_CHANGED;
        }
        // The user must still see the block they confirm: a message now
        // «Removido», purged or legacy confirms nothing, by «sim» or by reference.
        $decoded = json_decode((string) ($replay['content'] ?? ''), true);
        $block = self::block($tool, (string) $action->reference, is_array($decoded['preview'] ?? null) ? $decoded['preview'] : []);
        try {
            $visible = app(MidaFragmentStore::class)->rendered((int) $action->presented_message_id);
        } catch (\RuntimeException) {
            $visible = '';
        }
        if (! hash_equals((string) $action->block_hash, (string) self::keyed(hash('sha256', $block))) || ! str_contains($visible, $block)) {
            return self::NOT_VISIBLE;
        }

        return $action;
    }

    /** Atomic: only one caller can consume a given preview. Call inside the write's transaction. */
    public function consume(object $action): bool
    {
        return DB::table('mida_write_actions')->where('id', $action->id)->whereNull('consumed_at')
            ->whereNull('superseded_at')->where('expires_at', '>', now())
            ->update(['consumed_at' => now(), 'updated_at' => now()]) === 1;
    }

    /**
     * A confirmed write changed its record: the other unconsumed previews of
     * the same process or lead no longer describe it. They are superseded
     * (the user needs a fresh preview) and their ids returned, so the turn can
     * drop their now-stale receipts instead of failing.
     *
     * @return list<int>
     */
    public function supersedeSiblings(object $action): array
    {
        $processIds = json_decode($action->process_ids, true) ?: [];
        $leadIds = json_decode($action->lead_ids, true) ?: [];
        if ($processIds === [] && $leadIds === []) {
            return [];
        }
        $ids = DB::table('mida_write_actions')->where('user_id', $action->user_id)->where('conversation_id', $action->conversation_id)
            ->where('id', '!=', $action->id)->whereNull('consumed_at')
            ->get(['id', 'process_ids', 'lead_ids'])
            ->filter(fn ($row) => array_intersect(json_decode($row->process_ids, true) ?: [], $processIds) !== []
                || array_intersect(json_decode($row->lead_ids, true) ?: [], $leadIds) !== [])
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        if ($ids !== []) {
            // Already superseded ones (a declined preview) are returned too:
            // their receipts in this turn's prompt are stale after the write.
            DB::table('mida_write_actions')->whereIn('id', $ids)->whereNull('superseded_at')->update(['superseded_at' => now(), 'updated_at' => now()]);
        }

        return $ids;
    }

    /**
     * Withdrawal: delete this process's actions. The ids are read first with a
     * plain (non-locking) read and deleted by primary key, so the purge never
     * scans or waits on other processes' rows. A confirmed write on this
     * process holds its process lock before the row lock (lock order), so the
     * purge, which holds the same process lock, never meets it half-way.
     */
    public function purgeProcess(int $processId): int
    {
        if (! $this->purgeable()) {
            return 0;
        }

        return $this->deleteActions(DB::table('mida_write_action_targets')->where('kind', 'process')
            ->where('target_id', $processId)->pluck('action_id')->all());
    }

    /** Lead withdrawal: nothing may be confirmed for these leads any more. */
    public function purgeLeads(array $leadIds): int
    {
        $leadIds = array_map('intval', $leadIds);
        if ($leadIds === [] || ! $this->purgeable()) {
            return 0;
        }

        return $this->deleteActions(DB::table('mida_write_action_targets')->where('kind', 'lead')
            ->whereIn('target_id', $leadIds)->pluck('action_id')->all());
    }

    /** LF-1913: real-estate withdrawal: nothing may be confirmed for these processes any more. */
    public function purgeRealEstate(array $realEstateIds): int
    {
        $realEstateIds = array_map('intval', $realEstateIds);
        if ($realEstateIds === [] || ! $this->purgeable()) {
            return 0;
        }

        return $this->deleteActions(DB::table('mida_write_action_targets')->where('kind', self::TARGET_REAL_ESTATE)
            ->whereIn('target_id', $realEstateIds)->pluck('action_id')->all());
    }

    /** Both tables exist: an unmigrated DB has nothing to purge and must not throw. */
    private function purgeable(): bool
    {
        return Schema::hasTable('mida_write_actions') && Schema::hasTable('mida_write_action_targets');
    }

    /** Delete actions and their targets by primary key (no scan, no range lock). */
    public function deleteActions(array $ids): int
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return 0;
        }
        DB::table('mida_write_action_targets')->whereIn('action_id', $ids)->delete();
        foreach ($ids as $id) {
            Cache::forget(self::ARGS_KEY.$id);   // a withdrawal purge takes the kept call with it
        }

        return DB::table('mida_write_actions')->whereIn('id', $ids)->delete();
    }

    /**
     * Scheduled retention (mida:prune-write-actions): unconsumed previews one
     * day after expiry, and rows whose conversation or user is gone (a user
     * hard delete cascades conversations without the model event). Consumed
     * rows live as long as their conversation: they keep its history valid.
     */
    public function prune(): int
    {
        if (! $this->purgeable()) {
            return 0;
        }
        $deleted = DB::table('mida_write_actions')->whereNull('consumed_at')->where('expires_at', '<', now()->subDay())->delete();
        // t43 on #1663: an orphan can be minutes old, so its kept call (ARGS_KEY) goes with it.
        $orphans = DB::table('mida_write_actions')->where(fn ($q) => $q->whereNotIn('conversation_id', DB::table('mida_conversations')->select('id'))
            ->orWhereNotIn('user_id', DB::table('users')->select('id')))->pluck('id')->all();
        foreach ($orphans as $id) {
            Cache::forget(self::ARGS_KEY.$id);
        }
        $deleted += $orphans === [] ? 0 : DB::table('mida_write_actions')->whereIn('id', $orphans)->delete();
        DB::table('mida_write_action_targets')->whereNotIn('action_id', DB::table('mida_write_actions')->select('id'))->delete();

        return $deleted;
    }

    /** What the source looks like after the write, for the consumed preview receipt. */
    public function recordConsumedState(object $action, ?string $digest, ?string $record): void
    {
        DB::table('mida_write_actions')->where('id', $action->id)->whereNotNull('consumed_at')
            ->update(['consumed_digest' => self::keyed($digest), 'consumed_record' => self::keyed($record), 'updated_at' => now()]);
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

    /** The table exists and is transactional (InnoDB). */
    private function available(): bool
    {
        if ($this->available !== null) {
            return $this->available;
        }
        if (DB::connection()->getDriverName() !== 'mysql') {
            return $this->available = $this->tableExists();
        }
        $engines = DB::table('information_schema.TABLES')->whereRaw('TABLE_SCHEMA = database()')
            ->whereIn('TABLE_NAME', ['mida_write_actions', 'mida_write_action_targets'])->pluck('ENGINE', 'TABLE_NAME');
        $this->engine = (string) ($engines['mida_write_actions'] ?? '');
        $innodb = $engines->count() === 2 && $engines->every(fn ($engine) => strcasecmp((string) $engine, 'InnoDB') === 0);
        if ($engines->isNotEmpty() && ! $innodb) {
            Log::error('Mida write-confirmation tables are missing or not InnoDB: Mida writes are refused.', ['engines' => $engines->all()]);
        }

        // record_digest (2026_10_28_090000): without it a write could not be checked against its full source.
        return $this->available = $innodb && Schema::hasColumn('mida_write_actions', 'record_digest');
    }

    private function tableExists(): bool
    {
        return $this->engine !== null ? $this->engine !== '' : Schema::hasTable('mida_write_actions');
    }

    private function newReference(int $conversationId): string
    {
        do {
            $reference = 'M-';
            for ($i = 0; $i < 4; $i++) {
                $reference .= self::REFERENCE_ALPHABET[random_int(0, strlen(self::REFERENCE_ALPHABET) - 1)];
            }
        } while (DB::table('mida_write_actions')->where('conversation_id', $conversationId)->where('reference', $reference)->exists());

        return $reference;
    }

    /**
     * Keyed digest of the FULL source rows a write action touches: every
     * column of each process and lead it targets (and of the policy for the
     * policy tools), not only the fields its preview shows. Taken at preview
     * time and again under the write's row locks: any difference is STALE.
     */
    public static function recordDigest(string $tool, #[SensitiveParameter] array $args, array $processIds, array $leadIds, bool $lock = false): string
    {
        $rows = [];
        $policyId = in_array($tool, ['cancel_policy', 'reactivate_policy'], true) ? (int) ($args['policy_id'] ?? $args['id'] ?? 0) : 0;
        foreach (['proposals' => $processIds, 'leads' => $leadIds, 'policies' => $policyId > 0 ? [$policyId] : []] as $table => $ids) {
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
            sort($ids);
            if ($ids === []) {
                continue;
            }
            $query = DB::table($table)->whereIn('id', $ids)->orderBy('id');
            foreach (($lock ? $query->lockForUpdate() : $query)->get() as $row) {
                $rows[$table][(int) $row->id] = (array) $row;
            }
            // A row that disappeared is a change too.
            $rows[$table]['ids'] = $ids;
        }

        return self::keyed(hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));
    }

    /** References of the conversation's pending actions (the bare «sim» answer names them). */
    public function pendingReferences(int $conversationId, User $user): array
    {
        if (! $this->available()) {
            return [];
        }
        return DB::table('mida_write_actions')->where('user_id', (int) $user->id)->where('conversation_id', $conversationId)
            ->whereNotNull('presented_message_id')->whereNull('consumed_at')->whereNull('superseded_at')
            ->where('expires_at', '>', now())->orderBy('id')->pluck('reference')->all();
    }

    /** The server's fixed answer to a bare «sim» while actions are pending: name their references. */
    public static function tapOrReference(array $references): string
    {
        $named = implode(' ou ', array_map(fn ($ref) => '«confirmo '.$ref.'»', $references));

        return 'Para confirmar, toque em «Confirmar» ou escreva '.$named.'.';
    }

    private static function leadIds(string $tool, array $args, array $decoded): array
    {
        if (! isset(MidaToolRegistry::LEAD_ARGUMENT[$tool])) {
            return [];
        }

        return array_values(array_filter([(int) ($decoded['lead_id'] ?? $args['lead_id'] ?? 0)]));
    }
}

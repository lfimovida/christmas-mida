<?php

namespace App\Services\Mida;

use App\Models\MidaMemory;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Mida's long-term memory: a small, bounded set of durable preferences per user.
 *
 * SCOPE — what may be stored:
 *   how the person likes to be talked to and how they like data presented, plus
 *   stable facts they stated about their own way of working ("trata-me por tu",
 *   "mostra sempre valores líquidos", "a minha equipa é a do Porto").
 *
 * SCOPE — what may NEVER be stored:
 *   anything about a CLIENT, and any RGPD-sensitive category. That is not a
 *   prompt instruction (a model will happily ignore one), it is enforced here by
 *   reject(): a deny-list of patterns (NIF, IBAN, cartão de cidadão, telefone,
 *   email, cartão de crédito, datas de nascimento) and of health / religion /
 *   politics / union / sexual-orientation vocabulary, plus hard length caps.
 *   When in doubt the write is REFUSED and the model is told why, so it can say
 *   so to the user instead of silently dropping it.
 *
 * BOUNDS: MAX_ENTRIES per user. A new key beyond the cap evicts the entry with
 * the oldest last_used_at (least recently written or recalled), so a preference
 * that keeps being used survives and a one-off note ages out.
 *
 * Memory is per user and never crosses users: every query in this class is
 * scoped by user_id and there is no method that reads without one.
 */
class MidaMemoryService
{
    /** Hard cap per user. Small on purpose: this is injected into every prompt. */
    public const MAX_ENTRIES = 30;

    public const MAX_KEY_LENGTH = 64;

    public const MAX_VALUE_LENGTH = 300;

    /** Below this a "memory" is noise ("sim", "ok") rather than a preference. */
    private const MIN_VALUE_LENGTH = 3;

    public const SOURCES = ['stated', 'inferred'];

    /**
     * Patterns that mean the value carries identifying or sensitive data.
     * Ordered roughly by how often a model would try to store each one.
     */
    private const DENY_PATTERNS = [
        // Portuguese NIF / NIPC and any other long identifier-shaped run of
        // digits. Deliberately blunt: a nine-digit number in a "preference" is
        // never a preference. Spaces and dots between groups are tolerated so
        // "123 456 789" is caught too.
        '/(?<!\d)\d{3}[\s.\-]?\d{3}[\s.\-]?\d{3}(?!\d)/u' => 'um número com aspeto de NIF ou identificador',
        // Cartão de cidadão: 8 digits + check digit + 2 letters + digit.
        '/(?<!\w)\d{8}\s?\d\s?[A-Za-z]{2}\s?\d(?!\w)/u' => 'um número de cartão de cidadão',
        // IBAN (PT50… and any other country prefix).
        '/(?<!\w)[A-Za-z]{2}\d{2}[\s]?[A-Za-z0-9]{10,30}(?!\w)/u' => 'um IBAN',
        // Card-shaped 13-19 digit runs, grouped or not.
        '/(?<!\d)(?:\d[\s\-]?){13,19}(?!\d)/u' => 'um número com aspeto de cartão bancário',
        // Phone numbers (PT mobile/landline, with or without +351).
        '/(?:\+?351[\s.\-]?)?(?<!\d)[239]\d{2}[\s.\-]?\d{3}[\s.\-]?\d{3}(?!\d)/u' => 'um número de telefone',
        '/[\w.+\-]+@[\w\-]+\.[\w.\-]+/u' => 'um endereço de email',
        // A full date is almost always a birth date or a client milestone.
        '/(?<!\d)\d{1,2}[\/\-.]\d{1,2}[\/\-.]\d{2,4}(?!\d)/u' => 'uma data completa',
        // Policy / process identifiers belong in the database, not in memory.
        '/\b(?:ap[óo]lice|processo|proposta)\s*(?:n[.ºo]*\s*)?#?\s*\d{3,}/iu' => 'um número de apólice ou processo',
    ];

    /**
     * RGPD special categories plus "this is about a client" vocabulary.
     *
     * Matched as PREFIXES anchored at a word boundary, never as bare substrings:
     * "nif" inside "significa" and "raça" inside "caracas" would otherwise refuse
     * perfectly innocent preferences, and a deny-list that fires on ordinary
     * Portuguese is one the model learns to route around. The anchor is only at
     * the START so a prefix still catches its whole family (diagn → diagnóstico,
     * diagnosticado).
     */
    private const DENY_TERMS = [
        // Saúde (art. 9.º RGPD).
        'doença', 'doenca', 'doente', 'diagn', 'médic', 'medic', 'hospital', 'clínic', 'clinic',
        'cancro', 'oncolog', 'diabet', 'hiv', 'sida', 'gravidez', 'grávida', 'gravida',
        'depress', 'psiquiátr', 'psiquiatr', 'incapacidade', 'invalidez',
        'cirurgia', 'internament', 'deficiên', 'deficien', 'alergi', 'patologia',
        // Convicções, filiação, orientação.
        'religi', 'igreja', 'testemunhas de jeová', 'partido', 'sindicat', 'polític', 'politic',
        'orientação sexual', 'orientacao sexual', 'homossex', 'etnia', 'raça', 'raca',
        // Dados de terceiros / cliente.
        'nif', 'contribuinte', 'cartão de cidadão', 'cartao de cidadao', 'iban', 'nib',
        'morada do cliente', 'palavra-passe', 'password', 'credenciais',
    ];

    /** Keys the model must not use: the key itself would name a person's data. */
    private const DENY_KEY_TERMS = ['nif', 'iban', 'cliente_', 'password', 'saude', 'saúde', 'cc_', 'telefone', 'email'];

    // -------------------------------------------------------------- reading --

    /** @return Collection<int, MidaMemory> */
    public function all(User $user): Collection
    {
        $memories = MidaMemory::query()
            ->where('user_id', $user->id)
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->limit(self::MAX_ENTRIES)
            ->get()->filter(fn (MidaMemory $memory) => $this->reject($memory->key, $memory->value) === null)->values();
        // Lifecycle changes commit on the independent gate connection. Reading
        // its table through the content transaction can retain an obsolete
        // REPEATABLE READ snapshot, including after our own validated write.
        $versions = app(MidaFragmentStore::class)->memorySnapshot($memories->map(
            fn (MidaMemory $memory) => ['id' => $memory->id, 'key' => $memory->key, 'value' => $memory->value],
        )->all(), $user);

        return $memories->filter(fn (MidaMemory $memory) => ($versions[$memory->id] ?? 0) > 0)->values();
    }

    /**
     * The "O que sabes sobre este utilizador" block for the system prompt.
     * Empty string when there is nothing — never a header with no content, which
     * would only invite the model to invent entries.
     *
     * Recall touches last_used_at so an actively used preference is not the one
     * evicted when the cap is hit.
     */
    public function promptBlock(User $user, #[\SensitiveParameter] ?array &$snapshot = null): string
    {
        $memories = $this->all($user);
        $snapshot = $memories->map(fn (MidaMemory $memory) => ['id' => $memory->id, 'key' => $memory->key, 'value' => $memory->value])->all();

        if ($memories->isEmpty()) {
            return '';
        }

        $this->markUsed($memories);

        $lines = $memories
            ->map(fn (MidaMemory $m) => '- '.$m->key.': '.$m->value)
            ->implode(' ');

        return 'O QUE SABES SOBRE ESTE UTILIZADOR (memória de conversas anteriores — preferências dele, não dados de clientes): '
            .$lines.' '
            .'Respeite estas preferências sem as anunciar. Se alguma delas contradisser um pedido feito agora, o pedido de agora ganha. '
            .'Se o utilizador disser que algo mudou ou que se esqueça de algo, use as ferramentas remember/forget para o refletir. ';
    }

    // -------------------------------------------------------------- writing --

    /**
     * Store or update one memory.
     *
     * @return array{ok: bool, message: string, memory?: MidaMemory, evicted?: string}
     */
    public function remember(User $user, #[\SensitiveParameter] string $key, #[\SensitiveParameter] string $value, string $source = 'stated'): array
    {
        return app(MidaFragmentStore::class)->memoryTool([], $user, fn () => $this->rememberCurrent($user, $key, $value, $source));
    }

    private function rememberCurrent(User $user, #[\SensitiveParameter] string $key, #[\SensitiveParameter] string $value, string $source): array
    {
        $key = $this->normaliseKey($key);
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
        $source = in_array($source, self::SOURCES, true) ? $source : 'stated';

        if ($key === '') {
            return ['ok' => false, 'message' => 'A chave (key) da memória é obrigatória.'];
        }

        if (mb_strlen($value) < self::MIN_VALUE_LENGTH) {
            return ['ok' => false, 'message' => 'O valor a memorizar é demasiado curto para ser uma preferência útil.'];
        }

        if (mb_strlen($value) > self::MAX_VALUE_LENGTH) {
            return ['ok' => false, 'message' => 'O valor a memorizar é demasiado longo (máx. '.self::MAX_VALUE_LENGTH.' caracteres). Guarde só a preferência, não a conversa.'];
        }

        if ($reason = $this->reject($key, $value)) {
            return [
                'ok' => false,
                'message' => 'Não posso memorizar isso: parece conter '.$reason.'. '
                    .'A memória da Mida só guarda preferências de trabalho do próprio utilizador — nunca dados pessoais, de clientes, de saúde ou identificadores.',
            ];
        }

        $existing = MidaMemory::query()->where('user_id', $user->id)->where('key', $key)->first();

        $evicted = null;
        if (! $existing) {
            $evicted = $this->evictIfFull($user);
        }

        $changed = $existing && ($existing->value !== $value || $existing->source !== $source);
        $memory = app(MidaFragmentStore::class)->mutateMemories($changed ? [$existing->id] : [], fn () => MidaMemory::updateOrCreate(
            ['user_id' => $user->id, 'key' => $key],
            ['value' => $value, 'source' => $source, 'last_used_at' => now()],
        ), false);
        app(MidaFragmentStore::class)->registerMemory($memory, $user);

        return array_filter([
            'ok' => true,
            'message' => $existing ? 'Memória atualizada.' : 'Memória guardada.',
            'memory' => $memory,
            'evicted' => $evicted,
        ], fn ($v) => $v !== null);
    }

    /**
     * values = what was deleted (LF-100935: the server's confirmation names the
     * preference itself, never the model's paraphrase of it). A value the
     * deny-list would refuse is never echoed back.
     *
     * @return array{ok: bool, message: string, values?: list<string>}
     */
    public function forget(User $user, #[\SensitiveParameter] string $key): array
    {
        $key = $this->normaliseKey($key);
        $values = [];

        $deleted = app(MidaFragmentStore::class)->memoryTool([], $user, function () use ($user, $key, &$values) {
            $rows = MidaMemory::query()->where('user_id', $user->id)->where('key', $key)->get(['id', 'key', 'value']);
            $ids = $rows->pluck('id')->all();
            $values = $rows->filter(fn (MidaMemory $memory) => $this->reject($memory->key, $memory->value) === null)->pluck('value')->values()->all();

            return app(MidaFragmentStore::class)->mutateMemories($ids, fn () => MidaMemory::query()->whereIn('id', $ids)->delete());
        });

        return $deleted > 0
            ? ['ok' => true, 'message' => "Esqueci a memória «{$key}».", 'values' => $values]
            : ['ok' => false, 'message' => "Não tenho nenhuma memória com a chave «{$key}»."];
    }

    /**
     * The guard the whole feature rests on. Returns a human reason when the
     * value must not be stored, or null when it may.
     *
     * Public so it can be exercised directly by the tests — the deny-list is the
     * RGPD control, and a control nobody can test is not a control.
     */
    public function reject(#[\SensitiveParameter] string $key, #[\SensitiveParameter] string $value): ?string
    {
        $haystack = $key.' '.$value;
        $lower = mb_strtolower($haystack);

        $lowerKey = mb_strtolower($key);
        foreach (self::DENY_KEY_TERMS as $term) {
            if (preg_match('/\b'.preg_quote($term, '/').'/u', $lowerKey) === 1) {
                return 'uma chave com dados pessoais ou sensíveis';
            }
        }

        foreach (self::DENY_TERMS as $term) {
            if (preg_match('/\b'.preg_quote($term, '/').'/u', $lower) === 1) {
                return 'dados sensíveis ou de terceiros (RGPD)';
            }
        }

        foreach (self::DENY_PATTERNS as $pattern => $reason) {
            if (preg_match($pattern, $haystack) === 1) {
                return $reason;
            }
        }

        return null;
    }

    // ------------------------------------------------------------ internals --

    private function normaliseKey(#[\SensitiveParameter] string $key): string
    {
        $key = Str::slug(trim($key), '_');

        return mb_substr($key, 0, self::MAX_KEY_LENGTH);
    }

    /**
     * Make room for a new key. Returns the evicted key so the tool can tell the
     * model (and the model the user) that something was dropped.
     */
    private function evictIfFull(User $user): ?string
    {
        $count = MidaMemory::query()->where('user_id', $user->id)->count();
        if ($count < self::MAX_ENTRIES) {
            return null;
        }

        $evictedKeys = [];

        // A loop, not a single delete: an environment that somehow ended up over
        // the cap (an older cap, a manual insert) is trimmed back in one go.
        while ($count >= self::MAX_ENTRIES) {
            $oldest = MidaMemory::query()
                ->where('user_id', $user->id)
                ->orderByRaw('last_used_at is null desc')
                ->orderBy('last_used_at')
                ->orderBy('id')
                ->first();

            if (! $oldest) {
                break;
            }

            $evictedKeys[] = $oldest->key;
            app(MidaFragmentStore::class)->mutateMemories([$oldest->id], fn () => $oldest->delete());
            $count--;
        }

        return $evictedKeys === [] ? null : implode(', ', $evictedKeys);
    }

    /** @param Collection<int, MidaMemory> $memories */
    private function markUsed(Collection $memories): void
    {
        try {
            MidaMemory::query()
                ->whereIn('id', $memories->pluck('id')->all())
                ->update(['last_used_at' => now()]);
        } catch (\Throwable) {
            // Recall must never fail a turn over an eviction-ordering detail.
        }
    }
}

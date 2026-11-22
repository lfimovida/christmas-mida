<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * LF-1773 — one answer to «may we contact you by <channel>?».
 *
 * Append-only: a change is a new row, never an update, so the history of who
 * said what, when and through which screen survives. The answer in force for a
 * channel is its newest row; a channel with no row was never asked.
 */
class ClientContactConsent extends Model
{
    public const CHANNEL_EMAIL = 'email';
    public const CHANNEL_WHATSAPP = 'whatsapp';
    public const CHANNELS = [self::CHANNEL_EMAIL, self::CHANNEL_WHATSAPP];

    /** The consultant asked the client in the emission wizard. */
    public const SOURCE_CONSULTANT_DECLARED = 'consultant_declared';
    /** A team member changed it later, at the client's request. */
    public const SOURCE_CONSULTANT_CHANGED = 'consultant_changed';
    /** The client answered on the public page. */
    public const SOURCE_CLIENT_PAGE = 'client_page';

    /**
     * The exact questions, as shown on screen. Stored with every answer, so a
     * later rewording never changes what an old answer meant.
     */
    public const CONSULTANT_QUESTIONS = [
        self::CHANNEL_EMAIL => 'O cliente autoriza ser contactado por email sobre esta proposta?',
        self::CHANNEL_WHATSAPP => 'O cliente autoriza ser contactado por WhatsApp?',
    ];

    public const CLIENT_QUESTIONS = [
        self::CHANNEL_EMAIL => 'Podemos contactar-te por email sobre o teu seguro?',
        self::CHANNEL_WHATSAPP => 'Podemos contactar-te por WhatsApp?',
    ];

    /**
     * LF-1773 (19/11) — the one question the emission wizard asks: email is
     * authorised until the client answers, so only WhatsApp (which needs a
     * prior opt-in) is asked of the consultant.
     */
    public const WIZARD_QUESTIONS = [
        self::CHANNEL_WHATSAPP => 'O cliente aceita receber mensagens da L&F por WhatsApp?',
    ];

    /** The same two questions in the formal register of the RGPD page. */
    public const CLIENT_QUESTIONS_FORMAL = [
        self::CHANNEL_EMAIL => 'Aceita ser contactado(a) por email sobre o seu seguro?',
        self::CHANNEL_WHATSAPP => 'Aceita ser contactado(a) por WhatsApp?',
    ];

    protected $guarded = [];

    protected $casts = [
        'granted' => 'boolean',
    ];

    /**
     * Switch INSURANCE_CONTACT_CONSENT_ENABLED: off = the behaviour before
     * LF-1773 (no question, no hold-back, no page, no new messages).
     */
    public static function insuranceEnabled(): bool
    {
        return filter_var(config('services.insurance_contact_consent.enabled', false), FILTER_VALIDATE_BOOLEAN);
    }

    public function consentable(): MorphTo
    {
        return $this->morphTo();
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /**
     * The answer in force per channel: true, false, or null when never asked.
     *
     * @return array{email: ?bool, whatsapp: ?bool}
     */
    public static function currentFor(Model $consentable): array
    {
        $rows = self::latestRowsFor($consentable);

        return [
            self::CHANNEL_EMAIL => $rows[self::CHANNEL_EMAIL]?->granted,
            self::CHANNEL_WHATSAPP => $rows[self::CHANNEL_WHATSAPP]?->granted,
        ];
    }

    /**
     * LF-1773 (19/11) — what the client pages start from and what the team
     * sees as in force: email counts as authorised until the client answers;
     * WhatsApp needs its own «Sim» (null = never asked).
     *
     * @return array{email: bool, whatsapp: ?bool}
     */
    public static function startingAnswersFor(Model $consentable): array
    {
        $current = self::currentFor($consentable);

        return [
            self::CHANNEL_EMAIL => $current[self::CHANNEL_EMAIL] ?? true,
            self::CHANNEL_WHATSAPP => $current[self::CHANNEL_WHATSAPP],
        ];
    }

    /** Both channels «Não» in force: the client refused every way of being contacted. */
    public static function refusedAll(Model $consentable): bool
    {
        $current = self::currentFor($consentable);

        return $current[self::CHANNEL_EMAIL] === false && $current[self::CHANNEL_WHATSAPP] === false;
    }

    /**
     * LF-101104 — «the client ever answered»: any answer of theirs on a public
     * page, even one the team changed later with «Alterar».
     *
     * Use it for whether the team still waits for the client at all (the
     * proposal card and policy page's «Sem resposta do cliente»). For whether
     * the answers in force are the client's own, use latestClientAnswer().
     */
    public static function clientEverAnswered(Model $consentable): bool
    {
        return self::query()
            ->where('consentable_type', $consentable->getMorphClass())
            ->where('consentable_id', $consentable->getKey())
            ->where('source', self::SOURCE_CLIENT_PAGE)
            ->exists();
    }

    /**
     * LF-101104 — «the latest answer is the client's»: the newest WhatsApp row
     * when the client gave it on a public page, or null when there is none or
     * the consultant (wizard) or the team («Alterar») recorded it.
     *
     * Use it for whether the answers in force are the client's own (the client
     * pages' «already answered» state, its date, and the LF-1923 guard on an
     * untouched «Aceito»). For whether the client ever answered, use
     * clientEverAnswered().
     *
     * The WhatsApp row is the reference because every writer records WhatsApp
     * (the wizard asks only that channel) and the client pages record both
     * channels together, so its newest row always tells who answered last.
     */
    public static function latestClientAnswer(Model $consentable): ?self
    {
        $latest = self::latestRowsFor($consentable)[self::CHANNEL_WHATSAPP];

        return $latest?->source === self::SOURCE_CLIENT_PAGE ? $latest : null;
    }

    /**
     * @return array{email: ?self, whatsapp: ?self}
     */
    public static function latestRowsFor(Model $consentable): array
    {
        $rows = [];
        foreach (self::CHANNELS as $channel) {
            $rows[$channel] = self::query()
                ->where('consentable_type', $consentable->getMorphClass())
                ->where('consentable_id', $consentable->getKey())
                ->where('channel', $channel)
                ->orderByDesc('id')
                ->first();
        }

        return $rows;
    }

    /**
     * Records one answer per channel given, in a fixed order (email first) so
     * the history reads the same way every time.
     *
     * @param  array<string, bool>  $answers  channel => granted
     * @param  array<string, string>  $questions  channel => exact question shown
     */
    public static function record(
        Model $consentable,
        array $answers,
        string $source,
        array $questions,
        ?User $by = null,
        ?string $ip = null,
        ?string $userAgent = null,
        ?string $note = null,
    ): void {
        $note = $note !== null ? trim($note) : null;

        foreach (self::CHANNELS as $channel) {
            if (! array_key_exists($channel, $answers)) {
                continue;
            }

            self::create([
                'consentable_type' => $consentable->getMorphClass(),
                'consentable_id' => $consentable->getKey(),
                'channel' => $channel,
                'granted' => (bool) $answers[$channel],
                'source' => $source,
                'consent_text' => $questions[$channel],
                'note' => $note !== '' ? $note : null,
                'recorded_by' => $by?->id,
                'ip' => $ip,
                'user_agent' => $userAgent !== null ? mb_substr($userAgent, 0, 512) : null,
            ]);
        }
    }

    /**
     * The history, newest first, grouped into one line per recording (the two
     * channels answered together), for the policy and proposal pages.
     *
     * @return array<int, array{email: ?bool, whatsapp: ?bool, source: string, source_label: string, by: ?string, note: ?string, at: ?string, at_formatted: ?string}>
     */
    public static function historyFor(Model $consentable, int $limit = 20): array
    {
        $rows = self::query()
            ->where('consentable_type', $consentable->getMorphClass())
            ->where('consentable_id', $consentable->getKey())
            ->with('recorder:id,name')
            ->orderByDesc('id')
            ->limit($limit * count(self::CHANNELS))
            ->get();

        $lines = [];
        foreach ($rows as $row) {
            // One recording writes its channels together: same source, same
            // person, same second. Rows that differ start a new line.
            $key = implode('|', [$row->source, $row->recorded_by, $row->created_at?->format('Y-m-d H:i:s'), $row->note]);
            if (! isset($lines[$key])) {
                $lines[$key] = [
                    'email' => null,
                    'whatsapp' => null,
                    'source' => $row->source,
                    'source_label' => self::sourceLabel($row->source, $row->recorder?->name),
                    'note' => $row->note,
                    'at' => $row->created_at?->toIso8601String(),
                    'at_formatted' => $row->created_at?->timezone('Europe/Lisbon')->format('d/m/Y H:i'),
                ];
            }
            if ($lines[$key][$row->channel] === null) {
                $lines[$key][$row->channel] = $row->granted;
            }
        }

        return array_slice(array_values($lines), 0, $limit);
    }

    public static function sourceLabel(string $source, ?string $byName = null): string
    {
        return match ($source) {
            self::SOURCE_CONSULTANT_DECLARED => 'Declarado pelo consultor' . ($byName ? " ({$byName})" : ''),
            self::SOURCE_CONSULTANT_CHANGED => 'Alterado pela equipa' . ($byName ? " ({$byName})" : ''),
            self::SOURCE_CLIENT_PAGE => 'Confirmado pelo cliente na página',
            default => 'Registado',
        };
    }
}

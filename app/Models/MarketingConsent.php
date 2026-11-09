<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * A marketing-communications opt-in (or explicit decline) captured on one of the
 * public forms. Separate from ProposalRgpdConsent, which is the data-processing
 * notice signed per funding proposal — this one is only about being emailed
 * commercial offers.
 *
 * NOTE ON COMPOSITION (Package FF / PR #195):
 * PR #195 (branch claude/pkg-k-consent) introduces this model with everything up
 * to and including record()/latestFor(). Package FF (this file) is the READ and
 * WITHDRAWAL half the #195 review flagged as missing, plus the double opt-in that
 * has to gate the first marketing send. This file is the SUPERSET of both — when
 * #195 lands, take this version. See the double-opt-in additions below record().
 */
class MarketingConsent extends Model
{
    use HasFactory;

    /**
     * The exact wording shown next to the checkbox. Stored with every record so
     * an old consent can still be evidenced after the copy changes.
     */
    public const CONSENT_TEXT = 'Dou o meu consentimento para receber comunicações de marketing e ofertas comerciais através do email fornecido.';

    public const SOURCE_CONTACT = 'contact_form';
    public const SOURCE_RECRUITMENT = 'recruitment';
    public const SOURCE_FINANCING = 'financing';
    public const SOURCE_SIMULATOR = 'simulator';
    /** LF-100054 — the marketing checkbox of a Meta lead ad form (custom_disclaimer_responses). */
    public const SOURCE_META_LEAD_ADS = 'meta_lead_ads';

    /**
     * The optional marketing box on the credit process's RGPD signing page
     * (LF-225). Unlike the four public-form sources, the answer is ALSO kept on
     * the proposal_rgpd_consents row, next to the signing ip/user-agent, as the
     * Art. 7 evidence of what was answered and when. That column is never
     * rewritten; this table is the operational register — it is what gives the
     * person a token, an unsubscribe page and a line in the admin screen, and
     * it is what a later withdrawal acts on (LF-100128).
     */
    public const SOURCE_CREDIT_PROCESS = 'credit_process';

    /** Days a confirmation token stays valid before it must be re-requested. */
    public const CONFIRM_TOKEN_TTL_DAYS = 30;

    /** A withdrawal suppresses new confirmation sends for this many days. */
    public const SUPPRESSION_DAYS = 180;

    /** Minimum gap between confirmation sends for one address (anti-blast). */
    public const RESEND_COOLDOWN_MINUTES = 60;

    protected $fillable = [
        'email',
        'name',
        'source',
        'consented',
        'consented_at',
        'consent_text',
        'ip_address',
        'user_agent',
        'consentable_type',
        'consentable_id',
        'token',
        'unsubscribe_token',
        'confirmed_at',
        'confirmed_ip',
        'confirmed_user_agent',
        'confirmation_sent_at',
        'withdrawn_at',
    ];

    protected $casts = [
        'consented' => 'boolean',
        'consented_at' => 'datetime',
        'confirmed_at' => 'datetime',
        'confirmation_sent_at' => 'datetime',
        'withdrawn_at' => 'datetime',
    ];

    /**
     * Give every opt-in its two single-purpose tokens before it is written, and
     * fire its double opt-in confirmation right after. This is deliberately on
     * the model rather than in each controller: #195 records consent from five
     * simulators plus the contact / recruitment / financing forms through
     * MarketingConsent::record(), and every one of those paths must trigger the
     * same confirmation. Doing it here means the controllers do not each have to
     * remember to.
     *
     * Declines and already-confirmed rows are left alone.
     */
    protected static function booted(): void
    {
        static::creating(function (MarketingConsent $consent) {
            if ($consent->consented
                && $consent->confirmed_at === null
                && $consent->withdrawn_at === null) {
                if (empty($consent->token)) {
                    $consent->token = self::freshToken('token');
                }
                if (empty($consent->unsubscribe_token)) {
                    $consent->unsubscribe_token = self::freshToken('unsubscribe_token');
                }
            }
        });

        static::created(function (MarketingConsent $consent) {
            // O consentimento recolhido na assinatura do RGPD de um processo de
            // crédito NÃO leva email próprio: a ligação de confirmação viaja
            // dentro do «Consentimento registado» que o cliente recebe na mesma
            // altura. Sem isto chegavam-lhe dois emails no mesmo segundo, a pedir
            // coisas parecidas — e um deles logo a seguir a ele já ter marcado a
            // caixa. O duplo opt-in mantém-se na mesma: a subscrição continua a só
            // ficar ativa depois de ele clicar (LF-225).
            if ($consent->source === self::SOURCE_CREDIT_PROCESS) {
                return;
            }

            if ($consent->consented
                && $consent->confirmed_at === null
                && $consent->withdrawn_at === null
                && !empty($consent->token)) {
                // LF-1648 — sendConfirmationEmail() não envia a quem já tem um
                // consentimento confirmado e em vigor: o novo pedido fica
                // registado (é a prova do pedido), sem pedir outra confirmação.
                $consent->sendConfirmationEmail();
            }
        });
    }

    public function consentable()
    {
        return $this->morphTo();
    }

    /**
     * Record the answer given on a public form.
     *
     * Never let this break the submission it travelled with: a lead that
     * arrives without its consent row is recoverable, a lead that never
     * arrives is not. Failures are logged and swallowed.
     */
    public static function record(
        string $source,
        ?string $email,
        bool $consented,
        ?Model $consentable = null,
        ?string $name = null
    ): ?self {
        $email = $email ? Str::lower(trim($email)) : null;

        if ($email === null || $email === '') {
            return null;
        }

        $request = request();

        try {
            return static::create([
                'email' => $email,
                'name' => $name,
                'source' => $source,
                'consented' => $consented,
                'consented_at' => $consented ? now() : null,
                'consent_text' => self::CONSENT_TEXT,
                'ip_address' => $request?->ip(),
                'user_agent' => Str::limit((string) $request?->userAgent(), 500, ''),
                'consentable_type' => $consentable?->getMorphClass(),
                'consentable_id' => $consentable?->getKey(),
            ]);
        } catch (\Throwable $e) {
            Log::error('Failed to record marketing consent: ' . $e->getMessage(), [
                'source' => $source,
                'consented' => $consented,
            ]);

            return null;
        }
    }

    /**
     * The most recent answer given for an email address, or null if never asked.
     */
    public static function latestFor(string $email): ?self
    {
        return static::where('email', Str::lower(trim($email)))
            ->latest('id')
            ->first();
    }

    /**
     * LF-100569 — the row that decides an address's state in the Lead Centre:
     * the most recent active row (confirmed, not withdrawn) if there is one,
     * otherwise the most recent answer. Mirrors hasActiveConsent(): a newer
     * opt-in still awaiting confirmation, or a newer «no» on another form, does
     * not undo a confirmed consent — only a withdrawal does, and withdrawAll()
     * stamps every row of the address.
     */
    public static function decidingFor(string $email): ?self
    {
        $email = Str::lower(trim($email));

        return $email === '' ? null : static::decidingForEmails([$email])->get($email);
    }

    /**
     * LF-100569 — whether $row replaces $current as the deciding row, reading
     * rows by ascending id: an active row is never replaced by a newer
     * inactive one. With $email, only an active row OF THAT ADDRESS has that
     * priority: a withdrawal stamps only the rows of the address that
     * withdrew, so another address's active row must not outrank it.
     */
    private static function decidesOver(?self $current, self $row, ?string $email = null): bool
    {
        $wins = fn (self $r) => $r->isActive() && ($email === null || $r->email === $email);

        return $current === null || $wins($row) || ! $wins($current);
    }

    /**
     * LF-1402 — a linha que decide cada email, de uma só vez (o critério do
     * decidingFor(), sem uma consulta por lead). Chave: o email em minúsculas.
     *
     * @param  iterable<string|null>  $emails
     * @return \Illuminate\Support\Collection<string, self>
     */
    public static function decidingForEmails(iterable $emails): \Illuminate\Support\Collection
    {
        $emails = collect($emails)
            ->map(fn ($e) => Str::lower(trim((string) $e)))
            ->filter(fn ($e) => $e !== '')
            ->unique()
            ->values();

        if ($emails->isEmpty()) {
            return collect();
        }

        return $emails->chunk(500)->flatMap(function ($chunk) {
            $latestIds = static::query()
                ->whereIn('email', $chunk->all())
                ->groupBy('email')
                ->selectRaw('MAX(id) as id');
            $latestActiveIds = static::query()
                ->whereIn('email', $chunk->all())
                ->active()
                ->groupBy('email')
                ->selectRaw('MAX(id) as id');

            $deciding = collect();
            static::query()
                ->whereIn('id', $latestIds)
                ->orWhereIn('id', $latestActiveIds)
                ->orderBy('id')
                ->get()
                ->each(function (self $row) use ($deciding) {
                    // LF-1648 (revisão): a chave é o email normalizado, como o
                    // whereIn acima (a colação ignora maiúsculas): uma linha
                    // antiga «Mix@Example.test» decide por «mix@example.test».
                    $key = self::emailKey($row->email);
                    if (self::decidesOver($deciding->get($key), $row)) {
                        $deciding->put($key, $row);
                    }
                });

            return $deciding->values();
        })->keyBy(fn (self $row) => self::emailKey($row->email));
    }

    /** LF-1648 — a chave de decidingForEmails(): email em minúsculas, sem espaços. */
    public static function emailKey(?string $email): string
    {
        return Str::lower(trim((string) $email));
    }

    /**
     * LF-1402 — a linha que decide cada lead, lida só entre as linhas LIGADAS
     * à lead (não ao email): as que a própria lead gerou — a lead em si
     * (financiamento, simulador de crédito), as suas simulações, a sua
     * LeadCreditSimulation, e o consentimento RGPD do processo dessa lead.
     * Uma linha de outro formulário com o mesmo email (ex.: recrutamento)
     * nunca conta: um email plantado numa lead não pode revelar o que essa
     * pessoa fez noutro sítio. LF-100569: the decidingFor() rule, where only
     * an active row of the lead's own address outranks a newer row (the second
     * holder's RGPD row, or a row recorded before the lead's email was edited,
     * is another address, and a withdrawal only stamps the rows of the address
     * that withdrew).
     *
     * @param  \Illuminate\Support\Collection<int, Lead>  $leads
     * @return \Illuminate\Support\Collection<int, self>  chave: id da lead
     */
    public static function decidingLinkedToLeads(\Illuminate\Support\Collection $leads): \Illuminate\Support\Collection
    {
        if ($leads->isEmpty()) {
            return collect();
        }

        $leadIds = $leads->pluck('id')->all();
        // [morph class => [consentable id => [lead ids]]]
        $owners = [(new Lead)->getMorphClass() => collect($leadIds)->mapWithKeys(fn ($id) => [$id => [$id]])->all()];

        $byLeadColumn = [Simulation::class, LeadCreditSimulation::class];
        foreach ($byLeadColumn as $class) {
            $owners[(new $class)->getMorphClass()] = $class::query()
                ->whereIn('lead_id', $leadIds)
                ->get(['id', 'lead_id'])
                ->groupBy('id')
                ->map(fn ($rows) => $rows->pluck('lead_id')->all())
                ->all();
        }

        $leadsByProposal = $leads->filter(fn ($l) => $l->proposal_id)->groupBy('proposal_id')->map(fn ($ls) => $ls->pluck('id')->all());
        $owners[(new ProposalRgpdConsent)->getMorphClass()] = $leadsByProposal->isEmpty() ? [] : ProposalRgpdConsent::query()
            ->whereIn('proposal_id', $leadsByProposal->keys()->all())
            ->get(['id', 'proposal_id'])
            ->mapWithKeys(fn ($c) => [$c->id => $leadsByProposal[$c->proposal_id] ?? []])
            ->all();

        $rows = static::query()
            ->where(function ($q) use ($owners) {
                foreach ($owners as $type => $ids) {
                    if ($ids !== []) {
                        $q->orWhere(fn ($w) => $w->where('consentable_type', $type)->whereIn('consentable_id', array_keys($ids)));
                    }
                }
            })
            ->orderBy('id')
            ->get();

        $emails = $leads->mapWithKeys(fn ($l) => [$l->id => Str::lower(trim((string) $l->email))]);
        $deciding = collect();
        foreach ($rows as $row) {
            foreach ($owners[$row->consentable_type][$row->consentable_id] ?? [] as $leadId) {
                // By ascending id: the most recent row, unless an active row of the lead's address came before it.
                if (self::decidesOver($deciding->get($leadId), $row, $emails[$leadId])) {
                    $deciding->put($leadId, $row);
                }
            }
        }

        return $deciding;
    }

    /**
     * LF-1402 — o estado desta linha no vocabulário do Centro de Leads
     * (Lead::marketingState / Lead::marketingStateLabel). A ordem dos testes
     * é a do marketingState(): uma recusa nunca passa a «Retirado».
     */
    public function leadCentreState(): string
    {
        if (! $this->consented) {
            return 'declined';
        }

        if ($this->withdrawn_at !== null) {
            return 'withdrawn';
        }

        return $this->confirmed_at !== null ? 'confirmed' : 'pending';
    }

    // -----------------------------------------------------------------------
    // Package FF — double opt-in, withdrawal, and the read side that decides
    // whether an address may be marketed to. This is the gate the first send
    // has to pass through.
    // -----------------------------------------------------------------------

    /**
     * A row only counts as a live marketing permission when the address said
     * yes, confirmed it from that same address (double opt-in), and has not
     * since withdrawn. Anything short of all three is not consent we can send on.
     */
    public function isActive(): bool
    {
        return $this->consented
            && $this->confirmed_at !== null
            && $this->withdrawn_at === null;
    }

    public function isPending(): bool
    {
        return $this->consented
            && $this->confirmed_at === null
            && $this->withdrawn_at === null;
    }

    /**
     * Live marketing permissions only. What a send job iterates.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('consented', true)
            ->whereNotNull('confirmed_at')
            ->whereNull('withdrawn_at');
    }

    /**
     * Whether this address may be sent marketing right now. True only when there
     * is at least one active (confirmed, not withdrawn) opt-in for it. A later
     * withdrawal on ANY row for the address is applied across the board by
     * withdrawAll(), so a stale earlier opt-in cannot resurrect a send.
     */
    public static function hasActiveConsent(string $email): bool
    {
        $email = Str::lower(trim($email));

        if ($email === '') {
            return false;
        }

        return static::query()
            ->where('email', $email)
            ->active()
            ->exists();
    }

    /** LF-1648 — linhas pendentes (por confirmar, não retiradas). */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('consented', true)
            ->whereNull('confirmed_at')
            ->whereNull('withdrawn_at');
    }

    /** LF-1648 — existe outra linha ativa com o mesmo email que a linha de $table. */
    private static function addressActiveExists($q, string $table): void
    {
        $q->select(\Illuminate\Support\Facades\DB::raw(1))
            ->from('marketing_consents as active_mc')
            ->whereColumn('active_mc.email', $table . '.email')
            ->where('active_mc.consented', true)
            ->whereNotNull('active_mc.confirmed_at')
            ->whereNull('active_mc.withdrawn_at');
    }

    /**
     * LF-1648 — linhas pendentes de um endereço que JÁ tem consentimento ativo:
     * lêem-se como confirmadas (o pedido fica como prova, sem confirmed_at).
     */
    public function scopePendingOfConfirmedAddress(Builder $query): Builder
    {
        return $query->pending()->whereExists(fn ($q) => self::addressActiveExists($q, $this->getTable()));
    }

    /** LF-1648 — pendentes de verdade: o endereço ainda não confirmou. */
    public function scopePendingAwaitingConfirmation(Builder $query): Builder
    {
        return $query->pending()->whereNotExists(fn ($q) => self::addressActiveExists($q, $this->getTable()));
    }

    /** LF-1648 — ativas, ou pendentes de um endereço já ativo («Confirmado»). */
    public function scopeActiveOrInherited(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q->active()->orWhere(fn ($p) => $p->pendingOfConfirmedAddress()));
    }

    /**
     * LF-1648 — o consentimento ativo que fazia de escudo desapareceu (processo
     * apagado, retirada com apagamento): para cada email sem linha ativa que
     * ainda tenha um pedido pendente com token, envia agora a confirmação que
     * esse pedido nunca recebeu.
     *
     * @param  iterable<string|null>  $emails
     */
    public static function sendHeldConfirmations(iterable $emails): void
    {
        foreach (collect($emails)->map(fn ($e) => Str::lower(trim((string) $e)))->filter()->unique() as $email) {
            if (self::hasActiveConsent($email)) {
                continue;
            }

            $row = static::query()->where('email', $email)->pending()
                ->whereNotNull('token')->whereNull('confirmation_sent_at')
                ->latest('id')->first();

            $row?->sendConfirmationEmail();
        }
    }

    /** Whether this address has been suppressed by a recent withdrawal. */
    public static function isSuppressed(string $email): bool
    {
        $email = Str::lower(trim($email));

        if ($email === '') {
            return false;
        }

        return static::query()
            ->where('email', $email)
            ->whereNotNull('withdrawn_at')
            ->where('withdrawn_at', '>=', now()->subDays(self::SUPPRESSION_DAYS))
            ->exists();
    }

    /** The confirmation token has aged out and can no longer be used. */
    public function confirmTokenExpired(): bool
    {
        // LF-1648 — o prazo conta desde o último envio, quando o houve: uma
        // confirmação enviada só mais tarde (o endereço já estava confirmado
        // quando o pedido chegou) não nasce caducada.
        $anchor = $this->confirmation_sent_at ?? $this->consented_at ?? $this->created_at;

        return $anchor !== null
            && $anchor->copy()->addDays(self::CONFIRM_TOKEN_TTL_DAYS)->isPast();
    }

    /**
     * Confirm the double opt-in from an actual page action. Only a pending
     * opt-in can be confirmed — a decline, an already-withdrawn row, or an
     * expired token stays as it is. The IP / user-agent are captured HERE, from
     * the confirming request, not from the original submitter. Returns true when
     * the confirmation took effect.
     */
    public function confirm(?Request $request = null): bool
    {
        if (!$this->consented || $this->withdrawn_at !== null) {
            return false;
        }

        if ($this->confirmed_at !== null) {
            // Idempotent: an already-confirmed link clicked twice is still a
            // confirmed consent, not an error. Answered BEFORE the expiry check
            // — the token's lifetime governs how long an UNCONFIRMED opt-in may
            // still be confirmed, and says nothing about one already confirmed.
            return true;
        }

        if ($this->confirmTokenExpired()) {
            return false;
        }

        $request = $request ?? request();

        $this->confirmed_at = now();
        $this->confirmed_ip = $request?->ip();
        $this->confirmed_user_agent = Str::limit((string) $request?->userAgent(), 500, '');
        $this->save();

        return true;
    }

    /**
     * Withdraw this specific consent row.
     */
    public function withdraw(): bool
    {
        if ($this->withdrawn_at !== null) {
            return true;
        }

        $this->withdrawn_at = now();
        $this->save();

        return true;
    }

    /**
     * Withdraw every consent for an address, whichever form it came in on. An
     * unsubscribe is about the person, not one submission — a click has to stop
     * all future sends, including opt-ins from other sources. Returns the number
     * of rows affected.
     *
     * Only rows that ARE consents. PR #195 keeps declines on purpose, as the
     * evidence that this address said no and as the suppression list built from
     * it. Stamping withdrawn_at on a decline would rewrite that evidence into
     * "withdrew a consent they never gave" — and, because every status read
     * tests withdrawn_at first, the admin view would report it as «Retirado»
     * and the «Recusados» filter would stop finding it.
     */
    public static function withdrawAll(string $email): int
    {
        $email = Str::lower(trim($email));

        if ($email === '') {
            return 0;
        }

        return static::query()
            ->where('email', $email)
            ->where('consented', true)
            ->whereNull('withdrawn_at')
            ->update(['withdrawn_at' => now()]);
    }

    /**
     * A URL-safe secret unique across the given column.
     */
    public static function freshToken(string $column = 'token'): string
    {
        do {
            $token = Str::random(64);
        } while (static::where($column, $token)->exists());

        return $token;
    }

    public function confirmUrl(): string
    {
        return route('marketing.confirm.show', ['token' => $this->token]);
    }

    public function unsubscribeUrl(): string
    {
        return route('marketing.unsubscribe.show', ['token' => $this->unsubscribe_token]);
    }

    /**
     * Send the double opt-in confirmation to the address itself, unless we
     * shouldn't. Gated through the Email Settings machinery like every other
     * outgoing mail (project rule LF-100094): EmailNotificationService::send only
     * delivers when the 'marketing_consent_confirmation' type is enabled.
     *
     * Anti-abuse (the public forms are an unauthenticated "email any address"
     * primitive): do NOT send when
     *   - this row is already confirmed or has no token,
     *   - the address was recently suppressed by a withdrawal, or
     *   - a confirmation for the address went out inside the cooldown window
     *     (so N submissions for one victim don't become N emails).
     * Best-effort — a mail failure must never break the lead the consent
     * travelled with.
     */
    public function sendConfirmationEmail(): void
    {
        if ($this->confirmed_at !== null || empty($this->token)) {
            return;
        }

        if (self::isSuppressed($this->email)) {
            return;
        }

        // LF-1648 — quem já confirmou não recebe outra confirmação (vale também
        // para o marketing:backfill-consent-tokens --send e outros chamadores).
        if (self::hasActiveConsent($this->email)) {
            return;
        }

        // Cooldown: any other confirmation sent for this address recently means
        // we hold off, collapsing a burst of submissions into a single mail.
        $recentlySent = static::query()
            ->where('email', $this->email)
            ->whereKeyNot($this->getKey())
            ->whereNotNull('confirmation_sent_at')
            ->where('confirmation_sent_at', '>=', now()->subMinutes(self::RESEND_COOLDOWN_MINUTES))
            ->exists();

        if ($recentlySent) {
            return;
        }

        try {
            $sent = \App\Services\EmailNotificationService::send(
                'marketing_consent_confirmation',
                [
                    'name' => $this->name,
                    'email' => $this->email,
                    'confirm_url' => $this->confirmUrl(),
                ],
                null,
                $this->email
            );

            if ($sent) {
                $this->forceFill(['confirmation_sent_at' => now()])->saveQuietly();
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to send marketing consent confirmation: ' . $e->getMessage(), [
                'consent_id' => $this->id,
            ]);
        }
    }
}

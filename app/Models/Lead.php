<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Lead extends Model
{
    use HasFactory;

    /** Pipeline stages, in display order. */
    public const STATUSES = ['novo', 'contactado', 'qualificado', 'proposta', 'ganho', 'perdido'];

    /**
     * Origem da lead (XD taxonomy). The physical `source` column now carries one
     * of these three TRUE origins; "Resgatadas" is a state (resgatada_at set),
     * not a source, so it is derived, not stored here.
     *   - pessoal    → Pessoais (a consultant's own / referral / manual lead)
     *   - centro_lf  → Centro de Leads da L&F (the central distribution pool;
     *                  also every capture from the public website without
     *                  login — contact form, financing form, simulators.
     *                  LF-100249, Ricardo 17/09/2026)
     *   - microsite  → Leads da Microsite (ONLY the per-agent microsite,
     *                  /consultor/{slug})
     */
    public const SOURCES = ['pessoal', 'centro_lf', 'microsite'];

    /**
     * Legacy → new source map so historic rows and any caller still passing the
     * Phase-1 origins resolve to the XD taxonomy instead of falling back to a
     * default. Kept in sync with the taxonomy migration's data backfill.
     */
    public const LEGACY_SOURCE_MAP = [
        'site_simulador' => 'centro_lf',
        'imobiliario' => 'pessoal',
        'manual' => 'pessoal',
        'indicacao' => 'pessoal',
    ];

    public const INTERESTS = ['seguro', 'financiamento', 'imobiliario'];

    /**
     * LF-100248 — `capture_channel` for leads created by the public financing
     * form (/financiamento). Such a lead is management-only while unassigned.
     */
    public const CHANNEL_SITE_FINANCING = 'site_financiamento';

    /**
     * LF-100249 — `capture_channel` for leads created by the public insurance
     * simulators (Vida Pleno, Vida Habitação, Saúde, Acidentes Pessoais).
     */
    public const CHANNEL_SITE_INSURANCE_SIMULATOR = 'site_simulador_seguro';

    /** Capture channels whose leads are management-only while unassigned. */
    public const MANAGEMENT_ONLY_CHANNELS = [
        self::CHANNEL_SITE_FINANCING,
        self::CHANNEL_SITE_INSURANCE_SIMULATOR,
    ];

    /**
     * Who sees, takes and assigns a management-only lead (LF-100248, same rule
     * André set for simulator leads on 05/09): SuperAdmin plus the Lead Centre's
     * company-wide roles. Kept in sync with LeadController::COMPANY_WIDE_ROLES.
     */
    public const MANAGEMENT_ROLES = [
        'SuperAdmin',
        'CEO',
        'AdministrativeCoordinator',
        'Coordinator',
        'NationalCoordinator',
        'OperationsDirector',
        'FinancialDirector',
        'MarketingDirector',
        'CreditManager',
    ];

    /**
     * Pool lifecycle for Centro de Leads da L&F:
     *   - none        → not a pool lead (pessoal / microsite owned directly)
     *   - pool        → sitting in the central pool, awaiting distribution
     *   - distributed → handed to / apanhada by a consultant, being worked
     *   - resgatada   → was distributed but not attended, recovered to the pool
     */
    public const POOL_STATES = ['none', 'pool', 'distributed', 'resgatada'];

    /** Outcome of a contact attempt. "nao_atendeu" drives the resgatada flow. */
    public const CONTACT_OUTCOMES = ['atendeu', 'nao_atendeu', 'sem_interesse', 'agendado'];

    /** A consultant may only hold this many active pool leads at once (XD: "até 5"). */
    public const MAX_ACTIVE_POOL_LEADS = 5;

    /** Unanswered attempts before a distributed pool lead is auto-recovered (resgatada). */
    public const MAX_ATTEMPTS = 3;

    protected $fillable = [
        'source',
        'capture_channel',
        'requested_capital',
        'financing_type',
        'name',
        'email',
        'phone',
        'phone_normalized',
        'interest',
        'status',
        'pool_state',
        'priority_flag',
        'rating',
        'attempt_count',
        'contact_outcome',
        'first_attempt_at',
        'distributed_at',
        'resgatada_at',
        'owner_id',
        'assigned_consultant_id',
        'created_by_id',
        'notes',
        'real_estate_lead_id',
        'proposal_id',
        'last_contacted_at',
    ];

    protected $casts = [
        'last_contacted_at' => 'datetime',
        'first_attempt_at' => 'datetime',
        'distributed_at' => 'datetime',
        'resgatada_at' => 'datetime',
        'priority_flag' => 'boolean',
        'rating' => 'integer',
        'attempt_count' => 'integer',
        'requested_capital' => 'decimal:2',
    ];

    /**
     * Portuguese digits-only normalisation: strip everything but digits, and
     * drop a leading 00 / +351 country prefix so local and international forms
     * of the same number collapse together. This is the DEDUP KEY (stored in
     * `phone_normalized`) — a bare 9-digit national number when the input is a
     * recognisable PT number, so "+351 912 653 866", "912653866" and
     * "00351912653866" all collapse to "912653866".
     */
    public static function normalisePhone(?string $phone): ?string
    {
        if (! $phone) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone);

        if ($digits === '' || $digits === null) {
            return null;
        }

        $digits = preg_replace('/^00/', '', $digits);
        $digits = preg_replace('/^351/', '', $digits);

        return $digits !== '' ? $digits : null;
    }

    /**
     * PT E.164 normalisation for the value we actually STORE and display in
     * `phone`. "912 653 866" → "+351912653866". A 12-digit 351-prefixed number
     * collapses to the same. Foreign / unrecognised numbers keep their digits
     * with a leading "+". Returns null for empty input so the caller can fall
     * back to the raw value.
     */
    public static function normaliseE164(?string $phone): ?string
    {
        if (! $phone) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $phone);
        if ($digits === '' || $digits === null) {
            return null;
        }

        $digits = preg_replace('/^00/', '', $digits);

        // 351 + 9 national digits, or a bare 9-digit PT number.
        if (preg_match('/^351(\d{9})$/', $digits, $m)) {
            return '+351' . $m[1];
        }
        if (preg_match('/^(\d{9})$/', $digits, $m)) {
            return '+351' . $m[1];
        }

        // Foreign / unknown shape — keep the digits in E.164-ish form.
        return '+' . $digits;
    }

    /**
     * Mutator: the phone column carries the normalised E.164 form so a number is
     * never persisted raw (e.g. with spaces), while `phone_normalized` carries
     * the dedup key. Runs on BOTH create and update because it fires on every
     * assignment to `phone`.
     */
    public function setPhoneAttribute($value): void
    {
        $this->attributes['phone'] = self::normaliseE164($value) ?? $value;
        $this->attributes['phone_normalized'] = self::normalisePhone($value);
    }

    // Relationships -------------------------------------------------------

    public function owner()
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function assignedConsultant()
    {
        return $this->belongsTo(User::class, 'assigned_consultant_id');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function activities()
    {
        return $this->hasMany(LeadActivity::class)->latest();
    }

    public function proposal()
    {
        return $this->belongsTo(Proposal::class, 'proposal_id');
    }

    /** LF-100249 — public insurance simulations that created or updated this lead. */
    public function simulations()
    {
        return $this->hasMany(Simulation::class, 'lead_id')->latest();
    }

    public function realEstateLead()
    {
        return $this->belongsTo(RealEstateLead::class, 'real_estate_lead_id');
    }

    // Helpers -------------------------------------------------------------

    /** Log a timeline entry for this lead. */
    public function logActivity(string $event, ?int $authorId = null, ?string $note = null, ?array $meta = null): LeadActivity
    {
        return $this->activities()->create([
            'author_id' => $authorId,
            'event' => $event,
            'note' => $note,
            'meta' => $meta,
        ]);
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'novo' => 'Novo',
            'contactado' => 'Contactado',
            'qualificado' => 'Qualificado',
            'proposta' => 'Proposta',
            'ganho' => 'Ganho',
            'perdido' => 'Perdido',
            default => Str::ucfirst($status),
        };
    }

    /** Normalise any (possibly legacy) source string into the XD taxonomy. */
    public static function normaliseSource(?string $source): string
    {
        if (in_array($source, self::SOURCES, true)) {
            return $source;
        }

        return self::LEGACY_SOURCE_MAP[$source] ?? 'pessoal';
    }

    public static function sourceLabel(string $source): string
    {
        return match (self::normaliseSource($source)) {
            'pessoal' => 'Pessoais',
            'centro_lf' => 'Centro de Leads da L&F',
            'microsite' => 'Microsite',
            default => Str::ucfirst($source),
        };
    }

    public static function poolStateLabel(?string $state): string
    {
        return match ($state) {
            'pool' => 'No centro (por distribuir)',
            'distributed' => 'Distribuída',
            'resgatada' => 'Resgatada',
            default => '—',
        };
    }

    public static function contactOutcomeLabel(?string $outcome): ?string
    {
        return match ($outcome) {
            'atendeu' => 'Atendeu',
            'nao_atendeu' => 'Não atendeu',
            'sem_interesse' => 'Sem interesse',
            'agendado' => 'Contacto agendado',
            default => null,
        };
    }

    // Origin / pool derivations ------------------------------------------

    /**
     * The XD "Origem da Lead" bucket this lead belongs to. Resgatadas wins over
     * the physical source because it is a recovered-state view, not an origin.
     */
    public function origin(): string
    {
        if ($this->resgatada_at !== null) {
            return 'resgatadas';
        }

        return match (self::normaliseSource($this->source)) {
            'centro_lf' => 'centro_lf',
            'microsite' => 'microsite',
            default => 'pessoais',
        };
    }

    /** A short human reference shown on the card / detail (XD "Nº MKT/GC 1234"). */
    public function reference(): string
    {
        $prefix = match ($this->origin()) {
            'microsite' => 'MKT',
            'centro_lf', 'resgatadas' => 'GC',
            default => 'PS',
        };

        return $prefix . ' ' . str_pad((string) $this->id, 4, '0', STR_PAD_LEFT);
    }

    /** True when the lead is available in the central pool for anyone to take. */
    public function isAvailableInPool(): bool
    {
        return $this->assigned_consultant_id === null
            && in_array($this->pool_state, ['pool', 'resgatada'], true);
    }

    public function isResgatada(): bool
    {
        return $this->resgatada_at !== null;
    }

    /** Query scope: leads currently sitting in the pool, ready to be taken. */
    public function scopeAvailableInPool($query)
    {
        return $query->whereNull('assigned_consultant_id')
            ->whereIn('pool_state', ['pool', 'resgatada']);
    }

    /**
     * A lead that belongs to nobody: no owner and no assigned consultant. These
     * are visible to EVERY user (Ricardo, 26/08) — a lead captured from the
     * public site has neither, and a lead nobody can see is a lead nobody works.
     */
    public function isUnowned(): bool
    {
        return $this->owner_id === null && $this->assigned_consultant_id === null;
    }

    /** Query scope counterpart of isUnowned(). */
    public function scopeUnowned($query)
    {
        return $query->whereNull('owner_id')->whereNull('assigned_consultant_id');
    }

    /**
     * LF-100248 — an unassigned lead from the public financing form (and, since
     * LF-100249, the public insurance simulators): only management
     * (MANAGEMENT_ROLES) may see, take or assign it. Once assigned it
     * is an ordinary lead for the assignee and their structure.
     */
    public function isManagementOnly(): bool
    {
        return in_array($this->capture_channel, self::MANAGEMENT_ONLY_CHANNELS, true)
            && $this->assigned_consultant_id === null;
    }

    /** Query scope: drop the management-only leads (see isManagementOnly()). */
    public function scopeWithoutManagementOnly($query)
    {
        return $query->where(function ($q) {
            $q->whereNull('capture_channel')
                ->orWhereNotIn('capture_channel', self::MANAGEMENT_ONLY_CHANNELS)
                ->orWhereNotNull('assigned_consultant_id');
        });
    }

    public static function isManagementRole(?string $role): bool
    {
        return in_array($role, self::MANAGEMENT_ROLES, true);
    }

    /** How many active (not won/lost) pool leads a consultant currently holds. */
    public static function activePoolLeadCount(int $userId): int
    {
        return static::query()
            ->where('assigned_consultant_id', $userId)
            ->where('pool_state', 'distributed')
            ->whereNotIn('status', ['ganho', 'perdido'])
            ->count();
    }

    public static function canHoldMorePoolLeads(int $userId): bool
    {
        return static::activePoolLeadCount($userId) < self::MAX_ACTIVE_POOL_LEADS;
    }

    // Pool transitions ----------------------------------------------------

    /**
     * Hand a pool lead to a consultant ("apanhar" / director distribution). Caps
     * the consultant at MAX_ACTIVE_POOL_LEADS unless the cap is explicitly waived
     * (a director override). Throws \DomainException when the cap is hit.
     */
    public function distributeTo(int $consultantId, ?int $byId = null, bool $enforceCap = true): void
    {
        $wasResgatada = $this->isResgatada();

        // Wrap the cap check + assignment in a transaction and take a row-level
        // lock on the target's active pool leads, so two simultaneous "apanhar"
        // requests can't both pass a stale count and push the consultant over the
        // MAX_ACTIVE_POOL_LEADS cap (check-then-act race). Best-effort backstop —
        // the application-level check in the controller still runs first.
        DB::transaction(function () use ($consultantId, $enforceCap) {
            if ($enforceCap) {
                $activeCount = static::query()
                    ->where('assigned_consultant_id', $consultantId)
                    ->where('pool_state', 'distributed')
                    ->whereNotIn('status', ['ganho', 'perdido'])
                    ->lockForUpdate()
                    ->count();

                if ($activeCount >= self::MAX_ACTIVE_POOL_LEADS) {
                    throw new \DomainException('Máximo de leads ativas atingido para este consultor.');
                }
            }

            $this->assigned_consultant_id = $consultantId;
            $this->pool_state = 'distributed';
            $this->distributed_at = now();
            $this->save();
        });

        $this->logActivity('distributed', $byId, null, [
            'to_id' => $consultantId,
            'self' => $byId === $consultantId,
            'from_resgatada' => $wasResgatada,
        ]);
    }

    /**
     * Record a contact attempt. The first attempt stamps first_attempt_at (XD
     * "1ª tentativa"). A "não atendeu" outcome that reaches MAX_ATTEMPTS on a
     * distributed pool lead auto-recovers it to the pool (resgatada). Returns
     * true when the attempt triggered a rescue.
     */
    public function recordAttempt(string $outcome, ?int $authorId = null, ?string $note = null): bool
    {
        // Atomic DB-level increment (SET attempt_count = attempt_count + 1) so
        // concurrent attempts can't clobber each other with a stale read; it also
        // syncs the in-memory value for the MAX_ATTEMPTS check below.
        $this->increment('attempt_count');

        if ($this->first_attempt_at === null) {
            $this->first_attempt_at = now();
        }
        $this->contact_outcome = $outcome;
        $this->last_contacted_at = now();

        // A successful contact on a brand-new lead moves it forward.
        if ($outcome !== 'nao_atendeu' && $this->status === 'novo') {
            $this->status = 'contactado';
        }
        $this->save();

        $this->logActivity('attempt', $authorId, $note, [
            'outcome' => $outcome,
            'outcome_label' => self::contactOutcomeLabel($outcome),
            'attempt' => $this->attempt_count,
        ]);

        // Whether this lead came out of the central pool is a fact about its
        // POOL STATE, never about `source` — `source` is an editable field on
        // the detail screen, so keying on it let a consultant switch "Origem"
        // to Pessoais and put the lead permanently beyond recovery. Now that
        // public captures land in the pool too, they are covered by the same
        // rule: only leads that were actually distributed can be recovered.
        $isPoolLead = $this->pool_state === 'distributed';

        if ($outcome === 'nao_atendeu'
            && $this->attempt_count >= self::MAX_ATTEMPTS
            && $isPoolLead) {
            $this->resgatar($authorId, 'Sem resposta após ' . $this->attempt_count . ' tentativas.');

            return true;
        }

        return false;
    }

    /**
     * Recover an unattended lead back to the central pool (resgatada): the
     * previous consultant is released, the lead is flagged resgatada and becomes
     * available for redistribution.
     */
    public function resgatar(?int $authorId = null, ?string $reason = null): void
    {
        $previous = $this->assigned_consultant_id;

        $this->assigned_consultant_id = null;
        $this->pool_state = 'resgatada';
        $this->resgatada_at = now();
        $this->save();

        $this->logActivity('resgatada', $authorId, $reason, [
            'from_id' => $previous,
            'attempts' => (int) $this->attempt_count,
        ]);
    }
}

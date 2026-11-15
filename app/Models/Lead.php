<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Lead extends Model
{
    use HasFactory;

    /**
     * LF-100637 — não é coluna: esta captura pública casou com a lead por um
     * contacto sem os restantes, por isso a lead não mudou e os contactos da
     * submissão não estão confirmados. Os avisos à equipa têm de o dizer.
     */
    public bool $captureContactsUnconfirmed = false;

    /** Pipeline stages, in display order. */
    public const STATUSES = ['novo', 'contactado', 'qualificado', 'proposta', 'ganho', 'perdido'];

    /**
     * LF-100376: a frase da recusa quando a lead (ou o pedido do site
     * imobiliário que a trouxe) é de um processo «Recusado RGPD».
     *
     * LF-100570: the stage is reached three ways — consent never signed
     * (rgpd:check-expired), refused on the public page, or withdrawn after
     * signing — and only the withdrawal purges the lead. The sentence names
     * the stage only, so it is true in all three.
     */
    public const RGPD_REFUSED_EDIT_REFUSAL = 'Este processo está em «Recusado RGPD»: os dados desta lead já não podem ser editados.';

    /**
     * Estados FECHADOS do pipeline: a lead deixou de ser trabalhada (ganha ou
     * perdida). É o mesmo par que o teto de leads ativas já descontava
     * (activePoolLeadCount); a LF-1137 (decisão do André, 05/09, tarde) usa-o
     * para saber se uma pessoa que volta a simular acrescenta a simulação à
     * lead aberta que tem ou ganha uma lead NOVA (as fechadas ficam como
     * estão — ver LeadPerson).
     */
    public const CLOSED_STATUSES = ['ganho', 'perdido'];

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
     *   - simulador_credito → Simulador de Crédito público (/simular-credito),
     *     LF-1137: a pessoa que simulou e pediu contacto. A simulação em si
     *     vive em lead_credit_simulations (1:1, ver creditSimulation()).
     */
    public const SOURCES = ['pessoal', 'centro_lf', 'microsite', 'simulador_credito'];

    /** Origem das leads do simulador de crédito público (LF-1137). */
    public const SOURCE_CREDIT_SIMULATOR = 'simulador_credito';

    /**
     * Revisão #286 — as origens que se podem ESCOLHER ao criar ou editar uma
     * lead à mão. «Simulador de Crédito» não é uma delas: é um facto (a
     * pessoa passou pelo simulador público e a simulação está em
     * lead_credit_simulations), só o fluxo público e a migração a atribuem.
     * Sem isto, quem tinha uma lead do simulador atribuída podia mudar-lhe a
     * origem para «Pessoais» e tirá-la do separador da direção (e do dedupe:
     * a simulação seguinte da mesma pessoa virava um segundo cartão); e uma
     * lead pessoal marcada à mão como «Simulador» entrava na regra de
     * reabertura sem nunca ter tido simulação.
     */
    public const MANUAL_SOURCES = ['pessoal', 'centro_lf', 'microsite'];

    /**
     * O nome com que uma captura pública SEM nome fica registada
     * (LeadCaptureService). É um marcador da lead, não um nome: a pessoa
     * (LeadPerson) ignora-o — revisão v2 do #286.
     */
    public const PLACEHOLDER_NAME = 'Sem nome';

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
     * form (/financiamento). Metadata only; does not affect visibility
     * (LF-100251 unified every unowned public-site lead under the general pool
     * rule — see isUnowned()).
     */
    public const CHANNEL_SITE_FINANCING = 'site_financiamento';

    /**
     * LF-100249 — `capture_channel` for leads created by the public insurance
     * simulators (Vida Pleno, Vida Habitação, Saúde, Acidentes Pessoais).
     * Metadata only; does not affect visibility (LF-100251).
     */
    public const CHANNEL_SITE_INSURANCE_SIMULATOR = 'site_simulador_seguro';

    /**
     * LF-100054 — `capture_channel` for leads that came from a Meta lead ad
     * (Facebook/Instagram), through the webhook + meta-leads:process. Source
     * stays centro_lf (a paid-campaign lead is a Lead Centre lead).
     */
    public const CHANNEL_META_LEAD_ADS = 'meta_lead_ads';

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
        'real_estate_campaign_id',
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

    /**
     * LF-1137 (decisão do André, 05/09, tarde) — toda a lead nova, de
     * qualquer origem (simulador, captura pública, criação manual), nasce
     * ligada à sua PESSOA (LeadPerson): encontrada por email OU telefone, ou
     * criada agora. Quem já traz `person_id` (o simulador, que precisa da
     * pessoa antes de decidir se acrescenta ou cria) não é tocado. Uma lead
     * sem contacto nenhum fica sem pessoa.
     */
    protected static function booted(): void
    {
        static::creating(function (Lead $lead) {
            if ($lead->person_id === null) {
                $lead->person_id = LeadPerson::resolveFor($lead->email, $lead->phone, $lead->name)?->id;
            }
        });
    }

    // Relationships -------------------------------------------------------

    /** LF-1137 — a pessoa por trás desta lead (ver LeadPerson). */
    public function person()
    {
        return $this->belongsTo(LeadPerson::class, 'person_id');
    }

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

    /**
     * A campanha de imobiliário que trouxe esta lead (LF-100243), quando veio
     * de uma. A lead continua a ser uma lead do Centro de Leads como todas as
     * outras — isto é só a origem.
     */
    public function realEstateCampaign()
    {
        return $this->belongsTo(RealEstateCampaign::class, 'real_estate_campaign_id');
    }

    // ------------------------------------------------------- visibilidade

    /** Papéis que veem todas as leads da empresa, independentemente do dono. */
    public const COMPANY_WIDE_ROLES = [
        'CEO', 'AdministrativeCoordinator', 'Coordinator', 'NationalCoordinator',
        'OperationsDirector', 'FinancialDirector', 'MarketingDirector', 'CreditManager',
    ];

    /** Papéis que só veem as suas próprias leads. */
    public const OWN_ONLY_ROLES = ['Consultant', 'Trainee', 'RealEstateAgent'];

    /**
     * Os ids de utilizador cujas leads este utilizador pode ver. `null` = sem
     * limite (toda a empresa).
     *
     * **Vive aqui e não no LeadController desde a LF-100243**, porque deixou de
     * haver um ecrã só a fazer esta pergunta: o cartão de campanhas do processo
     * de imobiliário mostra as leads de uma campanha, e estava a mostrá-las
     * sem filtro nenhum. Medido: um Gestor(a) de Imobiliário via 1 lead no
     * cartão e 0 no Centro de Leads, para a mesma campanha. Dois ecrãs a
     * discordar sobre o que um papel pode ver é como se contorna uma regra de
     * visibilidade sem ninguém dar por isso.
     */
    public static function visibleScopeIds(?User $user): ?array
    {
        if (! $user) {
            return [];
        }

        // LF-100640 — o Formando está sempre em modo de treino
        // (MockModeService::isMockModeEnabled() é hasRole('Trainee')) e só chega
        // a dados fictícios: não vê nenhuma lead real, nem da bolsa nem sem dono.
        if ($user->hasRole('Trainee')) {
            return [];
        }

        // LF-100503 — decide pela UNIÃO dos papéis (o `assignRole` acumula),
        // não pelo primeiro: `getRoleNames()->first()` sai pela ordem do id do
        // papel, e um [Consultor + Super Gestor(a) de Crédito] ficava só com as
        // suas. Os três âmbitos estão encaixados (empresa ⊇ estrutura ⊇ o
        // próprio), por isso a união é o âmbito do papel mais lato: um papel da
        // empresa chega; só se fica nas suas quando TODOS os papéis são desses.
        $roles = $user->getRoleNames();

        if ($roles->intersect(self::COMPANY_WIDE_ROLES)->isNotEmpty()) {
            return null;
        }

        if ($roles->isNotEmpty() && $roles->diff(self::OWN_ONLY_ROLES)->isEmpty()) {
            return [$user->id];
        }

        return $user->getAllSubordinates()->pluck('id')->push($user->id)->unique()->values()->all();
    }

    /**
     * O escopo de visibilidade das leads, em query.
     *
     * Além das suas e das da sua estrutura, toda a gente vê as leads que estão
     * no Centro de Leads da L&F por distribuir e as que não pertencem a
     * ninguém (garantia do Ricardo, 26/08: uma lead sem dono é visível a
     * todos, senão as capturas do site público não chegavam a quem as trabalha).
     */
    public function scopeVisibleTo($query, ?User $user)
    {
        return $query->visibleToScopeIds(self::visibleScopeIds($user));
    }

    /** O mesmo filtro a partir dos ids já calculados (evita recalcular). */
    public function scopeVisibleToScopeIds($query, ?array $scopeIds)
    {
        if ($scopeIds === null) {
            return $query;
        }

        // LF-100640 — âmbito vazio (o Formando, ou sem utilizador) = nenhuma
        // lead; sem isto a bolsa e as leads sem dono continuavam a entrar.
        if ($scopeIds === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function ($q) use ($scopeIds) {
            $q->whereIn('owner_id', $scopeIds)
                ->orWhereIn('assigned_consultant_id', $scopeIds)
                ->orWhere(fn ($p) => $p->availableInPool())
                ->orWhere(fn ($p) => $p->unowned());
        });
    }

    public function activities()
    {
        // Desempate pelo id: uma reabertura escreve várias entradas no mesmo
        // segundo e a cronologia tem de as mostrar pela ordem em que aconteceram.
        return $this->hasMany(LeadActivity::class)->latest()->orderByDesc('id');
    }

    public function proposal()
    {
        return $this->belongsTo(Proposal::class, 'proposal_id');
    }

    /**
     * LF-100376: algum destes processos está numa etapa trancada pela retirada
     * de consentimento (Proposal::WRITE_LOCKED_STAGES)? Com `$lock`, lê a etapa
     * debaixo do mesmo bloqueio da linha do processo que a retirada usa
     * (lockForUpdate, dentro da transação de quem chama): uma edição que corra
     * ao lado da retirada ou vê a etapa nova, ou grava antes de o expurgo a
     * apagar.
     *
     * @param iterable<int|null> $proposalIds
     */
    public static function anyProcessRgpdLocked(iterable $proposalIds, bool $lock = false): bool
    {
        $ids = collect($proposalIds)->filter()->map(fn ($id) => (int) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return false;
        }

        $query = Proposal::whereIn('id', $ids->all());
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->pluck('stage')->contains(fn ($stage) => in_array($stage, Proposal::WRITE_LOCKED_STAGES, true));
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

    /**
     * LF-1137 — a simulação que trouxe esta lead do simulador de crédito
     * público (só nas leads de origem `simulador_credito`). Apagar a lead
     * apaga-a em cascata.
     */
    public function creditSimulation()
    {
        return $this->hasOne(LeadCreditSimulation::class);
    }

    public function isFromCreditSimulator(): bool
    {
        return $this->source === self::SOURCE_CREDIT_SIMULATOR;
    }

    /**
     * O nome a mostrar: uma lead do simulador pode não ter nome (#267 — nasce
     * só com email ou só com telefone). Nunca inventamos um; o ecrã mostra o
     * contacto que existe, e em último caso a referência.
     */
    public function displayName(): string
    {
        $name = trim((string) $this->name);
        if ($name !== '') {
            return $name;
        }

        return $this->email ?: ($this->phone ?: $this->reference());
    }

    /**
     * O estado de marketing desta pessoa, lido do registo canónico (#209).
     *
     * Quatro respostas, e a diferença entre elas tem peso legal:
     *   'confirmed' — deu, confirmou pelo email e não retirou. É a ÚNICA que
     *                 autoriza um envio (ver MarketingConsent::isActive);
     *   'pending'   — carregou na caixa mas nunca confirmou o duplo opt-in;
     *   'withdrawn' — retirou, pelo link de cancelamento ou pelo painel;
     *   'declined'  — respondeu que não;
     *   'no_email'  — carregou na caixa mas a lead só tem telefone
     *                 (LF-100180): o duplo opt-in é por email, por isso não
     *                 há confirmação possível. Não autoriza envio nenhum e
     *                 não fica «pendente» para sempre;
     *   'unknown'   — nunca foi perguntado (lead sem passo de contacto do
     *                 simulador e sem linha no registo).
     *
     * Lê-se a linha que decide o email (MarketingConsent::decidingFor) em vez
     * da caixa gravada na simulação, porque a caixa congela a submissão e não
     * acompanha nem a confirmação nem a retirada. LF-100569: an active row
     * decides over a newer unconfirmed one or a newer «no», as
     * MarketingConsent::hasActiveConsent() does for sends; otherwise the most
     * recent answer (latestFor(), #195/#209).
     * Sem email (lead só com telefone) ou sem linha no registo, a caixa da
     * simulação é a única prova: um «sim» sem confirmação vale «por
     * confirmar», nunca «Sim» — e, sem email, «sem email para confirmar».
     */
    public function marketingState(): string
    {
        $fromFlag = $this->marketingStateFallback();

        $email = mb_strtolower(trim((string) $this->email));
        if ($email === '') {
            return $fromFlag;
        }

        return self::marketingStateFrom(MarketingConsent::decidingFor($email), $fromFlag);
    }

    /**
     * LF-1402 — a mesma decisão do marketingState() a partir da linha que
     * decide, já carregada (a lista do Centro de Leads carrega-as todas de uma
     * vez, MarketingConsent::decidingForEmails). `$fallback` é o que vale sem
     * linha no registo: a caixa da simulação, ou 'unknown'.
     */
    public static function marketingStateFrom(?MarketingConsent $consent, string $fallback = 'unknown'): string
    {
        return $consent ? $consent->leadCentreState() : $fallback;
    }

    /**
     * LF-1402 — o marketingState() com as linhas do registo já carregadas
     * (MarketingConsent::decidingForEmails, chave = email em minúsculas).
     */
    public function marketingStateUsing(\Illuminate\Support\Collection $decidingByEmail): string
    {
        $email = mb_strtolower(trim((string) $this->email));

        return self::marketingStateFrom(
            $email === '' ? null : $decidingByEmail->get($email),
            $this->marketingStateFallback()
        );
    }

    /**
     * LF-1402 — o estado lido só das linhas ligadas a esta lead
     * (MarketingConsent::decidingLinkedToLeads, chave = id da lead). É o que vê
     * quem não tem o registo inteiro: nada que venha de outro formulário com o
     * mesmo email.
     */
    public function marketingStateLinked(\Illuminate\Support\Collection $linkedByLeadId): string
    {
        return self::marketingStateFrom($linkedByLeadId->get($this->id), $this->marketingStateFallback());
    }

    /**
     * O que vale sem linha no registo: a caixa da simulação, ou 'unknown'.
     * LF-100180 — um «sim» numa lead sem email é 'no_email', não 'pending':
     * sem email não há duplo opt-in, e o pendente nunca se resolvia. Fica
     * aqui, e não só no marketingState(), porque a lista, o detalhe e o filtro
     * do Centro de Leads (LeadConsentController::marketingStates) passam por
     * marketingStateUsing()/marketingStateLinked(), não pelo marketingState().
     */
    private function marketingStateFallback(): string
    {
        $simulation = $this->relationLoaded('creditSimulation') ? $this->creditSimulation : $this->creditSimulation()->first();
        $flag = $simulation?->marketing_consent;

        if ($flag === null) {
            return 'unknown';
        }

        if (! $flag) {
            return 'declined';
        }

        return trim((string) $this->email) === '' ? 'no_email' : 'pending';
    }

    /** LF-1402 — os valores do filtro «Marketing» do Centro de Leads. */
    public const MARKETING_STATES = ['confirmed', 'pending', 'no_email', 'withdrawn', 'declined', 'unknown'];

    /** Como se escreve cada marketingState() em português (ecrã e CSV). */
    public static function marketingStateLabel(string $state): string
    {
        return match ($state) {
            'confirmed' => 'Sim (confirmado)',
            'pending' => 'Pendente de confirmação',
            'no_email' => 'Sem email para confirmar',
            'withdrawn' => 'Retirado',
            'declined' => 'Não',
            default => 'Sem registo',
        };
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
            'simulador_credito' => 'Simulador de Crédito',
            default => Str::ucfirst($source),
        };
    }

    /**
     * The «Origem» a person reads for THIS lead (LF-100243). A lead registered
     * from a real-estate campaign keeps `source = pessoal` — the Centro de
     * Leads tabs, reports and filters are built on that taxonomy and stay
     * untouched — but it reads «Campanha de Imobiliário», not «Pessoais».
     * Keyed on `capture_channel`, which survives the campaign being deleted.
     */
    public function displaySourceLabel(): string
    {
        return $this->capture_channel === \App\Http\Controllers\RealEstateProcessController::CAMPAIGN_LEAD_CHANNEL
            ? 'Campanha de Imobiliário'
            : self::sourceLabel((string) $this->source);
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
            'simulador_credito' => 'simulador',
            default => 'pessoais',
        };
    }

    /** A short human reference shown on the card / detail (XD "Nº MKT/GC 1234"). */
    public function reference(): string
    {
        $prefix = match ($this->origin()) {
            'microsite' => 'MKT',
            'simulador' => 'SIM',
            'centro_lf', 'resgatadas' => 'GC',
            default => 'PS',
        };

        return $prefix . ' ' . str_pad((string) $this->id, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Os `pool_state` de uma lead que está no centro à espera de quem a apanhe.
     * Uma lista só, para isAvailableInPool(), scopeAvailableInPool() e o
     * separador Centro LF (scopeInLeadCentreTab) não discordarem (LF-100481).
     */
    public const POOL_AVAILABLE_STATES = ['pool', 'resgatada'];

    /** True when the lead is available in the central pool for anyone to take. */
    public function isAvailableInPool(): bool
    {
        return $this->assigned_consultant_id === null
            && in_array($this->pool_state, self::POOL_AVAILABLE_STATES, true);
    }

    public function isResgatada(): bool
    {
        return $this->resgatada_at !== null;
    }

    /** A lead está fechada (ganha ou perdida)? Ver CLOSED_STATUSES. */
    public function isClosed(): bool
    {
        return in_array($this->status, self::CLOSED_STATUSES, true);
    }

    /**
     * Quando é que a lead foi fechada: a data da última mudança de estado na
     * cronologia (a que a levou a ganha/perdida). Null numa lead aberta; sem
     * entrada na cronologia (fecho feito fora do ecrã) vale o updated_at.
     */
    public function closedAt(): ?\Illuminate\Support\Carbon
    {
        if (! $this->isClosed()) {
            return null;
        }

        $change = $this->activities()->where('event', 'status_changed')->first();

        return $change?->created_at ?? $this->updated_at;
    }

    /** Query scope: leads fechadas (ganhas ou perdidas). */
    public function scopeClosed($query)
    {
        return $query->whereIn('status', self::CLOSED_STATUSES);
    }

    /** Query scope: leads ainda a ser trabalhadas. */
    public function scopeOpen($query)
    {
        return $query->whereNotIn('status', self::CLOSED_STATUSES);
    }

    /** Query scope: leads currently sitting in the pool, ready to be taken. */
    public function scopeAvailableInPool($query)
    {
        return $query->whereNull('assigned_consultant_id')
            ->whereIn('pool_state', self::POOL_AVAILABLE_STATES);
    }

    /**
     * LF-100481 — o separador «Centro de Leads da L&F»: as leads que vieram do
     * Centro LF e, de qualquer origem, as resgatadas que estão de volta ao
     * centro para serem apanhadas. Sem a segunda parte, uma resgatada contava
     * como disponível (scopeAvailableInPool, «Apanhar») mas só aparecia em
     * «Todas», e as mensagens do resgate diziam «devolvida ao centro».
     * O «está no centro» é o MESMO scopeAvailableInPool, não uma cópia.
     */
    public function scopeInLeadCentreTab($query)
    {
        return $query->where(fn ($q) => $q
            ->where('source', 'centro_lf')
            ->orWhere(fn ($r) => $r->whereNotNull('resgatada_at')->availableInPool()));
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
     * GANCHO DE RETENÇÃO (LF-100135) — NÃO apaga nada.
     *
     * As leads do simulador de crédito que JÁ passaram do prazo de retenção
     * configurado em config('credit_simulator.lead_retention_months').
     * Enquanto esse prazo for null — a política do §6 ainda não foi decidida —
     * devolve deliberadamente um conjunto VAZIO: nenhuma rotina construída
     * sobre ele pode apagar leads por engano. Quando a LF-100135 fixar o
     * prazo: configurar os meses e escrever o comando que apaga estas leads
     * pela mesma via do LeadController::destroy (com a linha de auditoria).
     */
    public function scopeCreditSimulatorRetentionDue($query, ?int $months = null)
    {
        $months = $months ?? config('credit_simulator.lead_retention_months');

        if (! $months || $months < 1) {
            return $query->whereRaw('1 = 0');
        }

        return $query
            ->where('source', self::SOURCE_CREDIT_SIMULATOR)
            ->where('created_at', '<', now()->subMonths($months));
    }

    /** How many active (not won/lost) pool leads a consultant currently holds. */
    public static function activePoolLeadCount(int $userId): int
    {
        return static::query()
            ->where('assigned_consultant_id', $userId)
            ->where('pool_state', 'distributed')
            ->whereNotIn('status', self::CLOSED_STATUSES)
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
                    ->whereNotIn('status', self::CLOSED_STATUSES)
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

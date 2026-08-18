<?php

namespace App\Models;

use App\Services\ProcessAssignmentService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Proposal extends Model
{
    use HasFactory;
    protected $guarded = [];

    protected $casts = [
        'assigned_at' => 'datetime',
        'creator_id' => 'integer',
        'assigned_id' => 'integer',
        'credit_manager_id' => 'integer',
        'business_partner_id' => 'integer',
        'business_sector_id' => 'integer',
        'proposal_status_id' => 'integer',
        'docs_request_sent_at' => 'datetime',
        'docs_submitted_at' => 'datetime',
        'docs_approved_at' => 'datetime',
        'docs_last_rejection_at' => 'datetime',
        'docs_request_send_failed' => 'boolean',
        'pending_side_manual' => 'boolean',
        'escriturado_at' => 'datetime',
    ];

    /**
     * Maps each workflow stage to the side responsible for the next action
     * (Cliente, GC = gestão de crédito, Banco, C = consultor). Terminal stages
     * map to null — the pending_side is frozen at whatever it was when the
     * process closed, since there's no further pending action.
     */
    public const STAGE_TO_PENDING_SIDE = [
        'Novo'                          => 'C',
        'RGPD enviado'                  => 'Cliente',
        'RGPD Submetido'                => 'GC',
        'Documentos requisitados'       => 'Cliente',
        'Documentos em validação'       => 'GC',
        'Documentos Aprovados'          => 'GC',
        'Simulação banco'               => 'Banco',
        'Simulação de Bancos Enviada'   => 'Cliente',
        'Banco Selecionado'             => 'Banco',
        'Crédito Aprovado'              => 'Cliente',
        'Escrituras Agendada'           => 'Banco',
        'Escriturado'                   => null,
        'Cancelado'                     => null,
        'Descontinuado'                 => null,
        'Recusado RGPD'                 => null,
    ];

    /**
     * Stages where the process is still inside the RGPD consent phase. The
     * consent clock (reminders + auto-refusal) only applies here: a process
     * that moved past RGPD (manual override, consent collected offline) or
     * already ended must never be flipped to 'Recusado RGPD' by the cron —
     * client decision 2026-07-23 after the first live run refused
     * advanced/closed processes.
     */
    public const RGPD_PENDING_STAGES = ['Novo', 'RGPD enviado', 'RGPD Submetido'];

    public static function pendingSideForStage(?string $stage): ?string
    {
        return self::STAGE_TO_PENDING_SIDE[$stage] ?? null;
    }

    /**
     * Keep pending_side in sync with stage. Whenever the stage column changes
     * (via service, controller or any other path), the side flips automatically
     * to whoever owns the next action — without anyone having to click on the
     * cartão "De que lado estão as pendências?". Terminal stages leave the
     * existing pending_side untouched.
     */
    protected static function booted(): void
    {
        static::saving(function (Proposal $proposal) {
            // Manual override always wins: when the pending_side was set by hand
            // (pending_side_manual = true) the stage-driven auto-sync is skipped.
            if ($proposal->isDirty('stage') && !$proposal->pending_side_manual) {
                $side = self::pendingSideForStage($proposal->stage);
                if ($side !== null) {
                    $proposal->pending_side = $side;
                }
            }

            // A credit process is numbered from the moment it exists, not when
            // it starts moving. Client request 2026-07-29: the number is what
            // the client is told to quote when following up, so it has to be
            // there before the deed — before anything, in fact.
            //
            // This lives on saving() rather than creating() on purpose: it also
            // catches any legacy row saved without a number, so nothing can
            // travel the funnel as "N/A" again. Once every credit proposal is
            // numbered the extra query only ever runs on creation.
            //
            // Credit only. Insurance proposals (sector 1) have never carried an
            // LFS number and none of the 91 in the database has one; numbering
            // them now would be a change nobody asked for.
            if (!$proposal->number
                && (int) $proposal->business_sector_id === ProcessAssignmentService::SECTOR_CREDIT
            ) {
                $proposal->number = self::generateNumber();
            }
        });
    }

    /**
     * The continuous sequence starts above this value. Client request
     * 2026-08-10: numbers should convey scale, so the first one is 5001
     * rather than 001. Legacy per-month numbers never went past 3 digits,
     * so the two ranges cannot collide.
     */
    private const NUMBER_SEQUENCE_FLOOR = 5000;

    /**
     * Next process number: a bare sequence number ("5001", "5002", …).
     *
     * Was duplicated verbatim as a private method in ProcessManagementController
     * and FinancialEscrituradosController; both now call this, as does the
     * generate-proposal-number endpoint behind the "sugerir número" button.
     *
     * The sequence is GLOBAL and CONTINUOUS — it never resets, not monthly,
     * not yearly. Client decision 2026-08-10 (second iteration, same day):
     * the LFS prefix and the month are dropped entirely; the reference is
     * only the number.
     *
     * Legacy numbers (LFS.{mm}.{001..N}, per-month sequences up to 3 digits)
     * are left untouched; the max is computed across every existing number —
     * SUBSTRING_INDEX handles both formats, returning the whole value when
     * there is no dot — and lifted to the 5000 floor, so the first number
     * under this scheme is 5001.
     *
     * Known limit: the read and the insert are not atomic, so two processes
     * created in the same instant can compute the same number. The column has
     * no unique index to catch it. Never observed since numbering started in
     * April 2025.
     */
    public static function generateNumber(): string
    {
        $last = self::whereNotNull('number')
            ->where('number', '!=', '')
            ->orderByRaw("CAST(SUBSTRING_INDEX(number, '.', -1) AS UNSIGNED) DESC")
            ->first();

        $lastSeq = $last ? (int) Str::afterLast($last->number, '.') : 0;

        return (string) (max($lastSeq, self::NUMBER_SEQUENCE_FLOOR) + 1);
    }

    public function businessSector()
    {
        return $this->belongsTo(BusinessSector::class);
    }

    public function status()
    {
        return $this->belongsTo(ProposalStatus::class,  'proposal_status_id');
    }

    public function proposalStatusHistory()
    {
        return $this->hasMany(ProposalStatusHistory::class);
    }

    public function creator() {
        return $this->belongsTo(User::class,  'creator_id');
    }

    public function assignee() {
        return $this->belongsTo(User::class, 'assigned_id');
    }

    /**
     * Gestor(a) de Crédito assigned to this credit process (LF-148). NULL means
     * nobody is assigned yet — NOT that the Super Gestor(a) de Crédito owns it.
     * Those processes sit in the "Por Atribuir" triage queue until someone
     * assigns them explicitly.
     */
    public function creditManager() {
        return $this->belongsTo(User::class, 'credit_manager_id');
    }

    /**
     * Parceiro(a) de Negócio associado a este processo de crédito — um CONTACTO
     * reutilizável (business_partners), não um utilizador (decisão da reunião
     * de 13/08: o parceiro não tem login). NULL = sem parceiro. Serve de
     * destinatário (email) das mensagens do canal do processo; o mesmo contacto
     * pode estar associado a vários processos.
     */
    public function businessPartner() {
        return $this->belongsTo(BusinessPartner::class, 'business_partner_id');
    }

    /**
     * Consultor responsável pelo processo: o atribuído (assigned_id) se existir,
     * senão o criador. Usa queries explícitas em vez de acesso lazy porque
     * preventLazyLoading está ativo fora de produção e o BaseNotification faz
     * unsetRelations() antes de serializar para a queue.
     */
    public function responsibleConsultant(): ?User
    {
        return $this->assignee()->first() ?? $this->creator()->first();
    }

    /**
     * LEGACY structure-based lookup, predating LF-148: climbs the responsible
     * consultant's supervisor chain until it finds a CreditTeamManager (the GC
     * of that consultant's structure), falling back to the CreditManager
     * ("Super Gestor(a) de Crédito") when there is no team.
     *
     * NOT the same thing as creditManager() / credit_manager_id, which is the
     * explicit assignment LF-148 introduced and the source of truth everywhere
     * else. Only the funding-deeded-client email still uses this — it was left
     * on the old model deliberately, so the two can disagree on a process whose
     * assignment does not match its structure.
     *
     * loadMissing/explicit queries because preventLazyLoading is on outside
     * production.
     */
    public function responsibleCreditManager(): ?User
    {
        $node = $this->responsibleConsultant();
        for ($i = 0; $node && $i < 10; $i++) {
            $node->loadMissing('roles');
            if ($node->hasRole('CreditTeamManager')) {
                return $node;
            }
            $node = $node->supervisor()->first();
        }

        return User::whereHas('roles', fn ($q) => $q->where('name', 'CreditManager'))
            ->orderBy('id')->first();
    }

    /**
     * Id of the Diretor(a) de Distrito Júnior whose structure this process
     * belongs to, or NULL when there is none (LF-148).
     *
     * Exists as an accessor so EmailNotificationService can target him with the
     * ordinary `user_related` recipient type — that resolver does a plain
     * property read on the model, so no changes to the notification plumbing
     * are needed, and the recipient resolves to a User, which means the notice
     * goes out by email AND in-app like every other one.
     *
     * Climbs the same supervisor chain that decides what the DDJ may assign
     * (User::getTeamMembers on JuniorDistrictDirector), so the notified person
     * is always the one who can act on it. Website submissions have no creator,
     * so they climb nothing and resolve to NULL — the send is then skipped.
     *
     * Bounded loop + loadMissing for the same reasons as
     * responsibleCreditManager() above: cycles in supervisor_id must not hang
     * the request, and preventLazyLoading is on outside production.
     */
    public function getStructureDdjIdAttribute(): ?int
    {
        $node = $this->responsibleConsultant();
        for ($i = 0; $node && $i < 10; $i++) {
            $node->loadMissing('roles');
            if ($node->hasRole('JuniorDistrictDirector')) {
                return $node->id;
            }
            $node = $node->supervisor()->first();
        }

        return null;
    }

    public function funding()
    {
        return $this->hasOne(Funding::class);
    }

    public function proposalRgpdConsents()
    {
        return $this->hasMany(ProposalRgpdConsent::class);
    }

    /**
     * Whether RGPD is CURRENTLY fully accepted for this proposal: there is at
     * least one active (non-superseded) consent, every active consent is signed,
     * and none is rejected/withdrawn. Mirrors the "pendingCount === 0" check in
     * RgpdConsentController::accept(), but also fails when a previously-signed
     * consent was later withdrawn (rejected_at set) — so it can gate any action
     * that must never run without a live consent (e.g. (re)sending the documents
     * request). Returns false the moment consent lapses, even if docs_request_token
     * lingers from an earlier acceptance.
     */
    /**
     * Whether this funding process is managed by the online RGPD/docs flow.
     * The modern flow always creates one ProposalRgpdConsent per holder at the
     * start, so a process with zero consents is a legacy one (predates the
     * system) and is managed manually — including the docs stages, which are
     * otherwise system-owned. Used to relax the auto-managed-stage lock for
     * legacy processes.
     */
    public function isManagedByOnlineDocsFlow(): bool
    {
        return $this->proposalRgpdConsents()->exists();
    }

    public function rgpdFullyAccepted(): bool
    {
        $consents = $this->proposalRgpdConsents()->whereNull('superseded_at')->get();
        if ($consents->isEmpty()) {
            return false;
        }
        foreach ($consents as $consent) {
            if ($consent->signed_at === null || $consent->rejected_at !== null) {
                return false;
            }
        }
        return true;
    }

    public function uploadedRequiredDocumentsQuery()
    {
        $details = $this->proposalDetails;
        if (!$details || !($details instanceof FundingProposal)) {
            return Document::query()->whereRaw('1 = 0');
        }

        return Document::whereIn('account_holder_id', $details->accountHolders()->pluck('id'))
            ->whereNotNull('funding_required_document_id');
    }

    public function documentsSubmissionComplete(): bool
    {
        $summary = $this->fundingDocumentSlotSummary(true);

        return $summary['total'] > 0 && $summary['filled'] === $summary['total'];
    }

    /**
     * Whether there are slot uploads that haven't been published to the credit
     * team yet (uploaded after the last submission). Drives the "Submeter"
     * button: it only makes sense to (re)submit when there's something new.
     */
    public function hasPendingFundingUploads(): bool
    {
        return Document::where('proposal_id', $this->id)
            ->whereNotNull('funding_required_document_id')
            ->whereNull('submitted_at')
            ->exists();
    }

    /**
     * The Cartão de Cidadão is the one mandatory identity document on the public
     * docs link: every holder must have a CC, either provided at creation or
     * uploaded into the CC slot (pending counts — the client is about to submit
     * it). Passport / título de residência do NOT satisfy this. Blocks submission.
     */
    public function ccRequirementMet(): bool
    {
        $details = $this->proposalDetails;
        if (!$details || !($details instanceof FundingProposal)) {
            return false;
        }

        $financingType = $details->financing_type;
        $ccReq = FundingRequiredDocument::forType($financingType ?? '')->where('title', 'Cartão de Cidadão')->first()
            ?? FundingRequiredDocument::forType('Crédito Pessoal')->where('title', 'Cartão de Cidadão')->first();
        if (!$ccReq) {
            return true; // financing type doesn't request a CC — nothing to enforce
        }

        $holderIds = $details->accountHolders()->pluck('id');
        if ($holderIds->isEmpty()) {
            return false;
        }

        // Every Cartão de Cidadão document for these holders, with its side —
        // both the identity CC given at creation (cc_side) and the CC uploaded
        // into the slot, pending or submitted (document_side). Each holder must
        // have BOTH the frente (front) and the verso (back).
        $ccDocs = Document::whereIn('account_holder_id', $holderIds)
            ->where('is_sensitive', true)
            ->where(function ($q) use ($ccReq) {
                $q->where(function ($i) {
                    $i->where('document_type', 'cc')
                      ->where(fn ($s) => $s->where('identity_document_type', 'cc')->orWhereNull('identity_document_type'));
                })->orWhere('funding_required_document_id', $ccReq->id);
            })
            ->get(['account_holder_id', 'document_side', 'cc_side']);

        foreach ($holderIds as $hid) {
            $sides = $ccDocs->where('account_holder_id', $hid)
                ->map(fn ($d) => $d->document_side ?? $d->cc_side)
                ->filter()
                ->unique();
            if (!$sides->contains('front') || !$sides->contains('back')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Count of required-document slots filled vs the total expected for this
     * proposal's financing type. A "slot" is one upload target: per-holder docs
     * contribute one slot per holder, shared docs one slot. Used to drive
     * partial-submission gating (≥1 to submit) and the "X/Y submetidos" badge,
     * while documentsSubmissionComplete() is just filled === total.
     *
     * When $submittedOnly is true, only uploads already published to the credit
     * team (submitted_at NOT NULL) count — that's what the staff sees. The CC
     * given at creation always counts (it predates the slot upload flow).
     *
     * Returns ['filled' => int, 'total' => int].
     */
    public function fundingDocumentSlotSummary(bool $submittedOnly = false): array
    {
        $details = $this->proposalDetails;
        if (!$details || !($details instanceof FundingProposal)) {
            return ['filled' => 0, 'total' => 0];
        }

        $financingType = $details->financing_type;

        $requiredDocs = !empty($financingType)
            ? FundingRequiredDocument::where('financing_type', $financingType)
                ->where('is_required', true)
                ->get()
            : collect();
        // Same fallback as the controller/service — keep the count in sync so
        // the submit button enables exactly when the page shows slots filled,
        // regardless of financing_type state.
        if ($requiredDocs->isEmpty()) {
            $requiredDocs = FundingRequiredDocument::where('financing_type', 'Crédito Pessoal')
                ->where('is_required', true)
                ->get();
        }
        if ($requiredDocs->isEmpty()) {
            return ['filled' => 0, 'total' => 0];
        }

        $holderIds = $details->accountHolders()->pluck('id');
        $perHolderCount = $holderIds->count();

        // All funding-required uploads for this proposal (a slot may now hold
        // several files), grouped by required-doc id. Includes shared docs,
        // which carry a null account_holder_id. When counting what the staff
        // sees, restrict to already-submitted uploads.
        $uploaded = Document::where('proposal_id', $this->id)
            ->whereNotNull('funding_required_document_id')
            ->when($submittedOnly, fn ($q) => $q->whereNotNull('submitted_at'))
            ->get()
            ->groupBy('funding_required_document_id');

        // Holders that already provided a Cartão de Cidadão at creation satisfy
        // the CC requirement without a second upload. Other identity documents
        // (passport, título de residência, etc.) do NOT count — the CC is still
        // required. (Legacy docs predate identity_document_type → null = cc.)
        $identityHolderIds = Document::whereIn('account_holder_id', $holderIds)
            ->where('document_type', 'cc')
            ->where('is_sensitive', true)
            ->where(function ($q) {
                $q->where('identity_document_type', 'cc')->orWhereNull('identity_document_type');
            })
            ->pluck('account_holder_id')
            ->unique();

        $total = 0;
        $filled = 0;

        foreach ($requiredDocs as $req) {
            $uploadedForReq = $uploaded->get($req->id) ?? collect();

            if ($req->title === 'Cartão de Cidadão') {
                // One slot per holder; satisfied by a CC upload OR a CC on file.
                $total += $perHolderCount;
                $filled += $holderIds->filter(function ($hid) use ($uploadedForReq, $identityHolderIds) {
                    return $uploadedForReq->contains('account_holder_id', $hid) || $identityHolderIds->contains($hid);
                })->count();
                continue;
            }

            if ($req->is_per_holder) {
                // One slot per holder; satisfied by at least one file.
                $total += $perHolderCount;
                $filled += $holderIds->filter(
                    fn ($hid) => $uploadedForReq->contains('account_holder_id', $hid)
                )->count();
            } else {
                // Shared document — single slot, satisfied by at least one file.
                $total += 1;
                $filled += $uploadedForReq->isEmpty() ? 0 : 1;
            }
        }

        return ['filled' => $filled, 'total' => $total];
    }

    public function proposalDetails()
    {
        $mapping = [
            1 => InsuranceProposal::class,
            2 => FundingProposal::class,
        ];

        return isset($mapping[$this->business_sector_id])
            ? $this->hasOne($mapping[$this->business_sector_id])
            : null;
    }

    /**
     * Static counterpart to proposalDetails() for insurance proposals.
     * proposalDetails() resolves dynamically from business_sector_id, so it
     * returns null in a query context and can't be used with whereHas(); this
     * relationship can (e.g. searching by the policyholder/client name).
     */
    public function insuranceProposal()
    {
        return $this->hasOne(InsuranceProposal::class);
    }

    public function loadProposalDetails()
    {
        $mapping = [
            1 => InsuranceProposal::class,
            2 => FundingProposal::class,
        ];

        if (isset($mapping[$this->business_sector_id])) {
            $query = $mapping[$this->business_sector_id]::where('proposal_id', $this->id);

            // If the proposal is an InsuranceProposal, load related data
            if ($this->business_sector_id == 1) {
                // Load basic relationships first
                $query->with([
                    'insuranceType',
                    'paymentSplitting',
                    'insuranceCoverages',
                    'insuredPeople',
                    'insuredPeople.gender',
                    'insuredPeople.familyRelationship',
                    'policyHolder',
                ]);
                
                // Get the proposal details first
                $proposalDetails = $query->first();
                
                // Load policyHolder.gender separately to avoid null relationship errors
                // Only load if policyHolder exists
                if ($proposalDetails && $proposalDetails->relationLoaded('policyHolder') && $proposalDetails->policyHolder) {
                    $proposalDetails->load('policyHolder.gender');
                }
                
                $this->setRelation('proposalDetails', $proposalDetails);
                return;
            }

            // If the proposal is a FundingProposal, load its relationships
            if ($this->business_sector_id == 2) {
                $query->with(['accountHolders']);
            }

            $this->setRelation('proposalDetails', $query->first());
        }
    }


    public function scopeByBusinessSectorSlug($query, $slug)
    {
        return $query->whereHas('businessSector', function ($subQuery) use ($slug) {
            $subQuery->where('slug', $slug);
        });
    }

    public static function getInsurancesProposals()
    {
        return self::byBusinessSectorSlug('insurances')->get();
    }

    public static function getFundingsProposals()
    {
        return self::byBusinessSectorSlug('fundings')->get();
    }

    public function scopeWithStatusLike($query, $statusSlug)
    {
        return $query->whereHas('status', function ($subQuery) use ($statusSlug) {
            $subQuery->where('slug', 'like', "{$statusSlug}%");
        });
    }

    public static function getInsurancesProposalsWithPendingStatus()
    {
        return self::query()
            ->byBusinessSectorSlug('insurances')
            ->withStatusLike('insurance-pending')
            ->get();
    }

    public static function getFundingProposalsWithPendingStatus()
    {
        return self::query()
            ->byBusinessSectorSlug('fundings')
            ->withStatusLike('funding-pending')
            ->get();
    }
}

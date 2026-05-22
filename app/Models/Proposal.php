<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Proposal extends Model
{
    use HasFactory;
    protected $guarded = [];

    protected $casts = [
        'assigned_at' => 'datetime',
        'creator_id' => 'integer',
        'assigned_id' => 'integer',
        'business_sector_id' => 'integer',
        'proposal_status_id' => 'integer',
        'docs_request_sent_at' => 'datetime',
        'docs_submitted_at' => 'datetime',
        'docs_approved_at' => 'datetime',
        'docs_last_rejection_at' => 'datetime',
        'docs_request_send_failed' => 'boolean',
    ];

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

    public function funding()
    {
        return $this->hasOne(Funding::class);
    }

    public function proposalRgpdConsents()
    {
        return $this->hasMany(ProposalRgpdConsent::class);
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
        $details = $this->proposalDetails;
        if (!$details || !($details instanceof FundingProposal)) {
            return false;
        }

        $financingType = $details->financing_type;

        $requiredDocs = !empty($financingType)
            ? FundingRequiredDocument::where('financing_type', $financingType)
                ->where('is_required', true)
                ->get()
            : collect();
        // Same fallback as the controller/service — keep the completeness
        // check in sync so the submit button enables exactly when the page
        // shows all slots filled, regardless of financing_type state.
        if ($requiredDocs->isEmpty()) {
            $requiredDocs = FundingRequiredDocument::where('financing_type', 'Crédito Pessoal')
                ->where('is_required', true)
                ->get();
        }
        if ($requiredDocs->isEmpty()) {
            return false;
        }

        $holderIds = $details->accountHolders()->pluck('id');
        $perHolderCount = $holderIds->count();

        $uploaded = Document::whereIn('account_holder_id', $holderIds)
            ->whereNotNull('funding_required_document_id')
            ->get()
            ->groupBy('funding_required_document_id');

        foreach ($requiredDocs as $req) {
            $expected = $req->is_per_holder ? $perHolderCount : 1;
            $actual = $uploaded->get($req->id)?->count() ?? 0;
            if ($actual < $expected) {
                return false;
            }
        }

        return true;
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

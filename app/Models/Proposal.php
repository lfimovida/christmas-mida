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

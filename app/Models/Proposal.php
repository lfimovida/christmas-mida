<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Proposal extends Model
{
    use HasFactory;
    protected $guarded = [];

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

    public function specific()
    {
        $mapping = [
            1 => InsuranceProposal::class,
            2 => FundingProposal::class,
        ];

        return isset($mapping[$this->business_sector_id])
            ? $this->hasOne($mapping[$this->business_sector_id])
            : null;
    }

    public function loadSpecific()
    {
        $mapping = [
            1 => InsuranceProposal::class,
            2 => FundingProposal::class,
        ];

        if (isset($mapping[$this->business_sector_id])) {
            $this->setRelation('specific', $mapping[$this->business_sector_id]::where('proposal_id', $this->id)->first());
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
}

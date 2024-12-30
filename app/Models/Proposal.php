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

    public function status() {
        return $this->belongsTo(ProposalStatus::class);
    }

    public function proposalStatusHistory()
    {
        return $this->hasMany(ProposalStatusHistory::class);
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
}

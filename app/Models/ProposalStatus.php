<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ProposalStatus extends Model
{
    use HasFactory;
    public $timestamps = false;

    public function proposal()
    {
        return $this->belongsTo(Proposal::class);
    }

    public function businessSector()
    {
        return $this->belongsTo(BusinessSector::class);
    }

    static public function insuranceStatuses() {
        return ProposalStatus::where('business_sector_id', BusinessSector::where('slug', 'insurances')->first()->id)->get();
    }

    static public function fundingStatuses() {
        return ProposalStatus::where('business_sector_id', BusinessSector::where('slug', 'fundings')->first()->id)->get();
    }
}

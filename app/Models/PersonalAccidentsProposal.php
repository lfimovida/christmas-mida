<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PersonalAccidentsProposal extends Model
{
    use HasFactory;
    protected $guarded = [];

    public function proposal()
    {
        return $this->belongsTo(Proposal::class);
    }

    public function plan()
    {
        return $this->belongsTo(InsurancePlan::class, 'insurance_plan_id');
    }

    public function risk()
    {
        return $this->belongsTo(InsuranceRisk::class, 'insurance_risk_id');
    }
}

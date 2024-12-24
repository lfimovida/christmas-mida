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

    public function insuranceType()
    {
        return $this->belongsTo(InsuranceType::class);
    }

    public function paymentSplitting()
    {
        return $this->belongsTo(PaymentSplitting::class);
    }

    public function insuranceCoverages()
    {
        return $this->belongsToMany(
            InsuranceCoverage::class,
            'proposal_insurance_coverage',
            'proposal_id',          // Foreign key on the junction table
            'insurance_coverage_id' // Related key on the junction table
        );
    }

    public function proposalStatusHistory()
    {
        return $this->hasMany(ProposalStatusHistory::class);
    }

    public function insuredPeople()
    {
        return $this->hasMany(InsuredPerson::class);
    }

    public function policyHolder()
    {
        return $this->hasOne(Policyholder::class);
    }

    public function specific()
    {
        $mapping = [
            1 => HealthHolpitalizationProposal::class,
            2 => HomeLifeProposal::class,
            3 => PersonalAccidentsProposal::class,
            4 => FullLifeProposal::class,
        ];

        return isset($mapping[$this->insurance_type_id])
        ? $this->hasOne($mapping[$this->insurance_type_id])
        : null;
    }
}

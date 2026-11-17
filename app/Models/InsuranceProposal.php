<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class InsuranceProposal extends Model
{
    use HasFactory;
    protected $guarded = [];

    public function proposal()
    {
        return $this->belongsTo(Proposal::class);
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
            'insurance_proposal_id',
            'insurance_coverage_id'
        );
    }

    public function insuredPeople()
    {
        // Insertion order, explicitly: the wizard saves the insured people in
        // the order they were filled in, and readers list them that way.
        return $this->hasMany(InsuredPerson::class)->orderBy('id');
    }

    public function policyHolder()
    {
        return $this->hasOne(Policyholder::class);
    }

    public function insuranceDetails()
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

    public function loadInsuranceDetails()
    {
        $mapping = [
            1 => HealthHolpitalizationProposal::class,
            2 => HomeLifeProposal::class, // HomeLifeProposal should load 'type'
            3 => PersonalAccidentsProposal::class,
            4 => FullLifeProposal::class,
        ];

        if (isset($mapping[$this->insurance_type_id])) {
            $query = $mapping[$this->insurance_type_id]::where('insurance_proposal_id', $this->id);

            if ($this->insurance_type_id == 1) {
                $query->with('plan');
            } else if ($this->insurance_type_id == 2) {
                $query->with('type');
            } else if ($this->insurance_type_id == 3) {
                $query->with(['plan', 'risk']);
            }

            $this->setRelation('insuranceDetails', $query->first());
        }
    }
}

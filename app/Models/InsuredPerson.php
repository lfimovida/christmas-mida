<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class InsuredPerson extends Model
{
    use HasFactory;

    protected $table = 'insured_people';

    protected $fillable = [
        'family_relationship_id',
        'resides_in_portugal',
        'residence_country',
    ];

    protected $casts = [
        'resides_in_portugal' => 'boolean',
    ];

    public function insuranceProposal()
    {
        return $this->belongsTo(InsuranceProposal::class);
    }

    public function gender()
    {
        return $this->belongsTo(Gender::class);
    }

    public function familyRelationship()
    {
        return $this->belongsTo(FamilyRelationship::class);
    }
}

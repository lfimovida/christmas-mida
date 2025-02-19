<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class InsuredPerson extends Model
{
    use HasFactory;

    protected $table = 'insured_people';

    public function insuranceProposal()
    {
        return $this->belongsTo(InsuranceProposal::class);
    }

    public function gender()
    {
        return $this->belongsTo(Gender::class);
    }
}

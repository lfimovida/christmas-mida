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

    public function insurePeople()
    {
        return $this->hasMany(InsuredPerson::class);
    }
}

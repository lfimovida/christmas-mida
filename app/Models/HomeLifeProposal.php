<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class HomeLifeProposal extends Model
{
    use HasFactory;
    protected $guarded = [];

    public function proposal()
    {
        return $this->belongsTo(Proposal::class);
    }

    public function type()
    {
        return $this->belongsTo(HomeLifeInsuranceType::class);
    }
}

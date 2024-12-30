<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AccountHolder extends Model
{
    use HasFactory;

    public function fundingProposal()
    {
        return $this->belongsTo(FundingProposal::class);
    }
}

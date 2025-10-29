<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Commission extends Model
{
    use HasFactory;
    protected $guarded = [];

    public function policies()
    {
        return $this->hasMany(CommissionPolicy::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function commissionInsuranceTotals()
    {
        return $this->hasMany(CommissionInsuranceTotal::class);
    }

    public function commissionFundingTotals()
    {
        return $this->hasMany(CommissionFundingTotal::class);
    }

    public function commissionStatus()
    {
        return $this->belongsTo(CommissionStatus::class);
    }

}

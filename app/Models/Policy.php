<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Policy extends Model
{
    use HasFactory;

    protected $guarded = [];
 
    public function insuranceType()
    {
        return $this->belongsTo(InsuranceType::class);
    }

    public function policyStatus()
    {
        return $this->belongsTo(PolicyStatus::class);
    }

    public function paymentSplitting()
    {
        return $this->belongsTo(PaymentSplitting::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function proposal()
    {
        return $this->belongsTo(Proposal::class);
    }

    public function isActive()
    {
        return is_null($this->cancel_date);
    }

    public function hasBeenActiveForMonths(int $months, Carbon $currentDate)
    {
        return $this->start_date->diffInMonths($currentDate) >= $months;
    }

    public function totalApi()
    {
        return $this->base_api + $this->complementary_api;
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class BusinessSector extends Model
{
    use HasFactory;
    public $timestamps = false;

    public function insuranceType(): HasOne
    {
        return $this->hasOne(InsuranceType::class);
    }
}

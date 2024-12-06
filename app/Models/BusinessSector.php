<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BusinessSector extends Model
{
    protected $guarded = [];

    use HasFactory;
    public $timestamps = false;

    public function insuranceType(): HasMany
    {
        return $this->hasMany(InsuranceType::class);
    }
}

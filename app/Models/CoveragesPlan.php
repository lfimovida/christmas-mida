<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CoveragesPlan extends Model
{
    use HasFactory;
    public $timestamps = false;

    public function insuranceType(): BelongsTo
    {
        return $this->belongsTo(InsuranceType::class);
    }
}

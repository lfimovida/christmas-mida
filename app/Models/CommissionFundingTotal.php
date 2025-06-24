<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class CommissionFundingTotal extends Model
{
    use HasFactory;
    protected $guarded = [];


    public function commission()
    {
        return $this->belongsTo(Commission::class);
    }
}

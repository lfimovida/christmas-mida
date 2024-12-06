<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class InsurancePlan extends Model
{
    use HasFactory;
    protected $guarded = [];
    public $timestamps = false;

    public function proposals()
    {
        return $this->hasMany(Proposal::class);
    }
}

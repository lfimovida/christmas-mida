<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Policyholder extends Model
{
    use HasFactory;

    protected $fillable = [
        'entity_type',
        'resides_in_portugal',
        'residence_country',
    ];

    protected $casts = [
        'resides_in_portugal' => 'boolean',
    ];

    public function insuranceProposal()
    {
        return $this->belongsTo(InsuranceProposal::class);
    }

    public function gender()
    {
        return $this->belongsTo(Gender::class);
    }
}

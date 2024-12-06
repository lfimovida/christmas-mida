<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class InsuranceCoverage extends Model
{
    use HasFactory;
    protected $guarded = [];
    public $timestamps = false;

    public function proposals()
    {
        return $this->belongsToMany(
            Proposal::class,
            'proposal_insurance_coverage',
            'insurance_coverage_id', // Foreign key on the junction table
            'proposal_id'            // Related key on the junction table
        );
    }

}

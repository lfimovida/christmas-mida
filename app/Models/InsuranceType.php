<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InsuranceType extends Model
{
    use HasFactory;

    public $timestamps = false;

    public function businessSector(): BelongsTo
    {
        return $this->belongsTo(BusinessSector::class);
    }

    public function numberOfInsuredPeopleAllowed() : int {
        if ($this->name == 'Seguro de Vida Habitação' or $this->name == 'Seguro de Vida Pleno')
            return 2;
        else return 4;
    }
}

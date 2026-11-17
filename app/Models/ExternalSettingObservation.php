<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExternalSettingObservation extends Model
{
    protected $guarded = [];

    protected $casts = [
        'value' => 'json', 'metadata' => 'array', 'reference_date' => 'date:Y-m-d',
        'publication_date' => 'date:Y-m-d', 'fetched_at' => 'datetime',
    ];
}

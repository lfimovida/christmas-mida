<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DynamicSettingChangeProposal extends Model
{
    protected $guarded = [];

    protected $casts = [
        'current_value' => 'json', 'applied_value' => 'json', 'decided_at' => 'datetime',
        'current_revision' => 'integer',
    ];

    public function observation(): BelongsTo
    {
        return $this->belongsTo(ExternalSettingObservation::class, 'observation_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}

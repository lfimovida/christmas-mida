<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RealEstateLead extends Model
{
    use HasFactory;

    protected $fillable = [
        'house_id',
        'agent_id',
        'source',
        'ip_address',
        'user_agent',
    ];

    /**
     * Get the house that this lead is for.
     */
    public function house(): BelongsTo
    {
        return $this->belongsTo(House::class);
    }

    /**
     * Get the agent that this lead is assigned to.
     */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agent_id');
    }
}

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
        'assigned_id',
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
     * Get the agent (creator) of this lead.
     */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agent_id');
    }

    /**
     * Get the user this lead is assigned to.
     */
    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_id');
    }
}

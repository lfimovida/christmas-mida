<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProcessNote extends Model
{
    use HasFactory;

    protected $fillable = [
        'proposal_id',
        'user_id',
        'note',
        'assigned_to',
        'delivery_channels',
        'recipient_holder_id',
    ];

    protected $casts = [
        'delivery_channels' => 'array',
    ];

    /**
     * Get the proposal that owns the note
     */
    public function proposal(): BelongsTo
    {
        return $this->belongsTo(Proposal::class);
    }

    /**
     * Get the user who created the note
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

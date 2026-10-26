<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One durable thing Mida knows about a user. Always scoped by user_id — see
 * MidaMemoryService, which is the only thing that should write these.
 */
class MidaMemory extends Model
{
    use HasFactory;

    // retention_started_at is a UTC DATETIME maintained by database triggers,
    // including for bulk/legacy writers. Generic timestamps and recall never
    // advance it. Refresh after a write if its generated value is needed.

    protected $guarded = [];

    protected $casts = [
        'last_used_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

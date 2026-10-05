<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MidaMessage extends Model
{
    use HasFactory;

    // Response-only action: replaying history must never trigger navigation again.
    public ?array $navigation = null;

    protected $guarded = [];

    protected $casts = [
        'tool_calls' => 'array',
        'tokens_used' => 'integer',
    ];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(MidaConversation::class, 'conversation_id');
    }
}

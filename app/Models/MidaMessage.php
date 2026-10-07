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

    protected $hidden = ['content_format', 'tool_calls'];

    public function getContentAttribute(#[\SensitiveParameter] ?string $value): ?string
    {
        if (($this->attributes['content_format'] ?? 'legacy') !== 'fragments') {
            $versions = $this->tool_calls['memory_versions'] ?? [];
            if ($versions !== [] && ! app(\App\Services\Mida\MidaFragmentStore::class)->legacyVisible((int) $this->getKey(), $versions)) {
                return 'Removido';
            }

            return $value;
        }

        return app(\App\Services\Mida\MidaFragmentStore::class)->rendered((int) $this->getKey()) ?: 'Removido';
    }

    protected $casts = [
        'tool_calls' => 'array',
        'tokens_used' => 'integer',
    ];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(MidaConversation::class, 'conversation_id');
    }
}

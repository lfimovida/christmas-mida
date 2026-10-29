<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MidaInternalDocument extends Model
{
    protected $guarded = [];

    protected $casts = [
        'last_attempt_at' => 'datetime',
        'indexed_at' => 'datetime',
        'chunk_count' => 'integer',
        'page_count' => 'integer',
    ];

    public function source(): BelongsTo
    {
        return $this->belongsTo(MidaDataSource::class, 'source_id');
    }

    public function chunks(): HasMany
    {
        return $this->hasMany(MidaInternalDocumentChunk::class, 'document_id');
    }
}

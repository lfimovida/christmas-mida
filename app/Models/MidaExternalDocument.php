<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MidaExternalDocument extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'published_at' => 'date',
        'page_count' => 'integer',
        'chunk_count' => 'integer',
        'last_seen_at' => 'datetime',
        'ingested_at' => 'datetime',
    ];

    public function chunks(): HasMany
    {
        return $this->hasMany(MidaExternalDocumentChunk::class, 'document_id');
    }
}

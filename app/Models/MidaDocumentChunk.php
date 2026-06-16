<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One embedded passage of a {@see MidaDocument}. `embedding` holds the raw
 * float[1536] vector from text-embedding-3-small.
 */
class MidaDocumentChunk extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'chunk_index' => 'integer',
        'token_estimate' => 'integer',
        'embedding' => 'array',
    ];

    public function document(): BelongsTo
    {
        return $this->belongsTo(MidaDocument::class, 'document_id');
    }
}

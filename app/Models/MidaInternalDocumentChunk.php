<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MidaInternalDocumentChunk extends Model
{
    protected $guarded = [];

    protected $casts = ['embedding' => 'array', 'chunk_index' => 'integer'];

    public function document(): BelongsTo
    {
        return $this->belongsTo(MidaInternalDocument::class, 'document_id');
    }
}

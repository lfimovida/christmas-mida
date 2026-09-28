<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MidaExternalDocumentChunk extends Model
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
        return $this->belongsTo(MidaExternalDocument::class, 'document_id');
    }
}

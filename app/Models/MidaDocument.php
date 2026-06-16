<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A Real Vida Seguros reference document (IPC / Condições Gerais) ingested into
 * Mida's knowledge base. Chunks of its text are embedded for semantic retrieval.
 */
class MidaDocument extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'version_date' => 'date',
        'page_count' => 'integer',
        'chunk_count' => 'integer',
        'ingested_at' => 'datetime',
    ];

    public function chunks(): HasMany
    {
        return $this->hasMany(MidaDocumentChunk::class, 'document_id');
    }

    /** Short citation label, e.g. "REAL Seguro de Saúde — Condições Gerais (V10)". */
    public function citation(): string
    {
        $kind = $this->doc_type === 'CG' ? 'Condições Gerais' : 'Informações Pré-Contratuais';
        $version = $this->version ? " ({$this->version})" : '';

        return "{$this->product} — {$kind}{$version}";
    }
}

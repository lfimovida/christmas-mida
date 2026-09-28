<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Nota do processo de imobiliário. Tabela irmã de process_notes, que tem FK
 * física para proposals e por isso não pode apontar para esta entidade.
 */
class RealEstateProcessNote extends Model
{
    protected $guarded = [];

    public function process(): BelongsTo
    {
        return $this->belongsTo(RealEstateProcess::class, 'real_estate_process_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

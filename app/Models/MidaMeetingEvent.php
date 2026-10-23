<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * LF-100512 — um acontecimento de uma reunião da Mida, vindo do worker em
 * lotes: transcrição, o que a Mida disse, as decisões dela, chat, estado, erro.
 */
class MidaMeetingEvent extends Model
{
    public const UPDATED_AT = null;

    public const KINDS = ['transcript', 'mida_said', 'decision', 'chat', 'state', 'error'];

    protected $fillable = ['meeting_id', 'seq', 'at', 'kind', 'speaker', 'text', 'confidence'];

    protected function casts(): array
    {
        return [
            'at' => 'datetime',
            'confidence' => 'float',
            'seq' => 'integer',
        ];
    }

    public function meeting(): BelongsTo
    {
        return $this->belongsTo(MidaMeeting::class, 'meeting_id');
    }
}

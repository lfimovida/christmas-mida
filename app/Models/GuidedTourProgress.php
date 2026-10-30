<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** LF-1553 — a versão de uma visita guiada que a pessoa viu ou saltou. */
class GuidedTourProgress extends Model
{
    protected $table = 'guided_tour_progress';

    public const STATUSES = ['seen', 'skipped'];

    protected $fillable = ['user_id', 'tour_key', 'version', 'status'];

    protected function casts(): array
    {
        return ['version' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

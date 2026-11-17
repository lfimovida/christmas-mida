<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MidaMeetingQuote extends Model
{
    protected $table = 'mida_meeting_quotes';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['measurements' => 'array', 'quote' => 'array', 'usage_revision' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new \LogicException('Financial snapshots are immutable'));
    }
}

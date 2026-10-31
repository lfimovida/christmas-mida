<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MidaDataSourceAudit extends Model
{
    public $timestamps = false;

    protected $table = 'mida_data_source_audits';

    protected $fillable = ['source_id', 'actor_id', 'action', 'metadata', 'created_at'];

    protected $casts = ['metadata' => 'array', 'created_at' => 'datetime'];

    protected static function booted(): void
    {
        static::creating(function (self $audit): void {
            $audit->created_at ??= now();
        });
    }
}

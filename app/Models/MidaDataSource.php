<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MidaDataSource extends Model
{
    protected $table = 'mida_data_sources';

    protected $fillable = [
        'key', 'name', 'description', 'type', 'enabled', 'configuration',
        'last_attempt_at', 'last_success_at', 'status', 'last_error',
        'created_by', 'updated_by',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'configuration' => 'array',
        'last_attempt_at' => 'datetime',
        'last_success_at' => 'datetime',
    ];

    public function getRouteKeyName(): string
    {
        return 'key';
    }

    public static function isEnabled(string $key): bool
    {
        $source = static::query()->where('key', $key)->first();
        return $source?->enabled ?? false;
    }

    public function documents()
    {
        return $this->hasMany(MidaInternalDocument::class, 'source_id');
    }

    public static function bootstrapKnownSources(): void
    {
        foreach ([['dre', 'Diário da República', 'dre'], ['impic', 'IMPIC', 'impic']] as [$key, $name, $type]) {
            static::query()->firstOrCreate(['key' => $key], [
                'name' => $name, 'type' => $type, 'enabled' => true, 'status' => 'never_run',
            ]);
        }
    }
}

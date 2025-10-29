<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ImportConflict extends Model
{
    use HasFactory;

    protected $guarded = [];
    public $timestamps = false;

    protected $casts = [
        'existing_data' => 'array',
        'new_data' => 'array',
        'resolved' => 'boolean',
        'created_at' => 'datetime',
    ];

    public function markAsResolved(): void
    {
        $this->update(['resolved' => true]);
    }

    public static function createConflict(
        string $conflictType,
        ?string $policyNumber = null,
        ?string $receiptNumber = null,
        ?array $existingData = null,
        ?array $newData = null,
        ?string $sourceFile = null
    ): self {
        return self::create([
            'policy_number' => $policyNumber,
            'receipt_number' => $receiptNumber,
            'conflict_type' => $conflictType,
            'existing_data' => $existingData,
            'new_data' => $newData,
            'source_file' => $sourceFile,
            'resolved' => false,
        ]);
    }
}


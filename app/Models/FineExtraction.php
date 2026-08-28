<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FineExtraction extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'extracted' => 'array',
        'confidence' => 'array',
        'mapped' => 'array',
        // One normalized block per offer scenario described in the FINE (LF-343).
        'scenarios' => 'array',
    ];

    public function proposal()
    {
        return $this->belongsTo(Proposal::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

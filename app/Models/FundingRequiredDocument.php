<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FundingRequiredDocument extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'order' => 'integer',
        'is_required' => 'boolean',
        'is_per_holder' => 'boolean',
    ];

    public function uploadedDocuments()
    {
        return $this->hasMany(Document::class);
    }

    public function scopeForType($query, string $financingType)
    {
        return $query->where('financing_type', $financingType)->orderBy('order');
    }
}

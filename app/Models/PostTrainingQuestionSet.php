<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PostTrainingQuestionSet extends Model
{
    use HasFactory;

    protected $fillable = [
        'type',
        'name',
        'description',
        'is_active',
        'created_by',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /**
     * Get the user who created this question set
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Get all versions of this question set
     */
    public function versions(): HasMany
    {
        return $this->hasMany(PostTrainingQuestionSetVersion::class, 'question_set_id');
    }

    /**
     * Get the active version of this question set
     */
    public function activeVersion()
    {
        return $this->hasOne(PostTrainingQuestionSetVersion::class, 'question_set_id')
            ->where('is_active', true);
    }

    /**
     * Scope to filter by type
     */
    public function scopeForType($query, $type)
    {
        return $query->where('type', $type);
    }
}

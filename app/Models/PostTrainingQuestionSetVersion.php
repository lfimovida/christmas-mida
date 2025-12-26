<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PostTrainingQuestionSetVersion extends Model
{
    use HasFactory;

    protected $fillable = [
        'question_set_id',
        'version_number',
        'is_active',
        'created_by',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    /**
     * Get the question set this version belongs to
     */
    public function questionSet(): BelongsTo
    {
        return $this->belongsTo(PostTrainingQuestionSet::class, 'question_set_id');
    }

    /**
     * Get all questions in this version
     */
    public function questions(): HasMany
    {
        return $this->hasMany(PostTrainingQuestion::class, 'question_set_version_id')
            ->orderBy('order');
    }

    /**
     * Get all submissions for this version
     */
    public function submissions(): HasMany
    {
        return $this->hasMany(PostTrainingFormSubmission::class, 'question_set_version_id');
    }

    /**
     * Get the user who created this version
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Scope to get active versions
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}

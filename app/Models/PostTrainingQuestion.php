<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PostTrainingQuestion extends Model
{
    use HasFactory;

    protected $fillable = [
        'question_set_version_id',
        'question_text',
        'order',
    ];

    /**
     * Get the version this question belongs to
     */
    public function version(): BelongsTo
    {
        return $this->belongsTo(PostTrainingQuestionSetVersion::class, 'question_set_version_id');
    }

    /**
     * Get all answers to this question
     */
    public function answers(): HasMany
    {
        return $this->hasMany(PostTrainingFormAnswer::class, 'question_id');
    }
}

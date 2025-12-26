<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PostTrainingFormSubmission extends Model
{
    use HasFactory;

    protected $fillable = [
        'question_set_version_id',
        'user_id',
        'sent_by',
        'sent_at',
        'status',
        'submitted_at',
        'reviewed_at',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    /**
     * Get the question set version this submission is for
     */
    public function version(): BelongsTo
    {
        return $this->belongsTo(PostTrainingQuestionSetVersion::class, 'question_set_version_id');
    }

    /**
     * Get the user (formando/consultor) who should fill this form
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Get the director who sent this form
     */
    public function sentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /**
     * Get all answers for this submission
     */
    public function answers(): HasMany
    {
        return $this->hasMany(PostTrainingFormAnswer::class, 'submission_id');
    }

    /**
     * Get all notes for this submission
     */
    public function notes(): HasMany
    {
        return $this->hasMany(PostTrainingNote::class, 'submission_id')
            ->orderBy('created_at', 'desc');
    }

    /**
     * Scope to filter by question set type
     */
    public function scopeForQuestionSetType($query, $type)
    {
        return $query->whereHas('version.questionSet', function ($q) use ($type) {
            $q->where('type', $type);
        });
    }
}

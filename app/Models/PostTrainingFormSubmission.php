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
        'filled_by',
        'sent_at',
        'status',
        'atendeu',
        'observacoes',
        'consultor_nome',
        'submitted_at',
        'reviewed_at',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'atendeu' => 'boolean',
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
     * Get the Diretor(a) de Academia who recorded this acompanhamento on a call
     * (null when the user self-filled the form). LF-262.
     */
    public function filledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'filled_by');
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

}

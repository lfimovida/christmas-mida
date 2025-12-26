<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PostTrainingFormAnswer extends Model
{
    use HasFactory;

    protected $fillable = [
        'submission_id',
        'question_id',
        'answer_text',
    ];

    /**
     * Get the submission this answer belongs to
     */
    public function submission(): BelongsTo
    {
        return $this->belongsTo(PostTrainingFormSubmission::class, 'submission_id');
    }

    /**
     * Get the question this answer is for
     */
    public function question(): BelongsTo
    {
        return $this->belongsTo(PostTrainingQuestion::class, 'question_id');
    }
}

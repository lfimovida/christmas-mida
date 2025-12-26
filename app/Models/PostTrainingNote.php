<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PostTrainingNote extends Model
{
    use HasFactory;

    protected $fillable = [
        'submission_id',
        'user_id',
        'note',
    ];

    /**
     * Get the submission this note belongs to
     */
    public function submission(): BelongsTo
    {
        return $this->belongsTo(PostTrainingFormSubmission::class, 'submission_id');
    }

    /**
     * Get the user (director) who wrote this note
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}

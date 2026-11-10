<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CandidateNote extends Model
{
    use HasFactory;

    protected $fillable = [
        'candidate_id',
        'user_id',
        'note',
    ];

    /** LF-100644 — nunca uma nota para um candidato já apagado (AcademyCandidate::whileExists). */
    public function save(array $options = [])
    {
        return AcademyCandidate::whileExists((int) $this->candidate_id, fn () => parent::save($options));
    }

    /**
     * Get the candidate that owns the note
     */
    public function candidate(): BelongsTo
    {
        return $this->belongsTo(AcademyCandidate::class, 'candidate_id');
    }

    /**
     * Get the user who created the note
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}


<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademyQuizAttemptAnswer extends Model
{
    use HasFactory;

    protected $fillable = [
        'attempt_id',
        'question_id',
        'selected_option_id',
        'selected_option_ids',
        'text_answer',
        'is_correct',
        'pontuacao_obtida',
    ];

    protected $casts = [
        'selected_option_ids' => 'array',
        'is_correct' => 'boolean',
        'pontuacao_obtida' => 'decimal:2',
    ];

    public function attempt()
    {
        return $this->belongsTo(AcademyQuizAttempt::class, 'attempt_id');
    }

    public function question()
    {
        return $this->belongsTo(AcademyQuizQuestion::class, 'question_id');
    }

    public function selectedOption()
    {
        return $this->belongsTo(AcademyQuizQuestionOption::class, 'selected_option_id');
    }
}

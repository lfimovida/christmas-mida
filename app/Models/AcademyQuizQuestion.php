<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademyQuizQuestion extends Model
{
    use HasFactory;

    protected $fillable = [
        'quiz_id',
        'section_id',
        'pergunta',
        'tipo',
        'ordem',
        'pontuacao',
    ];

    protected $casts = [
        'pontuacao' => 'decimal:2',
    ];

    public function quiz()
    {
        return $this->belongsTo(AcademyQuiz::class, 'quiz_id');
    }

    public function options()
    {
        return $this->hasMany(AcademyQuizQuestionOption::class, 'question_id')->orderBy('ordem');
    }

    public function answers()
    {
        return $this->hasMany(AcademyQuizAttemptAnswer::class, 'question_id');
    }

    public function section()
    {
        return $this->belongsTo(AcademyQuizSection::class, 'section_id');
    }
}

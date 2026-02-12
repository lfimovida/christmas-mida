<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademyQuizDraftQuestionOption extends Model
{
    use HasFactory;

    protected $fillable = [
        'draft_question_id',
        'opcao',
        'is_correct',
        'is_other_option',
        'ordem',
    ];

    protected $casts = [
        'is_correct' => 'boolean',
        'is_other_option' => 'boolean',
    ];

    public function question()
    {
        return $this->belongsTo(AcademyQuizDraftQuestion::class, 'draft_question_id');
    }
}

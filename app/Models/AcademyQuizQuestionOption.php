<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademyQuizQuestionOption extends Model
{
    use HasFactory;

    protected $fillable = [
        'question_id',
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
        return $this->belongsTo(AcademyQuizQuestion::class, 'question_id');
    }
}

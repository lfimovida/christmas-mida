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
        'ordem',
    ];

    protected $casts = [
        'is_correct' => 'boolean',
    ];

    public function question()
    {
        return $this->belongsTo(AcademyQuizQuestion::class, 'question_id');
    }
}





<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademyQuizSection extends Model
{
    use HasFactory;

    protected $fillable = [
        'quiz_id',
        'titulo',
        'descricao',
        'ordem',
    ];

    public function quiz()
    {
        return $this->belongsTo(AcademyQuiz::class, 'quiz_id');
    }

    public function questions()
    {
        return $this->hasMany(AcademyQuizQuestion::class, 'section_id')->orderBy('ordem');
    }
}

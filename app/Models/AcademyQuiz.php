<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademyQuiz extends Model
{
    use HasFactory;

    protected $fillable = [
        'module_id',
        'formador_id',
        'titulo',
        'descricao',
        'pontuacao_maxima',
        'is_active',
        'is_draft',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'is_draft' => 'boolean',
        'pontuacao_maxima' => 'decimal:2',
    ];

    public function module()
    {
        return $this->belongsTo(AcademyModule::class, 'module_id');
    }

    public function trainer()
    {
        return $this->belongsTo(AcademyTrainer::class, 'formador_id');
    }

    public function questions()
    {
        return $this->hasMany(AcademyQuizQuestion::class, 'quiz_id')->orderBy('ordem');
    }

    public function attempts()
    {
        return $this->hasMany(AcademyQuizAttempt::class, 'quiz_id');
    }

    public function assignments()
    {
        return $this->hasMany(AcademyQuizAssignment::class, 'quiz_id');
    }

    public function sections()
    {
        return $this->hasMany(AcademyQuizSection::class, 'quiz_id')->orderBy('ordem');
    }
}

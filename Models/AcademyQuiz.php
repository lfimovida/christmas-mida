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
        'tempo_limite',
        'pontuacao_maxima',
        'is_active',
    ];

    protected $casts = [
        'pontuacao_maxima' => 'decimal:2',
        'is_active' => 'boolean',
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
}





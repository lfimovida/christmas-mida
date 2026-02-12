<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademyQuizDraftQuestion extends Model
{
    use HasFactory;

    protected $fillable = [
        'draft_id',
        'draft_section_id',
        'pergunta',
        'tipo',
        'pontuacao',
        'ordem',
    ];

    protected $casts = [
        'pontuacao' => 'decimal:2',
    ];

    // Expose section_id so the frontend (Edit.jsx) can use the same field name as regular quiz questions
    protected $appends = ['section_id'];

    public function getSectionIdAttribute()
    {
        return $this->draft_section_id;
    }

    public function draft()
    {
        return $this->belongsTo(AcademyQuizDraft::class, 'draft_id');
    }

    public function section()
    {
        return $this->belongsTo(AcademyQuizDraftSection::class, 'draft_section_id');
    }

    public function options()
    {
        return $this->hasMany(AcademyQuizDraftQuestionOption::class, 'draft_question_id')->orderBy('ordem');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademyQuizDraftSection extends Model
{
    use HasFactory;

    protected $fillable = [
        'draft_id',
        'titulo',
        'descricao',
        'ordem',
    ];

    public function draft()
    {
        return $this->belongsTo(AcademyQuizDraft::class, 'draft_id');
    }

    public function questions()
    {
        return $this->hasMany(AcademyQuizDraftQuestion::class, 'draft_section_id')->orderBy('ordem');
    }
}

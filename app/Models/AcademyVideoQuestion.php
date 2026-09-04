<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Pergunta (parent_id null) ou resposta (parent_id preenchido) sobre um vídeo
 * da Academia — separador "Perguntas e Respostas" da Área do Formando.
 */
class AcademyVideoQuestion extends Model
{
    use HasFactory;

    protected $fillable = [
        'video_id',
        'user_id',
        'parent_id',
        'body',
    ];

    public function video()
    {
        return $this->belongsTo(AcademyModuleVideo::class, 'video_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function parent()
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function replies()
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('created_at');
    }
}

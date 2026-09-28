<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademyModule extends Model
{
    use HasFactory;

    protected $fillable = [
        'nome',
        'tipo',
        'descricao',
        'ordem',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'ordem' => 'integer',
    ];

    public function classes()
    {
        return $this->hasMany(AcademyClass::class, 'module_id');
    }

    public function quizzes()
    {
        return $this->hasMany(AcademyQuiz::class, 'module_id');
    }

    public function evaluations()
    {
        return $this->hasMany(AcademyModuleEvaluation::class, 'module_id');
    }

    public function videos()
    {
        return $this->hasMany(AcademyModuleVideo::class, 'module_id')->orderBy('ordem');
    }

    public function sections()
    {
        return $this->hasMany(AcademyModuleSection::class, 'module_id')->orderBy('ordem');
    }

    /**
     * O formando (user) concluiu TODOS os vídeos deste módulo?
     *
     * Usado como pré-requisito para desbloquear o teste do módulo (LF-271) —
     * validado no servidor, não confiável apenas no cliente. Um módulo sem
     * vídeos não impõe qualquer bloqueio (retorna true).
     */
    public function videosCompletedBy(int $userId): bool
    {
        $videoIds = $this->videos()->pluck('id');

        if ($videoIds->isEmpty()) {
            return true;
        }

        $completedCount = AcademyVideoProgress::where('user_id', $userId)
            ->whereIn('video_id', $videoIds)
            ->whereNotNull('completed_at')
            ->count();

        return $completedCount === $videoIds->count();
    }

    /**
     * Mapeia o cargo pretendido do formando (candidato) para o `tipo` do módulo.
     * Os valores de cargo_pretendido vêm do formulário de candidatos
     * ("Consultor" / "Diretor de Equipa" / "Diretor Distrito Júnior").
     */
    public static function tipoForCargo(?string $cargo): ?string
    {
        return match (trim((string) $cargo)) {
            'Consultor' => 'consultor',
            'Diretor de Equipa' => 'diretor_equipa',
            'Diretor Distrito Júnior', 'Diretor de Distrito' => 'diretor_distrito',
            default => null,
        };
    }
}

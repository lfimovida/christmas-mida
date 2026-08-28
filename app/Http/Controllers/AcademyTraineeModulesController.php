<?php

namespace App\Http\Controllers;

use App\Models\AcademyModule;
use App\Models\AcademyModuleVideo;
use App\Models\AcademyTrainee;
use App\Models\AcademyVideoProgress;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/**
 * Área do formando (Trainee): "Os Meus Módulos" — vê os vídeos dos módulos do
 * seu perfil, com bloqueio de avanço no player e conclusão por vídeo.
 */
class AcademyTraineeModulesController extends Controller
{
    /**
     * Lista os módulos (ativos) do tipo correspondente ao perfil do formando,
     * com os vídeos e o progresso pessoal (visto até ao fim / concluído).
     */
    public function index()
    {
        $user = Auth::user();
        $trainee = AcademyTrainee::where('user_id', $user->id)->with('candidate')->first();

        if (!$trainee) {
            return redirect()->route('homepage')->with('error', 'Não é formando.');
        }

        $tipo = AcademyModule::tipoForCargo($trainee->candidate?->cargo_pretendido);

        $query = AcademyModule::where('is_active', true)->with('videos');
        // Sem perfil reconhecido → mostra todos os ativos (fallback) para o
        // formando nunca ficar sem conteúdo.
        if ($tipo) {
            $query->where('tipo', $tipo);
        }
        $modules = $query->orderBy('ordem')->get();

        $progress = AcademyVideoProgress::where('user_id', $user->id)
            ->get()
            ->keyBy('video_id');

        $payload = $modules->map(function ($module) use ($progress) {
            $videos = $module->videos->map(function ($v) use ($progress) {
                $p = $progress->get($v->id);
                return [
                    'id' => $v->id,
                    'titulo' => $v->titulo ?: $v->original_name,
                    'url' => $v->url,
                    'reached_end' => (bool) ($p?->reached_end),
                    'completed' => $p?->completed_at !== null,
                    'completed_at' => $p?->completed_at?->toISOString(),
                ];
            });
            $total = $videos->count();
            $done = $videos->where('completed', true)->count();

            return [
                'id' => $module->id,
                'nome' => $module->nome,
                'descricao' => $module->descricao,
                'videos' => $videos->values(),
                'total_videos' => $total,
                'completed_videos' => $done,
                'is_completed' => $total > 0 && $done === $total,
            ];
        });

        return Inertia::render('Academy/Trainee/Modules', [
            'modules' => $payload->values(),
            'profile' => $trainee->candidate?->cargo_pretendido,
        ]);
    }

    /**
     * Marca que o formando viu o vídeo até ao fim (o player chama isto no evento
     * "ended"). É o pré-requisito para poder concluir.
     */
    public function markReachedEnd($videoId)
    {
        $user = Auth::user();
        $video = AcademyModuleVideo::findOrFail($videoId);

        $p = AcademyVideoProgress::firstOrNew([
            'user_id' => $user->id,
            'video_id' => $video->id,
        ]);
        $p->reached_end = true;
        $p->save();

        return back(303);
    }

    /**
     * Marca o vídeo como concluído. Só é aceite depois de o vídeo ter sido visto
     * até ao fim (reached_end) — o botão no frontend também só desbloqueia aí,
     * mas validamos no servidor para não ser contornável.
     */
    public function complete($videoId)
    {
        $user = Auth::user();
        $video = AcademyModuleVideo::findOrFail($videoId);

        $p = AcademyVideoProgress::firstOrNew([
            'user_id' => $user->id,
            'video_id' => $video->id,
        ]);

        if (!$p->reached_end) {
            return back()->withErrors(['video' => 'Tens de ver o vídeo até ao fim antes de o marcar como concluído.']);
        }

        if (!$p->completed_at) {
            $p->completed_at = now();
            $p->save();
        }

        return back(303)->with('success', 'Vídeo marcado como concluído.');
    }
}

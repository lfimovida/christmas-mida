<?php

namespace App\Http\Controllers;

use App\Models\AcademyModule;
use App\Models\AcademyVideoGeneration;
use App\Services\Academy\VideoGeneration\VideoGenerationService;
use App\Services\Academy\VideoGeneration\VideoWorkerClient;
use App\Support\Features;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * LF-100445 — a Academia pede à Mida o vídeo de um módulo a partir de um guião.
 * Rotas de gestão (AcademyDirector, CEO, SuperAdmin), como a edição do módulo.
 */
class AcademyVideoGenerationsController extends Controller
{
    public function store(Request $request, VideoGenerationService $service, $moduleId)
    {
        abort_unless(Features::academyVideoGeneration(), 404);

        $module = AcademyModule::findOrFail($moduleId);

        $validated = $request->validate([
            'titulo' => 'required|string|max:255',
            'script' => 'required|string|max:'.AcademyVideoGeneration::MAX_SCRIPT_CHARS,
            'section_id' => ['nullable', 'integer', Rule::exists('academy_module_sections', 'id')->where('module_id', $module->id)],
        ], [
            'titulo.required' => 'Indique o título do vídeo.',
            'script.required' => 'Cole o guião que a Mida vai ler.',
            'script.max' => 'O guião é demasiado longo para um vídeo (máx. '.number_format(AcademyVideoGeneration::MAX_SCRIPT_CHARS, 0, ',', '.').' caracteres). Divida-o em vários vídeos, um por capítulo.',
        ]);

        $generation = $service->request($module, $validated['titulo'], $validated['script'], $validated['section_id'] ?? null, Auth::user());

        return back()->with(...$this->flash($generation));
    }

    /** Volta a pedir uma versão que falhou (o mesmo guião, a mesma versão). */
    public function retry($moduleId, $generationId)
    {
        abort_unless(Features::academyVideoGeneration(), 404);

        $generation = AcademyVideoGeneration::where('module_id', $moduleId)->findOrFail($generationId);
        if ($generation->status !== AcademyVideoGeneration::FAILED) {
            return back()->with('error', 'Só se pode repetir um vídeo cuja geração falhou.');
        }

        // created_at/dispatched_at recomeçam: a varredura de desistência do sync
        // conta a espera desde aqui, não desde o pedido original (senão matava
        // a repetição de um pedido com mais de uma hora). A entrega ao worker
        // é do sync, não deste pedido web.
        $generation->forceFill([
            'status' => AcademyVideoGeneration::QUEUED,
            'error' => null,
            'finished_at' => null,
            'dispatched_at' => null,
            'created_at' => now(),
        ])->save();

        return back()->with(...$this->flash($generation->refresh()));
    }

    /**
     * O que a página de edição do módulo mostra: as últimas versões pedidas,
     * sem o guião completo (só o início, para reconhecer o pedido).
     */
    public static function forModule(AcademyModule $module): array
    {
        return AcademyVideoGeneration::with('requester:id,name')
            ->where('module_id', $module->id)
            ->latest('id')
            ->limit(30)
            ->get()
            ->map(fn (AcademyVideoGeneration $g) => [
                'id' => $g->id,
                'titulo' => $g->titulo,
                'version' => $g->version,
                'status' => $g->status,
                'error' => $g->error,
                'duration' => $g->duration,
                'video_id' => $g->video_id,
                'script_excerpt' => mb_substr($g->script, 0, 160),
                'script' => $g->script,
                'section_id' => $g->section_id,
                'requested_by' => $g->requester?->name,
                'created_at' => $g->created_at?->toIso8601String(),
                'finished_at' => $g->finished_at?->toIso8601String(),
            ])
            ->all();
    }

    public static function workerConfigured(): bool
    {
        return app(VideoWorkerClient::class)->configured();
    }

    private function flash(AcademyVideoGeneration $generation): array
    {
        return match ($generation->status) {
            AcademyVideoGeneration::GENERATING => ['success', 'A Mida está a gerar o vídeo. Avisamos quando estiver pronto (normalmente 1 a 3 minutos por cada 3 minutos de vídeo).'],
            AcademyVideoGeneration::FAILED => ['error', 'O gerador recusou o pedido: '.$generation->error],
            default => ['success', 'Pedido guardado. A Mida começa dentro de um minuto e avisamos quando o vídeo estiver pronto.'],
        };
    }
}

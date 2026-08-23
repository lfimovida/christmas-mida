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
 * Área do formando (Trainee): "Os Meus Módulos" — vídeos organizados em secções
 * (LF-271), com bloqueio de avanço no player e desbloqueio sequencial.
 *
 * NO-SKIP (validado no servidor, não confiável apenas no cliente):
 *  - academy_video_progress.furthest_position guarda o ponto máximo (segundos)
 *    que o formando viu de facto;
 *  - o endpoint progress() só aceita uma posição que não salte para além de
 *    furthest_position + TOLERÂNCIA — um salto maior é rejeitado (422);
 *  - reached_end é decidido no servidor (furthest >= duration - EPS), nunca por
 *    um flag enviado pelo cliente;
 *  - complete() exige reached_end (servidor) e que o vídeo esteja desbloqueado.
 */
class AcademyTraineeModulesController extends Controller
{
    /**
     * Tolerância (segundos) de avanço EXTRA por reporte, para além do tempo real
     * decorrido desde o último reporte (buffering/jitter/latência). O teto de
     * avanço por heartbeat é (agora - updated_at) + esta tolerância — não um
     * valor fixo — de modo a que percorrer o vídeo custe tempo real (impede o
     * "walk" de +Ns em loop e o truque do playbackRate elevado).
     */
    private const FWD_TOLERANCE = 8.0;

    /**
     * Fração da duração (autoritativa) a partir da qual o vídeo é considerado
     * visto "até ao fim". Uma FRAÇÃO (não uma margem fixa em segundos): uma
     * duração minúscula/absurda não satisfaz reached_end trivialmente.
     */
    private const END_FRACTION = 0.98;

    /**
     * Duração mínima (segundos) que aceitamos FIXAR no primeiro reporte quando o
     * staff não definiu a duração do vídeo. Evita que um pedido forjado com uma
     * duração minúscula (ex.: duration=1) se torne "autoritativa" e conclua o
     * vídeo de imediato.
     */
    private const MIN_PINNABLE_DURATION = 5.0;

    /**
     * Chave de ordenação global de um vídeo dentro do módulo: secção (ordem) e
     * depois ordem do vídeo. Vídeos sem secção vão para o fim. Chave numérica
     * composta única para uma ordenação estável (o `sortBy` multi-critério com
     * closures não é fiável em todas as versões).
     */
    private static function videoSortKey(AcademyModuleVideo $v): int
    {
        $sectionOrder = $v->section ? (int) $v->section->ordem : 1000000;

        return $sectionOrder * 1000000 + (int) $v->ordem;
    }

    public function index()
    {
        $user = Auth::user();
        $trainee = AcademyTrainee::where('user_id', $user->id)->with('candidate')->first();

        if (!$trainee) {
            return redirect()->route('homepage')->with('error', 'Não é formando.');
        }

        $tipo = AcademyModule::tipoForCargo($trainee->candidate?->cargo_pretendido);

        $query = AcademyModule::where('is_active', true)
            ->with(['sections', 'videos.section']);
        // Sem perfil reconhecido → mostra todos os ativos (fallback) para o
        // formando nunca ficar sem conteúdo.
        if ($tipo) {
            $query->where('tipo', $tipo);
        }
        $modules = $query->orderBy('ordem')->get();

        $progress = AcademyVideoProgress::where('user_id', $user->id)
            ->get()
            ->keyBy('video_id');

        $payload = $modules->map(fn ($module) => $this->buildModulePayload($module, $progress));

        return Inertia::render('Academy/Trainee/Modules', [
            'modules' => $payload->values(),
            'profile' => $trainee->candidate?->cargo_pretendido,
        ]);
    }

    /**
     * Monta o módulo com as suas secções ordenadas, os vídeos por secção e o
     * gating sequencial (um vídeo só desbloqueia quando o anterior está
     * concluído). Vídeos sem secção caem numa secção implícita "Geral".
     */
    private function buildModulePayload(AcademyModule $module, $progress): array
    {
        // Ordem global dos vídeos: por secção (ordem) e depois por ordem do vídeo.
        $orderedVideos = $module->videos
            ->sortBy(fn ($v) => self::videoSortKey($v))
            ->values();

        // Gate sequencial: o 1.º vídeo está sempre desbloqueado; os seguintes
        // só desbloqueiam quando o vídeo imediatamente anterior está concluído.
        $unlocked = [];
        $prevCompleted = true;
        foreach ($orderedVideos as $v) {
            $completed = $progress->get($v->id)?->completed_at !== null;
            $unlocked[$v->id] = $prevCompleted;
            $prevCompleted = $prevCompleted && $completed;
        }

        $mapVideo = function ($v) use ($progress, $unlocked) {
            $p = $progress->get($v->id);
            return [
                'id' => $v->id,
                'section_id' => $v->section_id,
                'titulo' => $v->titulo ?: $v->original_name,
                'url' => $v->url,
                'furthest_position' => (float) ($p?->furthest_position ?? 0),
                // Duração autoritativa (vídeo) tem precedência; a do progresso é
                // só fallback informativo.
                'duration' => $v->duration !== null
                    ? (float) $v->duration
                    : ($p?->duration !== null ? (float) $p->duration : null),
                'reached_end' => (bool) ($p?->reached_end),
                'completed' => $p?->completed_at !== null,
                'completed_at' => $p?->completed_at?->toISOString(),
                'unlocked' => (bool) ($unlocked[$v->id] ?? false),
            ];
        };

        // Secções declaradas + secção implícita "Geral" para vídeos sem secção.
        $sections = collect();
        foreach ($module->sections as $section) {
            $vids = $orderedVideos->where('section_id', $section->id)->map($mapVideo)->values();
            $sections->push([
                'id' => $section->id,
                'titulo' => $section->titulo ?: 'Secção',
                'ordem' => $section->ordem,
                'total' => $vids->count(),
                'done' => $vids->where('completed', true)->count(),
                'videos' => $vids,
            ]);
        }
        $orphans = $orderedVideos->whereNull('section_id')->map($mapVideo)->values();
        if ($orphans->isNotEmpty()) {
            $sections->push([
                'id' => null,
                'titulo' => 'Geral',
                'ordem' => PHP_INT_MAX,
                'total' => $orphans->count(),
                'done' => $orphans->where('completed', true)->count(),
                'videos' => $orphans,
            ]);
        }

        $total = $orderedVideos->count();
        $done = $orderedVideos->filter(fn ($v) => $progress->get($v->id)?->completed_at !== null)->count();

        return [
            'id' => $module->id,
            'nome' => $module->nome,
            'descricao' => $module->descricao,
            'sections' => $sections->values(),
            'total_videos' => $total,
            'completed_videos' => $done,
            'is_completed' => $total > 0 && $done === $total,
            // O teste do módulo só desbloqueia quando todos os vídeos estão
            // concluídos (integra com a atribuição de teste do #210).
            'test_unlocked' => $total > 0 && $done === $total,
        ];
    }

    /**
     * Heartbeat de progresso do player. Recebe a posição atual e a duração do
     * vídeo. Valida no servidor que a posição não salta para além do ponto
     * máximo já visto (+ tolerância) e persiste furthest_position. Decide
     * reached_end pelo servidor. NÃO confia em nenhum flag do cliente.
     */
    public function progress(Request $request, $videoId)
    {
        $user = Auth::user();
        $video = AcademyModuleVideo::findOrFail($videoId);

        $data = $request->validate([
            'position' => 'required|numeric|min:0',
            'duration' => 'nullable|numeric|min:0',
        ]);

        // MED-5: só aceita progresso em módulos do currículo ATIVO do formando
        // (ativo + do tipo do seu cargo). Impede escrever progresso num vídeo de
        // outro tipo/perfil ou de um módulo arquivado.
        if (!$this->videoInTraineeCurriculum($video, $user)) {
            return response()->json([
                'message' => 'Este vídeo não faz parte da tua formação.',
            ], 403);
        }

        // O vídeo tem de estar desbloqueado para o formando (gate sequencial).
        if (!$this->videoUnlockedForUser($video, $user->id)) {
            return response()->json([
                'message' => 'Este vídeo ainda está bloqueado. Conclui o vídeo anterior primeiro.',
            ], 403);
        }

        $p = AcademyVideoProgress::firstOrNew([
            'user_id' => $user->id,
            'video_id' => $video->id,
        ]);
        $p->furthest_position ??= 0;

        $position = (float) $data['position'];
        $reported = isset($data['duration']) ? (float) $data['duration'] : null;

        // BLOCKER 1: a duração é AUTORITATIVA (vídeo), NUNCA a do pedido. O valor
        // reportado só serve para o fallback de "fixar no primeiro reporte".
        $authDuration = $this->authoritativeDuration($video, $reported);
        // Mantém a coluna do progresso alinhada (apenas informativa).
        if ($authDuration !== null) {
            $p->duration = $authDuration;
        }

        // Já concluído/visto até ao fim → navegação livre, sem re-validar saltos.
        if ($p->reached_end) {
            $p->save();

            return response()->json([
                'furthest_position' => (float) $p->furthest_position,
                'reached_end' => true,
            ]);
        }

        // BLOCKER 2: o avanço por reporte está limitado pelo TEMPO REAL decorrido
        // desde o último reporte (+ tolerância). Concluir uma hora de vídeo passa
        // a custar ~uma hora — um "walk" de +Ns em loop (ou playbackRate=16) é
        // rejeitado porque não há tempo real que o justifique. Numa linha nova
        // (sem updated_at) o teto inicial é apenas a tolerância.
        $elapsed = ($p->exists && $p->updated_at)
            ? max(0.0, now()->getTimestamp() - $p->updated_at->getTimestamp())
            : 0.0;
        $maxForward = $elapsed + self::FWD_TOLERANCE;

        if ($position > $p->furthest_position + $maxForward) {
            // Não guarda (não toca em updated_at) — o relógio de tempo real
            // continua a contar a partir do último reporte aceite.
            return response()->json([
                'message' => 'Não é possível avançar o vídeo. Continua a ver a partir do último ponto visto.',
                'furthest_position' => (float) $p->furthest_position,
            ], 422);
        }

        if ($position > $p->furthest_position) {
            $p->furthest_position = $position;
        }

        // reached_end decidido no servidor, por FRAÇÃO da duração AUTORITATIVA
        // (nunca por um flag do cliente nem pela duração do pedido).
        if ($authDuration !== null && $p->furthest_position >= self::END_FRACTION * $authDuration) {
            $p->reached_end = true;
        }

        $p->save();

        return response()->json([
            'furthest_position' => (float) $p->furthest_position,
            'reached_end' => (bool) $p->reached_end,
        ]);
    }

    /**
     * Resolve a duração AUTORITATIVA de um vídeo (segundos), sem NUNCA confiar na
     * duração de um único pedido para a decisão de reached_end:
     *
     *  1. Se o staff definiu (ou já foi fixada) uma duração no vídeo, é essa.
     *  2. Caso contrário, "fixa no primeiro reporte": guarda a primeira duração
     *     PLAUSÍVEL reportada (>= MIN_PINNABLE_DURATION) e trata-a a partir daí
     *     como autoritativa. Uma duração minúscula/ausente não é fixada — o
     *     reached_end fica simplesmente por atingir até o staff a definir.
     *
     * (Nota/futuro: adicionar ffprobe à imagem e extrair a duração no upload
     *  em AcademyModulesController::createVideo eliminaria este passo manual.)
     */
    private function authoritativeDuration(AcademyModuleVideo $video, ?float $reported): ?float
    {
        if ($video->duration !== null && $video->duration > 0) {
            return (float) $video->duration;
        }

        if ($reported !== null && $reported >= self::MIN_PINNABLE_DURATION) {
            $video->duration = $reported;
            $video->save();

            return $reported;
        }

        return null;
    }

    /**
     * O vídeo pertence ao currículo ATIVO do formando? (MED-5)
     *
     * Espelha a seleção de index(): módulo ativo e — quando o cargo do formando
     * mapeia para um tipo reconhecido — do mesmo tipo. Sem tipo reconhecido, o
     * index() mostra todos os módulos ativos (fallback), por isso aqui também se
     * aceita qualquer módulo ativo.
     */
    private function videoInTraineeCurriculum(AcademyModuleVideo $video, $user): bool
    {
        $trainee = AcademyTrainee::where('user_id', $user->id)->with('candidate')->first();
        if (!$trainee) {
            return false;
        }

        $module = $video->module;
        if (!$module || !$module->is_active) {
            return false;
        }

        $tipo = AcademyModule::tipoForCargo($trainee->candidate?->cargo_pretendido);

        return $tipo === null || $module->tipo === $tipo;
    }

    /**
     * Marca o vídeo como concluído. Exige (validado no servidor) que o vídeo
     * tenha sido visto até ao fim e que esteja desbloqueado.
     */
    public function complete($videoId)
    {
        $user = Auth::user();
        $video = AcademyModuleVideo::findOrFail($videoId);

        // MED-5: só permite concluir vídeos do currículo ATIVO do formando.
        if (!$this->videoInTraineeCurriculum($video, $user)) {
            return back()->withErrors(['video' => 'Este vídeo não faz parte da tua formação.']);
        }

        if (!$this->videoUnlockedForUser($video, $user->id)) {
            return back()->withErrors(['video' => 'Este vídeo ainda está bloqueado.']);
        }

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

    /**
     * O vídeo está desbloqueado para este formando? (gate sequencial: o vídeo
     * anterior — na ordem secção→ordem — tem de estar concluído). Reutiliza a
     * ordenação global do módulo para não divergir do frontend.
     */
    private function videoUnlockedForUser(AcademyModuleVideo $video, int $userId): bool
    {
        $module = $video->module;
        if (!$module) {
            return true;
        }

        $module->load(['videos.section']);
        $orderedVideos = $module->videos
            ->sortBy(fn ($v) => self::videoSortKey($v))
            ->values();

        $index = $orderedVideos->search(fn ($v) => (int) $v->id === (int) $video->id);
        if ($index === false || $index === 0) {
            return true;
        }

        $previous = $orderedVideos->get($index - 1);
        $prevProgress = AcademyVideoProgress::where('user_id', $userId)
            ->where('video_id', $previous->id)
            ->first();

        return $prevProgress?->completed_at !== null;
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\AcademyModule;
use App\Models\AcademyModuleVideo;
use App\Models\AcademyTrainee;
use App\Models\AcademyVideoProgress;
use App\Support\VideoDuration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

/**
 * Área do formando (Trainee): "A Minha Formação" — vídeos organizados em
 * secções (LF-271), com bloqueio de avanço no player e desbloqueio sequencial.
 * (A antiga página "Os Meus Módulos" foi absorvida por esta — LF-100057.)
 *
 * NO-SKIP (validado no servidor, não confiável apenas no cliente):
 *  - academy_video_progress.furthest_position guarda o ponto máximo (segundos)
 *    que o formando viu de facto;
 *  - academy_video_progress.watch_seconds guarda o ORÇAMENTO CUMULATIVO de tempo
 *    real já creditado a esta linha; a posição aceite nunca ultrapassa esse
 *    orçamento + TOLERÂNCIA — um salto maior é rejeitado (422);
 *  - reached_end é decidido no servidor (furthest >= FRAÇÃO * duração
 *    autoritativa), nunca por um flag enviado pelo cliente;
 *  - a duração autoritativa vem SEMPRE do servidor (staff, ou lida do próprio
 *    ficheiro) — nunca do pedido. Sem duração, o vídeo NÃO pode ser concluído
 *    (falha fechada);
 *  - complete() exige reached_end (servidor) e que o vídeo esteja desbloqueado.
 *
 * ÂMBITO (honestidade): o no-skip protege o REGISTO DE CONCLUSÃO, não o
 * conteúdo. Enquanto o ficheiro estiver no disco público, o mp4 continua
 * acessível por URL direto a quem souber o caminho — fechar isso é o objeto de
 * LF-100090, que move os vídeos para o disco privado.
 *
 * DISCO: este controlador NÃO assume onde o ficheiro está. A leitura da duração
 * resolve o disco por AcademyModuleVideo::diskFor() (privado, depois público),
 * de modo a funcionar antes, durante e depois dessa migração. Fixar um disco
 * aqui seria uma falha SILENCIOSA de consequência grave: a leitura é fail-closed
 * e, sem duração, o formando não consegue concluir o vídeo — sem erro nem log.
 */
class AcademyTraineeModulesController extends Controller
{
    /**
     * Folga (segundos) ACIMA do orçamento de tempo real acumulado, para absorver
     * buffering/jitter/latência. É uma folga ABSOLUTA sobre o orçamento, não um
     * bónus por pedido: N reportes seguidos no mesmo segundo continuam limitados
     * à mesma posição máxima (orçamento + folga).
     */
    private const FWD_TOLERANCE = 8.0;

    /**
     * Tempo real máximo (segundos) creditado ao orçamento por reporte. Impede
     * que estar horas com a página aberta (ou uma pausa longa) acumule crédito
     * suficiente para depois saltar o vídeo inteiro de uma vez. O player envia
     * heartbeats a cada 4s (Formacao.jsx), muito abaixo deste teto.
     */
    private const MAX_CREDIT_PER_REPORT = 60.0;

    /**
     * Fração da duração (autoritativa) a partir da qual o vídeo é considerado
     * visto "até ao fim". Uma FRAÇÃO (não uma margem fixa em segundos): uma
     * duração minúscula/absurda não satisfaz reached_end trivialmente.
     */
    private const END_FRACTION = 0.98;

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

    /**
     * "A Minha Formação" (XD "Formando - Detalhe do Vídeo"): página única com o
     * player no-skip à esquerda, sidebar "Conteúdo da Formação | Mida" à
     * direita e os separadores Vista Geral / Perguntas e Respostas /
     * Observações / Feedbacks por baixo (dados do
     * AcademyTraineeFormacaoController).
     *
     * A navegação entre vídeos é por URL (/formacao/{videoId?}); por omissão
     * abre o primeiro vídeo desbloqueado ainda não concluído.
     */
    public function show(Request $request, $videoId = null)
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

        $payload = $modules->map(fn ($module) => $this->buildModulePayload($module, $progress))->values();

        // Numeração global tipo XD ("19. Nome do Vídeo") — contínua ao longo
        // de toda a formação (módulos → secções → vídeos, já ordenados).
        $n = 1;
        $flat = [];
        $payload = $payload->map(function (array $module) use (&$n, &$flat) {
            $module['sections'] = collect($module['sections'])->map(function (array $section) use (&$n, &$flat, $module) {
                $section['videos'] = collect($section['videos'])->map(function (array $video) use (&$n, &$flat, $module, $section) {
                    $video['numero'] = $n++;
                    $flat[] = $video + [
                        'module_nome' => $module['nome'],
                        'module_descricao' => $module['descricao'],
                        'section_titulo' => $section['titulo'],
                        'test_unlocked' => $module['test_unlocked'],
                    ];
                    return $video;
                })->values();
                return $section;
            })->values();
            return $module;
        });

        $flat = collect($flat);

        // Vídeo atual: o pedido no URL (404 se não pertencer à formação;
        // de volta ao início se ainda estiver bloqueado) ou, por omissão, o
        // primeiro desbloqueado ainda não concluído.
        $current = null;
        if ($videoId !== null) {
            $current = $flat->firstWhere('id', (int) $videoId);
            if (!$current) {
                abort(404);
            }
            if (!$current['unlocked']) {
                return redirect()->route('academy.trainee.formacao')
                    ->with('error', 'Este vídeo ainda está bloqueado. Conclui o vídeo anterior primeiro.');
            }
        } else {
            $current = $flat->first(fn ($v) => $v['unlocked'] && !$v['completed'])
                ?? $flat->first(fn ($v) => $v['unlocked'])
                ?? $flat->first();
        }

        // Observação (privada) e feedback próprios sobre o vídeo atual.
        $note = $current
            ? \App\Models\AcademyVideoNote::where('user_id', $user->id)->where('video_id', $current['id'])->first()
            : null;
        $feedback = $current
            ? \App\Models\AcademyVideoFeedback::where('user_id', $user->id)->where('video_id', $current['id'])->first()
            : null;

        $cargo = trim((string) $trainee->candidate?->cargo_pretendido);

        return Inertia::render('Academy/Trainee/Formacao', [
            'formacao' => [
                'titulo' => $cargo !== '' ? "Formação de {$cargo}" : 'A Minha Formação',
                'perfil' => $cargo !== '' ? $cargo : null,
            ],
            'modules' => $payload->values(),
            'current' => $current,
            'qa' => $current ? AcademyTraineeFormacaoController::qaPayloadFor($current['id']) : [],
            'note' => $note?->body,
            'feedback' => $feedback ? ['rating' => $feedback->rating, 'comment' => $feedback->comment] : null,
            // LF-1511 — o separador «Mida» abre ao formando aqui, mesmo sem
            // o Trainee em «Quem vê a Mida» (MidaAccess::academyForUser).
            'midaAcademy' => \App\Support\MidaAccess::academyForUser($user),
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
                'module_id' => $v->module_id,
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
        if (!self::videoUnlockedForUser($video, $user->id)) {
            return response()->json([
                'message' => 'Este vídeo ainda está bloqueado. Conclui o vídeo anterior primeiro.',
            ], 403);
        }

        $p = AcademyVideoProgress::firstOrNew([
            'user_id' => $user->id,
            'video_id' => $video->id,
        ]);
        $p->furthest_position ??= 0;
        $p->watch_seconds ??= 0;

        $position = (float) $data['position'];

        // BLOCKER 1: a duração é AUTORITATIVA (servidor), NUNCA a do pedido. O
        // campo `duration` do pedido é aceite pela validação por compatibilidade
        // com o player, mas é deliberadamente IGNORADO aqui.
        $authDuration = $this->authoritativeDuration($video);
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

        // BLOCKER 2: a posição aceite está limitada pelo ORÇAMENTO CUMULATIVO de
        // tempo real desta linha de progresso, não por um delta por pedido. Cada
        // reporte aceite credita ao orçamento o tempo real decorrido desde o
        // último reporte aceite (no máximo MAX_CREDIT_PER_REPORT). Como o teto é
        // absoluto (orçamento + folga) e não incremental, 40 reportes no mesmo
        // segundo creditam ~0s e não avançam nada: percorrer uma hora de vídeo
        // custa mesmo ~uma hora de tempo real. (Era esta a intenção do código
        // anterior, mas o teto era `furthest + elapsed + folga` — incremental —
        // e um "walk" de reportes ganhava +8s de graça em cada um.)
        $elapsed = ($p->exists && $p->updated_at)
            ? max(0.0, (float) (now()->getTimestamp() - $p->updated_at->getTimestamp()))
            : 0.0;
        $budget = (float) $p->watch_seconds + min($elapsed, self::MAX_CREDIT_PER_REPORT);

        if ($position > $budget + self::FWD_TOLERANCE) {
            // Não guarda (não toca em updated_at nem no orçamento) — o relógio de
            // tempo real continua a contar a partir do último reporte aceite.
            return response()->json([
                'message' => 'Não é possível avançar o vídeo. Continua a ver a partir do último ponto visto.',
                'furthest_position' => (float) $p->furthest_position,
            ], 422);
        }

        $p->watch_seconds = $budget;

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
     * Resolve a duração AUTORITATIVA de um vídeo (segundos). Só o SERVIDOR pode
     * ser fonte desta duração:
     *
     *  1. A duração confirmada pelo staff no editor do módulo (obrigatória no
     *     upload — AcademyModulesController).
     *  2. Rede de segurança para vídeos antigos (a coluna `duration` foi
     *     adicionada sem backfill): lê a duração do PRÓPRIO ficheiro e guarda-a.
     *  3. Caso contrário null → o vídeo NÃO pode atingir reached_end nem ser
     *     concluído. Falha FECHADA.
     *
     * Aqui NÃO existe qualquer "fixar a duração reportada pelo cliente": era esse
     * fallback que permitia a um único POST forjado `{position:5, duration:5}`
     * fixar 5s como duração autoritativa do vídeo — dentro da folga de avanço, e
     * portanto imediatamente "visto até ao fim". Pior: a duração envenenada
     * ficava gravada no vídeo e valia para TODOS os formandos.
     *
     * O resultado da leitura do ficheiro é cacheado (inclusive o falhanço) para
     * não reabrir o ficheiro a cada heartbeat.
     */
    private function authoritativeDuration(AcademyModuleVideo $video): ?float
    {
        if ($video->duration !== null && $video->duration > 0) {
            return (float) $video->duration;
        }

        if (!$video->path) {
            return null;
        }

        // O disco resolve-se pelo sítio onde o ficheiro ESTÁ (privado ou público
        // — ver AcademyModuleVideo::DISKS), nunca por um disco fixo: os vídeos
        // estão a mudar de `public` para `private` (LF-100090) e um leitor que
        // fixasse `public` deixaria de encontrar o ficheiro em silêncio. Como
        // esta leitura é fail-closed, isso tornaria IMPOSSÍVEL concluir qualquer
        // vídeo sem `duration` preenchida pelo staff.
        $disk = $video->resolveDisk();

        // O disco entra na CHAVE da cache. Duas razões:
        //  - versiona (o `.v2` invalida os 0.0 gravados pela versão que só olhava
        //    para o `public`, que de outro modo prendiam o formando até 6h);
        //  - auto-repara: quando a migração move o ficheiro para o `private`, a
        //    chave muda de "…none"/"…public" para "…private" e o falhanço
        //    anterior deixa de ser servido — sem passo de deploy nenhum.
        $probed = Cache::remember(
            "academy.video.{$video->id}.duration_probe.v2." . ($disk ?? 'none'),
            now()->addHours(6),
            function () use ($video, $disk) {
                if ($disk === null) {
                    return 0.0;
                }

                return VideoDuration::fromFile(Storage::disk($disk)->path($video->path)) ?? 0.0;
            }
        );

        if ($probed > 0) {
            $video->duration = $probed;
            $video->save();

            return (float) $probed;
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

        if (!self::videoUnlockedForUser($video, $user->id)) {
            return back()->withErrors(['video' => 'Este vídeo ainda está bloqueado.']);
        }

        // FALHA FECHADA: sem duração autoritativa (staff ou lida do ficheiro) o
        // servidor não tem como saber o que é "ver até ao fim" — e não vai
        // aceitar a palavra do cliente. O vídeo fica por concluir até a Academia
        // preencher a duração no editor do módulo.
        if ($this->authoritativeDuration($video) === null) {
            return back()->withErrors([
                'video' => 'Este vídeo ainda não tem a duração definida pela Academia, por isso não pode ser concluído. Fala com o teu formador.',
            ]);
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
     * O vídeo está desbloqueado para este formando?
     *
     * Gate sequencial CUMULATIVO: TODOS os vídeos anteriores (na ordem
     * secção→ordem) têm de estar concluídos — a mesma regra que buildModulePayload
     * usa para o `unlocked` que o frontend mostra. Antes, o lado da escrita só
     * verificava o vídeo IMEDIATAMENTE anterior, pelo que era mais fraco do que
     * o lado da leitura: bastava concluir o vídeo N-1 (ex.: um vídeo curto) para
     * escrever progresso no N mesmo com buracos atrás.
     *
     * Público e estático para o AcademyTraineeFormacaoController aplicar o mesmo
     * gate ao Q&A / observações / feedback, sem duplicar a regra.
     */
    public static function videoUnlockedForUser(AcademyModuleVideo $video, int $userId): bool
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

        $previousIds = $orderedVideos->take($index)->pluck('id')->all();

        $completed = AcademyVideoProgress::where('user_id', $userId)
            ->whereIn('video_id', $previousIds)
            ->whereNotNull('completed_at')
            ->count();

        return $completed === count($previousIds);
    }
}

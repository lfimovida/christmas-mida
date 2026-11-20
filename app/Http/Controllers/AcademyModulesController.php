<?php

namespace App\Http\Controllers;

use App\Models\AcademyModule;
use App\Models\AcademyModuleSection;
use App\Models\AcademyModuleVideo;
use App\Support\UploadLimit;
use App\Support\VideoDuration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class AcademyModulesController extends Controller
{
    public function index(Request $request)
    {
        $user = Auth::user();
        $isAcademyDirector = $user->hasRole('AcademyDirector') || $user->hasRole(['CEO', 'SuperAdmin']);

        $query = AcademyModule::query();

        // Filter by tipo if provided (filled() ignores null/empty values)
        if ($request->filled('tipo')) {
            $query->where('tipo', $request->tipo);
        }

        // Filter by estado (default: only active modules; archived ones are hidden)
        $estado = $request->get('estado', 'ativos');
        if ($estado === 'ativos') {
            $query->where('is_active', true);
        } elseif ($estado === 'arquivados') {
            $query->where('is_active', false);
        }
        // 'todos' => no filter

        $modules = $query->with(['videos', 'sections'])->orderBy('ordem')->get();

        return Inertia::render('Academy/Modules/Index', [
            'modules' => $modules,
            'isAcademyDirector' => $isAcademyDirector,
            'filters' => array_merge($request->only(['tipo']), ['estado' => $estado]),
        ]);
    }

    public function create(Request $request)
    {
        return Inertia::render('Academy/Modules/Create', [
            'maxUploadMb' => UploadLimit::effectiveVideoUploadMb(),
            // Set by the PostTooLargeException handler (bootstrap/app.php)
            // when a POST blows past PHP's post_max_size — the session isn't
            // available at that point, so the error travels as a query flag.
            // The flag carries the numeric limit (e.g. upload_error=64), so it
            // must be detected by presence, NOT ->boolean(): filter_var("64",
            // FILTER_VALIDATE_BOOLEAN) is false and would hide the banner.
            'uploadTooLarge' => $request->filled('upload_error'),
        ]);
    }

    /** LF-100654: tipos (detetados no ficheiro) servidos inline; = VIDEO_MIMES. */
    private const STREAM_INLINE_MIMES = [
        'video/mp4', 'video/quicktime', 'video/x-msvideo', 'video/x-matroska',
        'video/webm', 'video/mpeg', 'video/3gpp',
    ];

    // Accepted video upload size: config-driven (ACADEMY_VIDEO_MAX_UPLOAD_MB),
    // bounded by PHP's own limits — see App\Support\UploadLimit (LF-100061).
    private const VIDEO_MIMES = 'mimetypes:video/mp4,video/quicktime,video/x-msvideo,video/x-matroska,video/webm,video/mpeg,video/3gpp';

    public function store(Request $request)
    {
        $maxMb = UploadLimit::effectiveVideoUploadMb();

        $validated = $request->validate([
            'nome' => 'required|string|max:255',
            'tipo' => 'required|in:consultor,diretor_equipa,diretor_distrito',
            'descricao' => 'nullable|string',
            'ordem' => 'required|integer|min:0',
            'is_active' => 'boolean',
            'sections' => 'nullable|array',
            'sections.*.key' => 'required|string|max:64',
            'sections.*.titulo' => 'nullable|string|max:255',
            'videos' => 'nullable|array',
            'videos.*.titulo' => 'nullable|string|max:255',
            'videos.*.section_key' => 'nullable|string|max:64',
            // Duração autoritativa (segundos) — é ela que o servidor usa para
            // decidir o "visto até ao fim" no no-skip (LF-271). OBRIGATÓRIA: um
            // vídeo sem duração não pode ser concluído por ninguém (falha
            // fechada), por isso não o deixamos entrar sem ela. O formulário já
            // a marca com "*" e preenche-a sozinho a partir do ficheiro.
            'videos.*.duration' => 'required|numeric|min:1',
            'videos.*.file' => 'required|file|' . self::VIDEO_MIMES . '|max:' . ($maxMb * 1024),
        ], $this->videoValidationMessages($maxMb));

        $module = AcademyModule::create($validated);

        $sectionMap = $this->syncSections($module, $request->input('sections', []));

        foreach (array_values($request->input('videos', [])) as $index => $video) {
            $file = $request->file("videos.$index.file");
            if ($file) {
                $sectionId = $sectionMap[$video['section_key'] ?? null] ?? null;
                $this->createVideo($module, $file, $video['titulo'] ?? null, $index, $sectionId, $video['duration'] ?? null);
            }
        }

        return redirect()->route('academy.modules.index')->with('success', 'Módulo criado com sucesso.');
    }

    public function edit(Request $request, $id)
    {
        $module = AcademyModule::with(['videos', 'sections'])->findOrFail($id);

        return Inertia::render('Academy/Modules/Edit', [
            'module' => $module,
            'maxUploadMb' => UploadLimit::effectiveVideoUploadMb(),
            // Presence check, not ->boolean() — the flag carries the numeric
            // limit (upload_error=64), which filter_var()'s BOOLEAN reads as false.
            'uploadTooLarge' => $request->filled('upload_error'),
            // LF-100445 — vídeos pedidos à Mida a partir de um guião.
            // LF-100597 — painel atrás de ACADEMY_VIDEO_GENERATION_ENABLED.
            'videoGenerationEnabled' => \App\Support\Features::academyVideoGeneration(),
            'videoGenerations' => \App\Support\Features::academyVideoGeneration() ? AcademyVideoGenerationsController::forModule($module) : [],
            'videoGeneratorConfigured' => \App\Support\Features::academyVideoGeneration() && AcademyVideoGenerationsController::workerConfigured(),
            'scriptMaxChars' => \App\Models\AcademyVideoGeneration::MAX_SCRIPT_CHARS,
        ]);
    }

    public function update(Request $request, $id)
    {
        $module = AcademyModule::with('videos')->findOrFail($id);

        $maxMb = UploadLimit::effectiveVideoUploadMb();

        $rules = [
            'nome' => 'required|string|max:255',
            'tipo' => 'required|in:consultor,diretor_equipa,diretor_distrito',
            'descricao' => 'nullable|string',
            'ordem' => 'required|integer|min:0',
            'is_active' => 'boolean',
            'sections' => 'nullable|array',
            'sections.*.id' => 'nullable|integer',
            'sections.*.key' => 'required|string|max:64',
            'sections.*.titulo' => 'nullable|string|max:255',
            'videos' => 'nullable|array',
            'videos.*.id' => 'nullable|integer',
            'videos.*.titulo' => 'nullable|string|max:255',
            'videos.*.section_key' => 'nullable|string|max:64',
            // Duração autoritativa (segundos) — ver store(). Nas linhas que já
            // existem é opcional (deixar em branco não apaga o valor guardado);
            // num vídeo NOVO é obrigatória, como no upload inicial.
            'videos.*.duration' => 'nullable|numeric|min:1',
            // A row keeps an existing file (has id) OR uploads a new one.
            'videos.*.file' => 'nullable|file|' . self::VIDEO_MIMES . '|max:' . ($maxMb * 1024),
        ];

        foreach (array_values($request->input('videos', [])) as $index => $video) {
            if (empty($video['id'])) {
                $rules["videos.$index.duration"] = 'required|numeric|min:1';
            }
        }

        $validated = $request->validate($rules, $this->videoValidationMessages($maxMb));

        $module->update($validated);

        $sectionMap = $this->syncSections($module, $request->input('sections', []));

        $videos = array_values($request->input('videos', []));

        // Delete videos that are no longer present in the submitted list.
        $keptIds = collect($videos)->pluck('id')->filter()->map(fn ($id) => (int) $id)->all();
        // LF-100445 — só se apagam vídeos que o formulário CONHECIA quando foi
        // aberto (`loaded_video_ids`). Um vídeo que a Mida acabou de gerar
        // enquanto o staff tinha a página aberta não vem na lista e, sem isto,
        // gravar o formulário apagava-o. Vem como texto («1,2,3», ou vazio num
        // módulo sem vídeos: uma lista vazia não viaja num FormData). Um cliente
        // antigo (sem o campo) mantém o comportamento de sempre.
        $loadedIds = $request->has('loaded_video_ids')
            ? collect(explode(',', (string) $request->input('loaded_video_ids', '')))
                ->map(fn ($id) => (int) trim($id))->filter()->values()->all()
            : null;
        foreach ($module->videos as $existing) {
            if ($loadedIds !== null && !in_array($existing->id, $loadedIds, true)) {
                continue;
            }
            if (!in_array($existing->id, $keptIds, true)) {
                $this->deleteVideoFile($existing);
                $existing->delete();
            }
        }

        // Apply the submitted order: update kept rows, store newly uploaded files.
        foreach ($videos as $index => $video) {
            $file = $request->file("videos.$index.file");
            $sectionId = $sectionMap[$video['section_key'] ?? null] ?? null;

            if (!empty($video['id'])) {
                $attributes = [
                    'titulo' => isset($video['titulo']) ? trim($video['titulo']) : null,
                    'ordem' => $index,
                    'section_id' => $sectionId,
                ];
                // Só sobrepõe a duração autoritativa quando o staff a fornece —
                // não apaga um valor já fixado/definido ao deixar o campo vazio.
                if (isset($video['duration']) && $video['duration'] !== '' && $video['duration'] !== null) {
                    $attributes['duration'] = (float) $video['duration'];
                }
                $module->videos()->where('id', $video['id'])->update($attributes);
            } elseif ($file) {
                $this->createVideo($module, $file, $video['titulo'] ?? null, $index, $sectionId, $video['duration'] ?? null);
            }
        }

        return redirect()->route('academy.modules.index')->with('success', 'Módulo atualizado com sucesso.');
    }

    private function videoValidationMessages(int $maxMb): array
    {
        return [
            'videos.*.file.required' => 'É obrigatório selecionar um ficheiro de vídeo.',
            'videos.*.file.file' => 'O vídeo não foi carregado corretamente.',
            'videos.*.file.mimetypes' => 'O ficheiro tem de ser um vídeo (MP4, MOV, AVI, MKV, WEBM).',
            'videos.*.file.max' => "O vídeo excede o limite de {$maxMb} MB.",
            'videos.*.duration.required' => 'Indica a duração do vídeo em segundos (é o que permite validar que o formando o viu até ao fim).',
            'videos.*.duration.numeric' => 'A duração do vídeo tem de ser um número de segundos.',
            'videos.*.duration.min' => 'A duração do vídeo tem de ser de pelo menos 1 segundo.',
        ];
    }

    private function createVideo(AcademyModule $module, $file, ?string $titulo, int $ordem, ?int $sectionId = null, $duration = null): void
    {
        // LF-100090: os vídeos dos módulos ficam no disco PRIVADO. O acesso é
        // restrito por papel na rota de streaming; guardá-los em `public`
        // deixava-os alcançáveis por adivinhação em /storage/... contornando
        // essa proteção. Só se servem pela rota autenticada (streamVideo).
        $path = $file->store('academy/module-videos', 'private');

        $resolvedDuration = ($duration !== null && $duration !== '') ? (float) $duration : null;
        if ($resolvedDuration === null || $resolvedDuration <= 0) {
            // Lê a duração do ficheiro ACABADO DE GRAVAR, resolvendo o disco pelo
            // sítio onde ele está (ver AcademyModuleVideo::DISKS) em vez de fixar
            // o mesmo literal do `store()` acima. Assim a linha do `store()` pode
            // mudar de disco (LF-100090 move os vídeos para o `private`) sem que
            // esta leitura passe a apontar para um sítio vazio — o que devolveria
            // null e deixaria o vídeo sem duração, logo impossível de concluir.
            $diskName = AcademyModuleVideo::diskFor($path);
            $resolvedDuration = $diskName
                ? VideoDuration::fromFile(Storage::disk($diskName)->path($path))
                : null;
        }

        $module->videos()->create([
            'titulo' => $titulo !== null && trim($titulo) !== '' ? trim($titulo) : null,
            'path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getClientMimeType(),
            'size' => $file->getSize(),
            'ordem' => $ordem,
            'section_id' => $sectionId,
            // Duração autoritativa (segundos) confirmada pelo staff. Se por
            // alguma via não vier, tenta lê-la do próprio ficheiro — NUNCA do
            // cliente do formando (LF-271 no-skip). Sem nenhuma das duas, o
            // vídeo fica por concluir até a Academia a preencher (falha fechada).
            'duration' => $resolvedDuration,
        ]);
    }

    /**
     * Sincroniza as secções submetidas com a base de dados (LF-271).
     *
     * Cada secção submetida traz uma `key` estável (do frontend) que os vídeos
     * usam para se lhe referirem antes de a secção ter id. Devolve o mapa
     * key => section_id (inclui as recém-criadas). Secções em falta na
     * submissão são apagadas — os seus vídeos ficam com section_id null
     * (nullOnDelete), não são perdidos.
     */
    private function syncSections(AcademyModule $module, array $sections): array
    {
        $sections = array_values($sections);
        $map = [];
        $keptIds = [];

        foreach ($sections as $index => $section) {
            $key = $section['key'] ?? null;
            if ($key === null) {
                continue;
            }
            $titulo = isset($section['titulo']) && trim($section['titulo']) !== '' ? trim($section['titulo']) : null;

            if (!empty($section['id'])) {
                $model = $module->sections()->where('id', $section['id'])->first();
                if ($model) {
                    $model->update(['titulo' => $titulo, 'ordem' => $index]);
                    $map[$key] = $model->id;
                    $keptIds[] = $model->id;
                    continue;
                }
            }

            $model = $module->sections()->create(['titulo' => $titulo, 'ordem' => $index]);
            $map[$key] = $model->id;
            $keptIds[] = $model->id;
        }

        // Remove secções que já não vêm na submissão.
        $module->sections()->whereNotIn('id', $keptIds ?: [0])->delete();

        return $map;
    }

    private function deleteVideoFile(AcademyModuleVideo $video): void
    {
        if (!$video->path) {
            return;
        }
        // LF-100090: os vídeos vivem agora no disco privado. Limpamos também o
        // `public` por precaução (ficheiros antigos ainda não migrados), para
        // não deixar cópias alcançáveis para trás ao apagar um vídeo.
        if (Storage::disk('private')->exists($video->path)) {
            Storage::disk('private')->delete($video->path);
        }
        if (Storage::disk('public')->exists($video->path)) {
            Storage::disk('public')->delete($video->path);
        }
    }

    /**
     * Stream a module video from the PRIVATE disk with HTTP Range support so the
     * browser player can seek (LF-100090).
     *
     * The route is auth + role gated, but role alone is not enough: a Trainee
     * only sees the modules of their own profile (the listing filters by `tipo`
     * from the trainee's cargo pretendido). Without a scope check here a trainee
     * could stream ANY module's video by incrementing the id — so for the Trainee
     * role we match the video's module `tipo` against the trainee's profile and
     * 403 on a mismatch. Management/trainer roles stay unrestricted (they see all
     * modules in the admin area).
     *
     * Symfony's BinaryFileResponse honours the Range header natively: with a
     * Range request it answers 206 Partial Content (Content-Range + the right
     * Content-Length) and always advertises `Accept-Ranges: bytes`, so seeking /
     * fast-forward works and the player never has to download the whole file up
     * front — module videos are large. (The public storage symlink served by
     * `artisan serve` does NOT honour Range; that is exactly why playback must go
     * through this route rather than a static /storage URL.)
     */
    public function streamVideo($id)
    {
        $video = AcademyModuleVideo::with('module')->findOrFail($id);

        $this->authorizeVideoScope($video);

        $disk = Storage::disk('private');
        if (!$video->path || !$disk->exists($video->path)) {
            abort(404, 'Vídeo não encontrado.');
        }

        // LF-100654: o tipo vem do CONTEÚDO do ficheiro, nunca do que o autor
        // declarou no upload. Só se serve inline um video/* da lista; qualquer
        // outra coisa (ex.: HTML com extensão .mp4) vai como descarga opaca.
        $detected = $disk->mimeType($video->path) ?: 'application/octet-stream';
        $inline = in_array($detected, self::STREAM_INLINE_MIMES, true);

        $response = response()->file($disk->path($video->path), [
            'Content-Type' => $inline ? $detected : 'application/octet-stream',
            'Accept-Ranges' => 'bytes',
            'X-Content-Type-Options' => 'nosniff',
        ]);

        // Content-Disposition via a API do Symfony: gera o filename* (RFC 5987)
        // correto para nomes com acentos (PT) + um fallback ASCII, em vez de um
        // cabeçalho montado à mão.
        $response->setContentDisposition(
            $inline
                ? \Symfony\Component\HttpFoundation\ResponseHeaderBag::DISPOSITION_INLINE
                : \Symfony\Component\HttpFoundation\ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $video->original_name ?: basename($video->path)
        );

        return $response;
    }

    /**
     * Um Trainee só pode transmitir vídeos de módulos do seu perfil (mesmo
     * critério de `tipo` da listagem "Os Meus Módulos"). Papéis de gestão/formador
     * ficam sem restrição. Sem perfil reconhecido, aplica-se o mesmo fallback da
     * listagem (vê tudo) para o formando nunca ficar sem conteúdo.
     */
    private function authorizeVideoScope(AcademyModuleVideo $video): void
    {
        $user = Auth::user();
        if (!$user) {
            abort(403, 'Não tem permissão para ver este vídeo.');
        }

        // Quem vê qualquer módulo: os papéis do `role:` da própria rota, menos o
        // Formando (uma lista só; ver routes/academy.php).
        if ($user->hasAnyRole(self::unrestrictedVideoRoles())) {
            return;
        }

        if ($user->hasRole('Trainee')) {
            $trainee = \App\Models\AcademyTrainee::where('user_id', $user->id)->with('candidate')->first();

            // A listagem "Os Meus Módulos" redireciona quem não tem registo de
            // formando; sem este espelho, o stream deixava esse mesmo utilizador
            // ver QUALQUER vídeo por id.
            if (!$trainee) {
                abort(403, 'Sem registo de formando.');
            }

            // A listagem só mostra módulos ativos; um vídeo de um módulo arquivado
            // não deve continuar alcançável por id depois do arquivo.
            if ($video->module && !$video->module->is_active) {
                abort(403, 'Este módulo já não está disponível.');
            }

            $tipo = AcademyModule::tipoForCargo($trainee->candidate?->cargo_pretendido);

            if ($tipo && $video->module && $video->module->tipo !== $tipo) {
                abort(403, 'Este módulo não pertence ao teu perfil de formação.');
            }

            return;
        }

        // LF-100190 — recusa por omissão: cada ramo que autoriza faz `return` e
        // a função acaba aqui. Antes, sem sessão passava e qualquer cargo que
        // não fosse Formando passava; só o `role:` da rota o impedia.
        abort(403, 'Não tem permissão para ver este vídeo.');
    }

    /**
     * LF-100190 — os papéis que veem os vídeos de qualquer módulo, lidos da
     * declaração `role:` da rota academy.modules.videos.stream, sem o Trainee.
     * Com mais do que um `role:` a rota exige TODOS (RoleMiddleware), por isso
     * aqui é a interseção, nunca a união.
     *
     * @return list<string>
     */
    public static function unrestrictedVideoRoles(): array
    {
        try {
            $lists = \App\Support\RouteRoleGate::roleLists('academy.modules.videos.stream');
        } catch (\LogicException $e) {
            // A rota perdeu o `role:` (ou o nome): ninguém fica «sem
            // restrição» — o Formando continua no seu percurso e os outros
            // levam 403. Fica registado (GlitchTip) com o porquê, em vez de um
            // 500 sem explicação a cada vídeo.
            report(new \LogicException(
                'LF-100190: a rota academy.modules.videos.stream deixou de declarar `role:`; '
                .'os vídeos ficam recusados a todos os cargos exceto o percurso do Formando até a declaração voltar.',
                0,
                $e
            ));

            return [];
        }

        return array_values(array_diff(array_intersect(...$lists), ['Trainee']));
    }

    /**
     * Toggle module archive status (archive/unarchive)
     */
    public function toggleArchive($id)
    {
        $module = AcademyModule::findOrFail($id);

        // Toggle the is_active status (is_active = false means archived)
        $module->update([
            'is_active' => !$module->is_active,
        ]);

        $message = $module->is_active
            ? 'Módulo desarquivado com sucesso.'
            : 'Módulo arquivado com sucesso.';

        return redirect()->back()->with('success', $message);
    }
}

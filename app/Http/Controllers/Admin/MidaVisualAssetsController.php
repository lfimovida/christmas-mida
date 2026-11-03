<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\MidaAccess;
use App\Support\MidaGlb;
use App\Support\MidaVisualAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class MidaVisualAssetsController extends Controller
{
    private function manage(Request $request): void
    {
        abort_unless(config('services.mida.visual_assets_enabled'), 404);
        abort_unless($request->user()?->hasAnyRole(['CEO', 'SuperAdmin'])
            || $request->user()?->can('manage mida visual assets'), 403);
    }

    private function viewer(Request $request): void
    {
        // Desligada, a funcionalidade não existe (404), como em manage().
        abort_unless(config('services.mida.visual_assets_enabled'), 404);
        abort_unless(MidaAccess::forUser($request->user(), $request)
            && MidaAccess::avatarForUser($request->user(), $request), 403);
    }

    public function index(Request $request)
    {
        $this->manage($request);

        $active = DB::table('mida_visual_active')->where('id', 1)->first();
        $releases = DB::table('mida_visual_releases as releases')
            ->leftJoin('users', 'users.id', '=', 'releases.created_by')
            ->whereNull('releases.deleted_at')
            ->select('releases.*', 'users.name as creator_name')
            ->orderByDesc('releases.id')->paginate(25, ['*'], 'releases_page')->through(fn ($release) => [
                'id' => $release->id,
                'note' => $release->note,
                'created_at' => $release->created_at,
                'creator_name' => $release->creator_name ?? 'Sem utilizador registado',
                // O caminho interno no storage privado não vai para o browser.
                'bust' => Arr::except(MidaVisualAssets::asset($release, 'bust'), 'path'),
                'full' => Arr::except(MidaVisualAssets::asset($release, 'full'), 'path'),
                'combined' => MidaVisualAssets::combined($release),
                'warnings' => MidaVisualAssets::warnings($release),
                'environment' => ($environment = MidaVisualAssets::environment($release)) ? Arr::except($environment, 'path') : null,
                'scene' => MidaVisualAssets::sceneConfig($release),
            ]);
        $events = DB::table('mida_visual_activation_events as events')
            ->leftJoin('users', 'users.id', '=', 'events.actor_id')
            ->select('events.*', 'users.name as actor_name')
            ->orderByDesc('events.id')->paginate(25, ['*'], 'events_page');

        return Inertia::render('Admin/MidaVisualAssets', [
            'releases' => $releases->items(),
            'releasesPagination' => collect($releases->withQueryString()->toArray())->except('data', 'links')->all(),
            'activeReleaseId' => $active?->release_id,
            'revision' => $active?->revision ?? 0,
            'events' => $events->items(),
            'eventsPagination' => collect($events->withQueryString()->toArray())->except('data', 'links')->all(),
            'uploadTooLarge' => $request->filled('upload_error'),
        ]);
    }

    public function releaseOptions(Request $request)
    {
        $this->manage($request);

        $data = $request->validate(['q' => ['nullable', 'string', 'max:200'], 'selected' => ['nullable', 'string', 'max:100']]);
        $selected = collect(explode(',', $data['selected'] ?? ''))
            ->filter(fn ($id) => ctype_digit($id) && (int) $id > 0)
            ->map(fn ($id) => (int) $id)->unique()->take(4)->values();
        $query = trim($data['q'] ?? '');
        $base = DB::table('mida_visual_releases')->select('id', 'note', 'bust', 'full', 'environment')->whereNull('deleted_at');
        $rows = $selected->isEmpty() ? collect() : (clone $base)->whereIn('id', $selected)->orderByDesc('id')->get();
        $remaining = max(0, 25 - $rows->count());
        if ($remaining > 0) {
            $search = (clone $base)->when($selected->isNotEmpty(), fn ($q) => $q->whereNotIn('id', $selected))
                ->when($query !== '', fn ($q) => ctype_digit($query)
                    ? $q->where('id', (int) $query) : $q->where('note', 'like', "%{$query}%"))
                ->orderByDesc('id')->limit($remaining)->get();
            $rows = $rows->concat($search);
        }

        return response()->json(['options' => $rows->map(fn ($release) => [
            'id' => $release->id,
            'note' => Str::limit((string) $release->note, 120),
            'combined' => MidaVisualAssets::combined($release),
            'environment' => $release->environment
                ? ['original_name' => Str::limit(MidaVisualAssets::environment($release)['original_name'] ?? 'Ambiente 3D', 120)] : null,
        ])->values()]);
    }

    public function store(Request $request)
    {
        $this->manage($request);
        $data = $request->validate([
            'note' => ['required', 'string', 'max:2000'],
            'bust_glb' => ['nullable', 'file', 'max:32768'],
            'full_glb' => ['nullable', 'file', 'max:32768'],
            'bust_source_release_id' => ['nullable', 'integer', 'exists:mida_visual_releases,id'],
            'full_source_release_id' => ['nullable', 'integer', 'exists:mida_visual_releases,id'],
            // Um só GLB com a personagem inteira (busto e corpo inteiro saem dele).
            'model_glb' => ['nullable', 'file', 'max:32768'],
            'model_source_release_id' => ['nullable', 'integer', 'exists:mida_visual_releases,id'],
            'environment_mode' => ['nullable', 'in:default,upload,reuse'],
            'environment_glb' => ['nullable', 'file', 'max:65536'],
            'environment_source_release_id' => ['nullable', 'integer', 'exists:mida_visual_releases,id'],
            'scene_mode' => ['nullable', 'in:default,new,reuse'],
            'scene_source_release_id' => ['nullable', 'integer', 'exists:mida_visual_releases,id'],
            'scene' => ['exclude_unless:scene_mode,new', 'required', 'array:camera_distance,camera_x,camera_target_y,light_intensity,model_scale,avatar_x,avatar_y,avatar_z,avatar_rotation_y,environment_x,environment_y,environment_z,environment_rotation_y,environment_scale'],
            'scene.camera_distance' => ['required_if:scene_mode,new', 'numeric', 'between:2,12'],
            'scene.camera_x' => ['required_if:scene_mode,new', 'numeric', 'between:-5,5'],
            'scene.camera_target_y' => ['required_if:scene_mode,new', 'numeric', 'between:0,3'],
            'scene.light_intensity' => ['required_if:scene_mode,new', 'numeric', 'between:0.2,2'],
            'scene.model_scale' => ['required_if:scene_mode,new', 'numeric', 'between:0.5,2'],
            'scene.avatar_x' => ['required_if:scene_mode,new', 'numeric', 'between:-5,5'],
            'scene.avatar_y' => ['required_if:scene_mode,new', 'numeric', 'between:-1,1'],
            'scene.avatar_z' => ['required_if:scene_mode,new', 'numeric', 'between:-5,5'],
            'scene.avatar_rotation_y' => ['required_if:scene_mode,new', 'numeric', 'between:-180,180'],
            'scene.environment_x' => ['required_if:scene_mode,new', 'numeric', 'between:-20,20'],
            'scene.environment_y' => ['required_if:scene_mode,new', 'numeric', 'between:-20,20'],
            'scene.environment_z' => ['required_if:scene_mode,new', 'numeric', 'between:-20,20'],
            'scene.environment_rotation_y' => ['required_if:scene_mode,new', 'numeric', 'between:-180,180'],
            'scene.environment_scale' => ['required_if:scene_mode,new', 'numeric', 'between:0.1,10'],
        ], [
            'bust_glb.uploaded' => 'O GLB excedeu o limite de upload do servidor ou não foi carregado. Reduza o tamanho e tente novamente.',
            'full_glb.uploaded' => 'O GLB excedeu o limite de upload do servidor ou não foi carregado. Reduza o tamanho e tente novamente.',
            'model_glb.uploaded' => 'O GLB excedeu o limite de upload do servidor ou não foi carregado. Reduza o tamanho e tente novamente.',
            'bust_glb.max' => 'O GLB pode ter até 32 MB.',
            'full_glb.max' => 'O GLB pode ter até 32 MB.',
            'model_glb.max' => 'O GLB pode ter até 32 MB.',
            'environment_glb.uploaded' => 'O GLB do ambiente excedeu o limite de upload do servidor ou não foi carregado. Reduza o tamanho e tente novamente.',
        ]);
        $data['environment_mode'] ??= 'default';
        $data['scene_mode'] ??= 'default';

        $assets = [];
        $modelFile = $request->file('model_glb');
        $modelSource = $data['model_source_release_id'] ?? null;
        if ($modelFile || $modelSource) {
            // Um modelo único: o mesmo GLB serve o busto (a câmara enquadra a
            // cabeça) e o corpo inteiro. Não se mistura com os dois slots.
            if ($modelFile && $modelSource) {
                throw ValidationException::withMessages(['model_glb' => 'Escolha exatamente um upload ou uma release de origem.']);
            }
            foreach (['bust', 'full'] as $slot) {
                if ($request->hasFile("{$slot}_glb") || ! empty($data["{$slot}_source_release_id"])) {
                    throw ValidationException::withMessages(['model_glb' => 'Com um modelo único, deixe vazios o busto e o corpo inteiro.']);
                }
            }
            if ($modelFile) {
                if (strtolower($modelFile->getClientOriginalExtension()) !== 'glb') {
                    throw ValidationException::withMessages(['model_glb' => 'É necessário um ficheiro .glb.']);
                }
                try {
                    // A static model is accepted; what it lacks travels with the asset.
                    $warnings = MidaGlb::validate($modelFile->getRealPath(), 'model');
                } catch (\InvalidArgumentException $e) {
                    throw ValidationException::withMessages(['model_glb' => $e->getMessage()]);
                }
                $model = [
                    'original_name' => $modelFile->getClientOriginalName(),
                    'mime' => $modelFile->getMimeType(),
                    'size' => $modelFile->getSize(),
                    'hash' => hash_file('sha256', $modelFile->getRealPath()),
                    'combined' => true,
                    'warnings' => $warnings,
                ];
            } else {
                $release = DB::table('mida_visual_releases')->whereNull('deleted_at')->find($modelSource);
                if (! $release || ! MidaVisualAssets::combined($release)) {
                    throw ValidationException::withMessages(['model_source_release_id' => 'Essa release não tem um modelo único disponível.']);
                }
                $model = MidaVisualAssets::asset($release, 'bust');
                if (! MidaVisualAssets::assetPresent($model)) {
                    throw ValidationException::withMessages(['model_source_release_id' => 'O ficheiro da release de origem está indisponível ou foi alterado.']);
                }
                $model['source_release_id'] = $modelSource;
            }
            $assets = ['bust' => $model, 'full' => $model];
        }
        foreach ($modelFile || $modelSource ? [] : ['bust', 'full'] as $slot) {
            $file = $request->file("{$slot}_glb");
            $source = $data["{$slot}_source_release_id"] ?? null;
            if ((bool) $file === (bool) $source) {
                throw ValidationException::withMessages(["{$slot}_glb" => 'Escolha exatamente um upload ou uma release de origem.']);
            }
            if ($file) {
                if (strtolower($file->getClientOriginalExtension()) !== 'glb') {
                    throw ValidationException::withMessages(["{$slot}_glb" => 'É necessário um ficheiro .glb.']);
                }
                try {
                    $warnings = MidaGlb::validate($file->getRealPath(), $slot);
                } catch (\InvalidArgumentException $e) {
                    throw ValidationException::withMessages(["{$slot}_glb" => $e->getMessage()]);
                }
                $assets[$slot] = [
                    'original_name' => $file->getClientOriginalName(),
                    'mime' => $file->getMimeType(),
                    'size' => $file->getSize(),
                    'hash' => hash_file('sha256', $file->getRealPath()),
                    'warnings' => $warnings,
                ];
            } else {
                $release = DB::table('mida_visual_releases')->whereNull('deleted_at')->find($source);
                if (! $release) {
                    throw ValidationException::withMessages(["{$slot}_source_release_id" => 'A release de origem já não está disponível.']);
                }
                // A single-model release's file is the whole body with its origin at
                // her feet: as a plain bust it would lose the head offset and frame
                // her legs (review of #852). Reuse it as a single model instead.
                if ($slot === 'bust' && MidaVisualAssets::combined($release)) {
                    throw ValidationException::withMessages(['bust_source_release_id' => 'Essa release tem um modelo único: use-a como modelo único, não como busto.']);
                }
                // Its body slot can still be reused as a plain body: the release
                // being built is not single-model.
                $assets[$slot] = Arr::except(MidaVisualAssets::asset($release, $slot), 'combined');
                if (! MidaVisualAssets::assetPresent($assets[$slot])) {
                    throw ValidationException::withMessages(["{$slot}_source_release_id" => 'O ficheiro da release de origem está indisponível ou foi alterado.']);
                }
                $assets[$slot]['source_release_id'] = $source;
            }
        }

        $environment = null;
        $environmentFile = $request->file('environment_glb');
        $environmentSource = $data['environment_source_release_id'] ?? null;
        if ($data['environment_mode'] === 'upload') {
            if (! $environmentFile || $environmentSource) {
                throw ValidationException::withMessages(['environment_glb' => 'Escolha apenas um GLB para o ambiente.']);
            }
            if (strtolower($environmentFile->getClientOriginalExtension()) !== 'glb') {
                throw ValidationException::withMessages(['environment_glb' => 'É necessário um ficheiro .glb.']);
            }
            $mime = $environmentFile->getMimeType();
            if (! in_array($mime, ['model/gltf-binary', 'application/octet-stream'], true)) {
                throw ValidationException::withMessages(['environment_glb' => 'O tipo de ficheiro do ambiente 3D é inválido.']);
            }
            try {
                MidaGlb::validateEnvironment($environmentFile->getRealPath());
            } catch (\InvalidArgumentException $e) {
                throw ValidationException::withMessages(['environment_glb' => $e->getMessage()]);
            }
            $environment = [
                'original_name' => $environmentFile->getClientOriginalName(),
                'mime' => $mime,
                'size' => $environmentFile->getSize(),
                'hash' => hash_file('sha256', $environmentFile->getRealPath()),
            ];
        } elseif ($data['environment_mode'] === 'reuse') {
            if ($environmentFile || ! $environmentSource) {
                throw ValidationException::withMessages(['environment_source_release_id' => 'Escolha uma release de origem para o ambiente.']);
            }
            $source = DB::table('mida_visual_releases')->whereNull('deleted_at')->find($environmentSource);
            $environment = $source ? MidaVisualAssets::environment($source) : null;
            if (! $environment) {
                throw ValidationException::withMessages(['environment_source_release_id' => 'Esta release não tem um ambiente 3D disponível.']);
            }
            if (! MidaVisualAssets::assetPresent($environment)) {
                throw ValidationException::withMessages(['environment_source_release_id' => 'O GLB da release de origem está indisponível ou foi alterado.']);
            }
            $environment['source_release_id'] = $environmentSource;
        } elseif ($environmentFile || $environmentSource) {
            throw ValidationException::withMessages(['environment_mode' => 'Escolha um modo para o ambiente 3D.']);
        }

        $sceneSource = $data['scene_source_release_id'] ?? null;
        if ($data['scene_mode'] === 'new') {
            if ($sceneSource) {
                throw ValidationException::withMessages(['scene_source_release_id' => 'Escolha apenas uma configuração da cena.']);
            }
            $scene = array_map('floatval', $data['scene']);
        } elseif ($data['scene_mode'] === 'reuse') {
            if (! $sceneSource) {
                throw ValidationException::withMessages(['scene_source_release_id' => 'Escolha uma release de origem para a cena.']);
            }
            $source = DB::table('mida_visual_releases')->whereNull('deleted_at')->find($sceneSource);
            if (! $source) {
                throw ValidationException::withMessages(['scene_source_release_id' => 'A release de origem já não está disponível.']);
            }
            $scene = MidaVisualAssets::sceneConfig($source);
            $scene['source_release_id'] = $sceneSource;
        } else {
            if ($sceneSource) {
                throw ValidationException::withMessages(['scene_mode' => 'Escolha um modo para a cena.']);
            }
            $scene = MidaVisualAssets::SCENE_DEFAULTS;
        }

        $stored = [];
        try {
            if ($modelFile) {
                // Stored once; both slots point at the same private file.
                $path = $modelFile->store('mida-visual', 'private');
                if (! $path) {
                    throw new \RuntimeException('Não foi possível guardar o GLB no storage privado.');
                }
                $stored[] = $path;
                $assets['bust']['path'] = $assets['full']['path'] = $path;
            }
            foreach ($modelFile || $modelSource ? [] : ['bust', 'full'] as $slot) {
                if ($request->hasFile("{$slot}_glb")) {
                    $path = $request->file("{$slot}_glb")->store('mida-visual', 'private');
                    if (! $path) {
                        throw new \RuntimeException('Não foi possível guardar o GLB no storage privado.');
                    }
                    $stored[] = $path;
                    $assets[$slot]['path'] = $path;
                }
            }

            if ($environmentFile) {
                $path = $environmentFile->store('mida-visual', 'private');
                if (! $path) {
                    throw new \RuntimeException('Não foi possível guardar o ambiente 3D no storage privado.');
                }
                $stored[] = $path;
                $environment['path'] = $path;
            }

            $id = DB::table('mida_visual_releases')->insertGetId([
                'note' => $data['note'],
                'bust' => json_encode($assets['bust'], JSON_THROW_ON_ERROR),
                'full' => json_encode($assets['full'], JSON_THROW_ON_ERROR),
                'environment' => $environment ? json_encode($environment, JSON_THROW_ON_ERROR) : null,
                'scene_config' => json_encode($scene, JSON_THROW_ON_ERROR),
                'created_by' => $request->user()->id,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Storage::disk('private')->delete($stored);
            throw $e;
        }

        return redirect()->route('admin.mida-assets.preview', $id)->with('success', 'Release criada. Reveja o preview antes de ativar.');
    }

    public function preview(Request $request, int $release)
    {
        $this->manage($request);
        $record = DB::table('mida_visual_releases')->whereNull('deleted_at')->find($release);
        abort_unless($record, 404);

        return Inertia::render('Admin/MidaVisualAssetPreview', [
            'release' => [
                'id' => $record->id,
                'note' => $record->note,
                'created_at' => $record->created_at,
            ],
            'assetUrls' => MidaVisualAssets::urls($record, true),
            'activeReleaseId' => DB::table('mida_visual_active')->where('id', 1)->value('release_id'),
            'warnings' => MidaVisualAssets::warnings($record),
        ]);
    }

    public function activate(Request $request, int $release)
    {
        $this->manage($request);
        $data = $request->validate([
            'expected_revision' => ['required', 'integer', 'min:0'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($request, $release, $data) {
            $active = DB::table('mida_visual_active')->where('id', 1)->lockForUpdate()->first();
            if (! $active || (int) $active->revision !== (int) $data['expected_revision']) {
                throw ValidationException::withMessages(['expected_revision' => 'A release ativa mudou. Atualize a página antes de ativar.']);
            }
            if ((int) $active->release_id === $release) {
                throw ValidationException::withMessages(['expected_revision' => 'Esta release já está ativa.']);
            }
            $record = DB::table('mida_visual_releases')->whereNull('deleted_at')->find($release);
            abort_unless($record, 404);
            if (! MidaVisualAssets::filesPresent($record)) {
                throw ValidationException::withMessages(['expected_revision' => 'Falta um ficheiro desta release. A versão ativa não foi alterada.']);
            }
            DB::table('mida_visual_active')->where('id', 1)->update([
                'release_id' => $release,
                'revision' => $active->revision + 1,
                'updated_at' => now(),
            ]);
            DB::table('mida_visual_activation_events')->insert([
                'from_release_id' => $active->release_id,
                'to_release_id' => $release,
                'actor_id' => $request->user()->id,
                'reason' => $data['reason'] ?? null,
                'created_at' => now(),
            ]);
        });

        return redirect()->route('admin.mida-assets.index')->with('success', 'Release ativa atualizada.');
    }

    public function destroy(Request $request, int $release)
    {
        $this->manage($request);

        DB::transaction(function () use ($release) {
            $active = DB::table('mida_visual_active')->where('id', 1)->lockForUpdate()->first();
            abort_unless($active, 404);
            if ((int) $active->release_id === $release) {
                throw ValidationException::withMessages(['release' => 'A release ativa não pode ser eliminada.']);
            }

            $updated = DB::table('mida_visual_releases')->where('id', $release)->whereNull('deleted_at')
                ->update(['deleted_at' => now()]);
            abort_unless($updated, 404);
        });

        return redirect()->route('admin.mida-assets.index')->with('success', 'Release eliminada.');
    }

    public function previewFile(Request $request, int $release, string $slot, string $hash)
    {
        $this->manage($request);

        return $this->serve($release, $slot, $hash, true);
    }

    public function previewEnvironment(Request $request, int $release, string $hash)
    {
        $this->manage($request);

        return $this->serveEnvironment($release, $hash, true);
    }

    public function activeFile(Request $request, int $release, string $slot, string $hash)
    {
        $this->viewer($request);
        // A mounted widget can still request its previous immutable URL after an activation.
        // Formerly active files stay available to MIDA viewers; drafts never pass this check.
        abort_unless(DB::table('mida_visual_activation_events')->where('to_release_id', $release)->exists(), 404);

        return $this->serve($release, $slot, $hash, false);
    }

    public function activeEnvironment(Request $request, int $release, string $hash)
    {
        $this->viewer($request);
        abort_unless(DB::table('mida_visual_activation_events')->where('to_release_id', $release)->exists(), 404);

        return $this->serveEnvironment($release, $hash, false);
    }

    public function current(Request $request)
    {
        $this->viewer($request);

        return response()->json(MidaVisualAssets::activeUrls())->header('Cache-Control', 'private, no-store');
    }

    private function serve(int $release, string $slot, string $hash, bool $preview)
    {
        abort_unless(in_array($slot, ['bust', 'full'], true), 404);
        $record = DB::table('mida_visual_releases')
            ->when($preview, fn ($query) => $query->whereNull('deleted_at'))
            ->find($release);
        abort_unless($record, 404);
        $asset = MidaVisualAssets::asset($record, $slot);
        abort_unless(hash_equals($asset['hash'], $hash), 404);
        abort_unless(MidaVisualAssets::assetPresent($asset, false), 404);

        return Storage::disk('private')->response($asset['path'], "mida-{$slot}.glb", [
            'Content-Type' => 'model/gltf-binary',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => $preview ? 'private, no-store' : 'private, max-age=31536000, immutable',
        ]);
    }

    private function serveEnvironment(int $release, string $hash, bool $preview)
    {
        $record = DB::table('mida_visual_releases')
            ->when($preview, fn ($query) => $query->whereNull('deleted_at'))
            ->find($release);
        abort_unless($record, 404);
        $asset = MidaVisualAssets::environment($record);
        abort_unless($asset && hash_equals($asset['hash'], $hash) && MidaVisualAssets::assetPresent($asset, false), 404);

        return Storage::disk('private')->response($asset['path'], 'mida-environment.glb', [
            'Content-Type' => 'model/gltf-binary',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => $preview ? 'private, no-store' : 'private, max-age=31536000, immutable',
        ]);
    }
}

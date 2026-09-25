<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\MidaAccess;
use App\Support\MidaGlb;
use App\Support\MidaVisualAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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
        abort_unless(config('services.mida.visual_assets_enabled')
            && MidaAccess::forUser($request->user(), $request)
            && MidaAccess::avatarForUser($request->user(), $request), 403);
    }

    public function index(Request $request)
    {
        $this->manage($request);

        $active = DB::table('mida_visual_active')->where('id', 1)->first();
        // ponytail: keep the full DEV history visible; paginate if release counts make this page slow.
        $releases = DB::table('mida_visual_releases as releases')
            ->leftJoin('users', 'users.id', '=', 'releases.created_by')
            ->whereNull('releases.deleted_at')
            ->select('releases.*', 'users.name as creator_name')
            ->orderByDesc('releases.id')->get()
            ->map(fn ($release) => [
                'id' => $release->id,
                'note' => $release->note,
                'created_at' => $release->created_at,
                'creator_name' => $release->creator_name ?? 'Utilizador removido',
                'bust' => MidaVisualAssets::asset($release, 'bust'),
                'full' => MidaVisualAssets::asset($release, 'full'),
            ]);
        $events = DB::table('mida_visual_activation_events as events')
            ->leftJoin('users', 'users.id', '=', 'events.actor_id')
            ->select('events.*', 'users.name as actor_name')
            ->orderByDesc('events.id')->get();

        return Inertia::render('Admin/MidaVisualAssets', [
            'releases' => $releases,
            'activeReleaseId' => $active?->release_id,
            'revision' => $active?->revision ?? 0,
            'events' => $events,
            'uploadTooLarge' => $request->filled('upload_error'),
        ]);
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
        ], [
            'bust_glb.uploaded' => 'O GLB excedeu o limite de upload do servidor ou não foi carregado. Reduza o tamanho e tente novamente.',
            'full_glb.uploaded' => 'O GLB excedeu o limite de upload do servidor ou não foi carregado. Reduza o tamanho e tente novamente.',
        ]);

        $assets = [];
        foreach (['bust', 'full'] as $slot) {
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
                    MidaGlb::validate($file->getRealPath(), $slot);
                } catch (\InvalidArgumentException $e) {
                    throw ValidationException::withMessages(["{$slot}_glb" => $e->getMessage()]);
                }
                $assets[$slot] = [
                    'original_name' => $file->getClientOriginalName(),
                    'mime' => $file->getMimeType(),
                    'size' => $file->getSize(),
                    'hash' => hash_file('sha256', $file->getRealPath()),
                ];
            } else {
                $release = DB::table('mida_visual_releases')->whereNull('deleted_at')->find($source);
                if (! $release) {
                    throw ValidationException::withMessages(["{$slot}_source_release_id" => 'A release de origem já não está disponível.']);
                }
                $assets[$slot] = MidaVisualAssets::asset($release, $slot);
                if (! MidaVisualAssets::assetPresent($assets[$slot])) {
                    throw ValidationException::withMessages(["{$slot}_source_release_id" => 'O ficheiro da release de origem está indisponível ou foi alterado.']);
                }
                $assets[$slot]['source_release_id'] = $source;
            }
        }

        $stored = [];
        try {
            foreach (['bust', 'full'] as $slot) {
                if ($request->hasFile("{$slot}_glb")) {
                    $path = $request->file("{$slot}_glb")->store('mida-visual', 'private');
                    if (! $path) {
                        throw new \RuntimeException('Não foi possível guardar o GLB no storage privado.');
                    }
                    $stored[] = $path;
                    $assets[$slot]['path'] = $path;
                }
            }

            $id = DB::table('mida_visual_releases')->insertGetId([
                'note' => $data['note'],
                'bust' => json_encode($assets['bust'], JSON_THROW_ON_ERROR),
                'full' => json_encode($assets['full'], JSON_THROW_ON_ERROR),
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

    public function activeFile(Request $request, int $release, string $slot, string $hash)
    {
        $this->viewer($request);
        // A mounted widget can still request its previous immutable URL after an activation.
        // Formerly active files stay available to MIDA viewers; drafts never pass this check.
        abort_unless(DB::table('mida_visual_activation_events')->where('to_release_id', $release)->exists(), 404);

        return $this->serve($release, $slot, $hash, false);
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
        abort_unless(MidaVisualAssets::assetPresent($asset), 404);

        return Storage::disk('private')->response($asset['path'], "mida-{$slot}.glb", [
            'Content-Type' => 'model/gltf-binary',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => $preview ? 'private, no-store' : 'private, max-age=31536000, immutable',
        ]);
    }
}

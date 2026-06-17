<?php

namespace App\Http\Controllers;

use App\Models\AcademyModule;
use App\Models\AcademyModuleVideo;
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

        $modules = $query->with('videos')->orderBy('ordem')->get();

        return Inertia::render('Academy/Modules/Index', [
            'modules' => $modules,
            'isAcademyDirector' => $isAcademyDirector,
            'filters' => array_merge($request->only(['tipo']), ['estado' => $estado]),
        ]);
    }

    public function create()
    {
        return Inertia::render('Academy/Modules/Create');
    }

    // Accepted video uploads: 2GB max per file.
    private const VIDEO_MAX_KB = 2097152;
    private const VIDEO_MIMES = 'mimetypes:video/mp4,video/quicktime,video/x-msvideo,video/x-matroska,video/webm,video/mpeg,video/3gpp';

    public function store(Request $request)
    {
        $validated = $request->validate([
            'nome' => 'required|string|max:255',
            'tipo' => 'required|in:consultor,diretor_equipa,diretor_distrito',
            'descricao' => 'nullable|string',
            'ordem' => 'required|integer|min:0',
            'is_active' => 'boolean',
            'videos' => 'nullable|array',
            'videos.*.titulo' => 'nullable|string|max:255',
            'videos.*.file' => 'required|file|' . self::VIDEO_MIMES . '|max:' . self::VIDEO_MAX_KB,
        ], $this->videoValidationMessages());

        $module = AcademyModule::create($validated);

        foreach (array_values($request->input('videos', [])) as $index => $video) {
            $file = $request->file("videos.$index.file");
            if ($file) {
                $this->createVideo($module, $file, $video['titulo'] ?? null, $index);
            }
        }

        return redirect()->route('academy.modules.index')->with('success', 'Módulo criado com sucesso.');
    }

    public function edit($id)
    {
        $module = AcademyModule::with('videos')->findOrFail($id);

        return Inertia::render('Academy/Modules/Edit', [
            'module' => $module,
        ]);
    }

    public function update(Request $request, $id)
    {
        $module = AcademyModule::with('videos')->findOrFail($id);

        $validated = $request->validate([
            'nome' => 'required|string|max:255',
            'tipo' => 'required|in:consultor,diretor_equipa,diretor_distrito',
            'descricao' => 'nullable|string',
            'ordem' => 'required|integer|min:0',
            'is_active' => 'boolean',
            'videos' => 'nullable|array',
            'videos.*.id' => 'nullable|integer',
            'videos.*.titulo' => 'nullable|string|max:255',
            // A row keeps an existing file (has id) OR uploads a new one.
            'videos.*.file' => 'nullable|file|' . self::VIDEO_MIMES . '|max:' . self::VIDEO_MAX_KB,
        ], $this->videoValidationMessages());

        $module->update($validated);

        $videos = array_values($request->input('videos', []));

        // Delete videos that are no longer present in the submitted list.
        $keptIds = collect($videos)->pluck('id')->filter()->map(fn ($id) => (int) $id)->all();
        foreach ($module->videos as $existing) {
            if (!in_array($existing->id, $keptIds, true)) {
                $this->deleteVideoFile($existing);
                $existing->delete();
            }
        }

        // Apply the submitted order: update kept rows, store newly uploaded files.
        foreach ($videos as $index => $video) {
            $file = $request->file("videos.$index.file");

            if (!empty($video['id'])) {
                $module->videos()->where('id', $video['id'])->update([
                    'titulo' => isset($video['titulo']) ? trim($video['titulo']) : null,
                    'ordem' => $index,
                ]);
            } elseif ($file) {
                $this->createVideo($module, $file, $video['titulo'] ?? null, $index);
            }
        }

        return redirect()->route('academy.modules.index')->with('success', 'Módulo atualizado com sucesso.');
    }

    private function videoValidationMessages(): array
    {
        return [
            'videos.*.file.required' => 'É obrigatório selecionar um ficheiro de vídeo.',
            'videos.*.file.file' => 'O vídeo não foi carregado corretamente.',
            'videos.*.file.mimetypes' => 'O ficheiro tem de ser um vídeo (MP4, MOV, AVI, MKV, WEBM).',
            'videos.*.file.max' => 'Cada vídeo não pode exceder 2GB.',
        ];
    }

    private function createVideo(AcademyModule $module, $file, ?string $titulo, int $ordem): void
    {
        $path = $file->store('academy/module-videos', 'public');

        $module->videos()->create([
            'titulo' => $titulo !== null && trim($titulo) !== '' ? trim($titulo) : null,
            'path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getClientMimeType(),
            'size' => $file->getSize(),
            'ordem' => $ordem,
        ]);
    }

    private function deleteVideoFile(AcademyModuleVideo $video): void
    {
        if ($video->path && Storage::disk('public')->exists($video->path)) {
            Storage::disk('public')->delete($video->path);
        }
    }

    /**
     * Stream a module video with HTTP Range support so the player can seek.
     * (The public storage symlink served by `artisan serve` doesn't honour
     * Range requests, which breaks fast-forward/seeking in the browser.)
     */
    public function streamVideo($id)
    {
        $video = AcademyModuleVideo::findOrFail($id);

        if (!$video->path || !Storage::disk('public')->exists($video->path)) {
            abort(404, 'Vídeo não encontrado.');
        }

        return response()->file(Storage::disk('public')->path($video->path), [
            'Content-Type' => $video->mime_type ?: Storage::disk('public')->mimeType($video->path),
        ]);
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

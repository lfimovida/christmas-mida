<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MidaDataSourceAudit;
use App\Models\MidaDataSource;
use App\Services\Mida\MidaInternalDocumentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class MidaDataSourcesController extends Controller
{
    private function authorizeSuperAdmin(Request $request): void
    {
        abort_unless($request->user()?->hasRole('SuperAdmin'), 403);
    }

    public function index(Request $request)
    {
        $this->authorizeSuperAdmin($request);

        $sources = MidaDataSource::query()->orderBy('type')->orderBy('name')->get()
            ->map(fn (MidaDataSource $source) => $this->source($source))->values();

        return Inertia::render('Admin/Mida/Sources/Index', ['sources' => $sources, 'midaEnabled' => (bool) config('services.mida.enabled')]);
    }

    public function show(Request $request, MidaDataSource $source)
    {
        $this->authorizeSuperAdmin($request);
        $source->load('documents');

        return Inertia::render('Admin/Mida/Sources/Show', [
            'source' => $this->source($source),
            'midaEnabled' => (bool) config('services.mida.enabled'),
            'documents' => $source->documents->map(fn ($document) => [
                'id' => $document->id,
                'title' => $document->title,
                'filename' => $document->filename,
                'status' => $document->status,
                'checksum' => $document->checksum,
                'indexed_at' => $document->indexed_at,
                'last_attempt_at' => $document->last_attempt_at,
                'last_error' => $document->last_error,
                'chunk_count' => $document->chunk_count,
            ])->values(),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorizeSuperAdmin($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'type' => ['required', Rule::in(['internal_document'])],
            'enabled' => ['sometimes', 'boolean'],
            'provider' => ['prohibited'], 'url' => ['prohibited'], 'configuration' => ['prohibited'],
        ]);

        $source = MidaDataSource::create([
            'name' => $data['name'], 'description' => $data['description'] ?? null,
            'type' => 'internal_document', 'key' => str()->uuid()->toString(),
            'enabled' => $request->boolean('enabled', true), 'configuration' => [],
            'status' => 'never_run', 'created_by' => Auth::id(), 'updated_by' => Auth::id(),
        ]);
        $this->audit($source, 'created', ['type' => $source->type]);

        return redirect()->route('admin.mida.sources.show', $source)->with('success', 'Fonte criada.');
    }

    public function update(Request $request, MidaDataSource $source)
    {
        $this->authorizeSuperAdmin($request);
        $rules = ['enabled' => ['required', 'boolean']];
        if ($source->type === 'internal_document') {
            $rules['name'] = ['required', 'string', 'max:255'];
            $rules['description'] = ['nullable', 'string', 'max:2000'];
            foreach (['type', 'provider', 'url', 'configuration'] as $field) {
                $rules[$field] = ['prohibited'];
            }
        } else {
            foreach (['name', 'description', 'type', 'provider', 'url', 'configuration'] as $field) {
                $rules[$field] = ['prohibited'];
            }
        }
        $data = $request->validate($rules);
        $before = ['enabled' => (bool) $source->enabled, 'name' => $source->name, 'description' => $source->description];
        $source->fill($data + ['updated_by' => Auth::id()])->save();
        $this->audit($source, 'updated', ['before' => $before, 'after' => ['enabled' => (bool) $source->enabled, 'name' => $source->name, 'description' => $source->description]]);

        return back()->with('success', 'Fonte atualizada.');
    }

    public function storeDocument(Request $request, MidaDataSource $source, MidaInternalDocumentService $service)
    {
        $this->authorizeSuperAdmin($request);
        abort_unless($source->type === 'internal_document', 404);
        abort_unless($source->enabled, 422, 'Ative a fonte antes de carregar documentos.');
        $data = $request->validate(['title' => ['nullable', 'string', 'max:255'], 'document' => ['required', 'file', 'max:15360']]);
        $document = $service->upload($source, $data['document'], $data['title'] ?? null, (int) Auth::id());

        return back()->with($document?->status === 'failed' ? 'error' : 'success', $document?->status === 'failed'
            ? 'O documento foi carregado, mas não pôde ser processado.'
            : 'Documento processado.');
    }

    public function destroyDocument(Request $request, MidaDataSource $source, int $document, MidaInternalDocumentService $service)
    {
        $this->authorizeSuperAdmin($request);
        $record = $source->documents()->findOrFail($document);
        $service->remove($record, (int) Auth::id());

        return back()->with('success', 'Documento removido.');
    }

    public function downloadDocument(Request $request, MidaDataSource $source, int $document)
    {
        $this->authorizeSuperAdmin($request);
        $record = $source->documents()->findOrFail($document);
        abort_unless(Storage::disk('private')->exists($record->path), 404);

        return \App\Support\NoStore::apply(Storage::disk('private')->download($record->path, $record->filename, ['Content-Type' => 'application/pdf']));
    }

    private function source(MidaDataSource $source): array
    {
        return [
            'id' => $source->id, 'key' => $source->key, 'name' => $source->name,
            'description' => $source->description, 'type' => $source->type,
            'enabled' => (bool) $source->enabled, 'last_attempt_at' => $source->last_attempt_at,
            'last_success_at' => $source->last_success_at, 'status' => $source->status,
            'last_error' => $source->last_error,
        ];
    }

    private function audit(MidaDataSource $source, string $action, array $metadata = []): void
    {
        MidaDataSourceAudit::create(['source_id' => $source->id, 'action' => $action, 'actor_id' => Auth::id(), 'metadata' => $metadata]);
    }
}

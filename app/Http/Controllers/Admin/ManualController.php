<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ManualArticle;
use App\Models\ManualArticleTombstone;
use App\Models\ManualImage;
use App\Models\Role;
use App\Services\Mida\MidaManualService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;

class ManualController extends Controller
{
    /**
     * Fixed category set (PT display).
     */
    private const CATEGORIES = [
        'Seguros',
        'Crédito',
        'Imobiliário',
        'Academia',
        'Gestão',
        'Comercial',
        'Financeiro',
        'Marketing',
        'Administração',
        'Geral',
    ];

    /**
     * Roles shaped for the frontend (id + display_name).
     */
    private function rolesForForms()
    {
        return Role::orderBy('display_name')->orderBy('name')->get()->map(function ($role) {
            return [
                'id' => $role->id,
                'name' => $role->name,
                'display_name' => $role->display_name ?: $role->name,
            ];
        });
    }

    /**
     * Display a listing of manual articles (any status).
     */
    public function index()
    {
        $articles = ManualArticle::with('roles')
            ->orderBy('order')
            ->orderBy('title')
            ->get()
            ->map(function ($article) {
                return [
                    'id' => $article->id,
                    'title' => $article->title,
                    'slug' => $article->slug,
                    'category' => $article->category,
                    'status' => $article->status,
                    'is_general' => $article->is_general,
                    'include_in_mida' => $article->include_in_mida,
                    'order' => $article->order,
                    'roles' => $article->roles->map(function ($role) {
                        return [
                            'id' => $role->id,
                            'display_name' => $role->display_name ?: $role->name,
                        ];
                    })->values(),
                    'updated_at' => $article->updated_at?->format('Y-m-d H:i:s'),
                ];
            });

        return Inertia::render('Admin/Manual/Index', [
            'articles' => $articles,
            'categories' => self::CATEGORIES,
            'roles' => $this->rolesForForms(),
        ]);
    }

    /**
     * Show the form for creating a new article.
     */
    public function create()
    {
        return Inertia::render('Admin/Manual/Create', [
            'categories' => self::CATEGORIES,
            'roles' => $this->rolesForForms(),
        ]);
    }

    /**
     * Store a newly created article.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'slug' => 'nullable|string|max:255',
            'category' => 'required|in:' . implode(',', self::CATEGORIES),
            'feature_key' => 'nullable|string|max:255',
            'summary' => 'nullable|string',
            'body' => 'nullable|string',
            'is_general' => 'boolean',
            'include_in_mida' => 'boolean',
            'status' => 'required|in:draft,published',
            'order' => 'nullable|integer|min:0',
            'role_ids' => 'nullable|array',
            'role_ids.*' => 'exists:roles,id',
        ]);

        $article = ManualArticle::create([
            'title' => $validated['title'],
            'slug' => $this->uniqueSlug($validated['slug'] ?? null, $validated['title']),
            'category' => $validated['category'],
            'feature_key' => $validated['feature_key'] ?? null,
            'summary' => $validated['summary'] ?? null,
            'body' => $validated['body'] ?? null,
            'is_general' => $request->boolean('is_general'),
            'include_in_mida' => $request->boolean('include_in_mida'),
            'status' => $validated['status'],
            'order' => $validated['order'] ?? 0,
            'created_by' => Auth::id(),
            'updated_by' => Auth::id(),
            // LF-100437: a marca que os seeders do arranque respeitam.
            'admin_edited_at' => now(),
        ]);

        $article->roles()->sync($request->boolean('is_general') ? [] : ($validated['role_ids'] ?? []));

        $this->reindex($article);

        return redirect()->route('admin.manual.index')->with('success', 'Artigo criado com sucesso.');
    }

    /**
     * Show the form for editing an article.
     */
    public function edit($id)
    {
        $article = ManualArticle::with(['roles', 'images'])->findOrFail($id);

        return Inertia::render('Admin/Manual/Edit', [
            'article' => [
                'id' => $article->id,
                'title' => $article->title,
                'slug' => $article->slug,
                'category' => $article->category,
                'feature_key' => $article->feature_key,
                'summary' => $article->summary,
                'body' => $article->body,
                'is_general' => $article->is_general,
                'include_in_mida' => $article->include_in_mida,
                'status' => $article->status,
                'order' => $article->order,
                'role_ids' => $article->roles->pluck('id')->values(),
                'images' => $article->images->map(function ($image) {
                    return [
                        'id' => $image->id,
                        'image_path' => $image->image_path,
                        'alt' => $image->alt,
                        'caption' => $image->caption,
                        'order' => $image->order,
                    ];
                })->values(),
                'updated_at' => $article->updated_at?->format('Y-m-d H:i:s'),
            ],
            'categories' => self::CATEGORIES,
            'roles' => $this->rolesForForms(),
        ]);
    }

    /**
     * Update an article.
     */
    public function update(Request $request, $id)
    {
        $article = ManualArticle::findOrFail($id);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'slug' => 'nullable|string|max:255',
            'category' => 'required|in:' . implode(',', self::CATEGORIES),
            'feature_key' => 'nullable|string|max:255',
            'summary' => 'nullable|string',
            'body' => 'nullable|string',
            'is_general' => 'boolean',
            'include_in_mida' => 'boolean',
            'status' => 'required|in:draft,published',
            'order' => 'nullable|integer|min:0',
            'role_ids' => 'nullable|array',
            'role_ids.*' => 'exists:roles,id',
        ]);

        $article->update([
            'title' => $validated['title'],
            'slug' => $this->uniqueSlug($validated['slug'] ?? null, $validated['title'], $article->id),
            'category' => $validated['category'],
            'feature_key' => $validated['feature_key'] ?? null,
            'summary' => $validated['summary'] ?? null,
            'body' => $validated['body'] ?? null,
            'is_general' => $request->boolean('is_general'),
            'include_in_mida' => $request->boolean('include_in_mida'),
            'status' => $validated['status'],
            'order' => $validated['order'] ?? 0,
            'updated_by' => Auth::id(),
            // LF-100437: a marca que os seeders do arranque respeitam.
            'admin_edited_at' => now(),
        ]);

        $article->roles()->sync($request->boolean('is_general') ? [] : ($validated['role_ids'] ?? []));

        $this->reindex($article);

        return redirect()->route('admin.manual.index')->with('success', 'Artigo atualizado com sucesso.');
    }

    /**
     * Delete an article.
     */
    public function destroy($id)
    {
        $article = ManualArticle::with('images')->findOrFail($id);

        foreach ($article->images as $image) {
            Storage::disk('public')->delete(str_replace('/storage/', '', $image->image_path));
        }

        try {
            app(MidaManualService::class)->removeArticle($article->id);
        } catch (\Throwable $e) {
            report($e);
        }

        // LF-100441: um artigo da matriz apagado aqui não pode voltar no
        // próximo arranque (o ManualArticlesSeeder respeita a lápide).
        if ($article->seed_slug !== null) {
            ManualArticleTombstone::firstOrCreate(['seed_slug' => $article->seed_slug], ['deleted_by' => Auth::id()]);
        }

        $article->delete();

        return redirect()->route('admin.manual.index')->with('success', 'Artigo eliminado com sucesso.');
    }

    /**
     * Toggle the article status between draft and published.
     */
    public function toggleStatus($id)
    {
        $article = ManualArticle::findOrFail($id);
        $article->status = $article->status === 'published' ? 'draft' : 'published';
        $article->updated_by = Auth::id();
        $article->admin_edited_at = now(); // LF-100437
        $article->save();

        $this->reindex($article);

        $message = $article->status === 'published'
            ? 'Artigo publicado com sucesso.'
            : 'Artigo movido para rascunho.';

        return redirect()->back()->with('success', $message);
    }

    /**
     * Upload an image for the markdown editor and (optionally) persist it.
     */
    public function uploadImage(Request $request)
    {
        $validated = $request->validate([
            'article_id' => 'nullable|exists:manual_articles,id',
            'image' => 'required|image|mimes:jpg,jpeg,png,webp|max:16384',
            'alt' => 'nullable|string|max:255',
        ]);

        $articleId = $validated['article_id'] ?? null;
        $path = $request->file('image')->store('manual/' . ($articleId ?: 'tmp'), 'public');
        $url = Storage::url($path);

        $imageId = null;
        if ($articleId) {
            $article = ManualArticle::findOrFail($articleId);
            $maxOrder = $article->images()->max('order');
            $image = ManualImage::create([
                'article_id' => $article->id,
                'image_path' => $url,
                'alt' => $validated['alt'] ?? null,
                'order' => is_null($maxOrder) ? 0 : $maxOrder + 1,
            ]);
            $imageId = $image->id;
        }

        $altPlaceholder = $validated['alt'] ?? 'imagem';

        return response()->json([
            'url' => $url,
            'image_id' => $imageId,
            'markdown' => '![' . $altPlaceholder . '](' . $url . ')',
        ]);
    }

    /**
     * Generate a unique slug, auto-derived from the title when empty.
     */
    private function uniqueSlug(?string $slug, string $title, ?int $ignoreId = null): string
    {
        $base = Str::slug($slug ?: $title);
        if ($base === '') {
            $base = 'artigo';
        }

        $candidate = $base;
        $suffix = 2;

        while (
            ManualArticle::where('slug', $candidate)
                ->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))
                ->exists()
        ) {
            $candidate = $base . '-' . $suffix;
            $suffix++;
        }

        return $candidate;
    }

    /**
     * Re-index an article in Mida; never let indexing break a save.
     */
    private function reindex(ManualArticle $article): void
    {
        try {
            app(MidaManualService::class)->reindexArticle($article);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}

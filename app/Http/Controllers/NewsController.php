<?php

namespace App\Http\Controllers;

use App\Models\News;
use App\Models\NewsCategory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;

class NewsController extends Controller
{
    /**
     * API endpoint for header carousel - returns only published news
     */
    public function apiIndex()
    {
        if (Auth::user()?->hasRole('Trainee')) {
            abort(403);
        }

        $news = News::with(['category', 'author'])
            ->where('published', true)
            ->orderBy('published_at', 'desc')
            ->take(5)
            ->get()
            ->map(function ($item) {
                // Generate slug if missing
                if (empty($item->slug)) {
                    $slug = Str::slug($item->title);
                    $originalSlug = $slug;
                    $counter = 1;
                    while (News::where('slug', $slug)->where('id', '!=', $item->id)->exists()) {
                        $slug = $originalSlug . '-' . $counter;
                        $counter++;
                    }
                    $item->slug = $slug;
                    $item->save();
                }
                
                // Map category to category_id for backward compatibility with NewsCard
                $categoryId = $item->category_id ?? ($item->category ? $item->category->id % 3 + 1 : 1);
                
                // Ensure slug is included
                return [
                    'id' => $item->id,
                    'title' => $item->title,
                    'slug' => $item->slug,
                    'category_id' => $categoryId,
                    'likes' => $item->likes,
                    'views' => $item->views,
                    'time_elapsed' => $item->time_elapsed,
                    'published_at' => $item->published_at?->toISOString(),
                ];
            });

        return response()->json($news);
    }

    /**
     * Display a listing of all news for management
     */
    public function index()
    {
        $news = News::with(['category', 'author'])
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($item) {
                return [
                    'id' => $item->id,
                    'title' => $item->title,
                    'excerpt' => $item->excerpt,
                    'published' => $item->published,
                    'is_public' => $item->is_public,
                    'published_at' => $item->published_at?->format('Y-m-d H:i:s'),
                    'created_at' => $item->created_at->format('Y-m-d H:i:s'),
                    'author' => $item->author ? $item->author->name : null,
                    'category' => $item->category ? $item->category->name : null,
                    'slug' => $item->slug,
                ];
            });

        return Inertia::render('News/Index', [
            'news' => $news,
        ]);
    }

    /**
     * Show the form for creating a new news item
     */
    public function create()
    {
        $categories = NewsCategory::orderBy('name')->get();

        return Inertia::render('News/Create', [
            'categories' => $categories,
        ]);
    }

    /**
     * Store a newly created news item
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required|string',
            'excerpt' => 'nullable|string|max:500',
            'category_id' => 'nullable|exists:news_categories,id',
            'image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:16384',
            'published' => 'boolean',
            'is_public' => 'boolean',
        ]);

        $slug = Str::slug($validated['title']);
        // Ensure unique slug
        $originalSlug = $slug;
        $counter = 1;
        while (News::where('slug', $slug)->exists()) {
            $slug = $originalSlug . '-' . $counter;
            $counter++;
        }

        $newsData = [
            'title' => $validated['title'],
            'content' => $validated['content'],
            'excerpt' => $validated['excerpt'] ?? null,
            'category_id' => $validated['category_id'] ?? null,
            'slug' => $slug,
            'author_id' => Auth::id(),
            'published' => $validated['published'] ?? false,
            'is_public' => $validated['is_public'] ?? false,
        ];

        if ($request->hasFile('image')) {
            $path = $request->file('image')->store('news', 'public');
            $newsData['image_url'] = Storage::url($path);
        }

        if ($newsData['published']) {
            $newsData['published_at'] = now();
        }

        News::create($newsData);

        return redirect()->route('news.index')->with('success', 'Notícia criada com sucesso.');
    }

    /**
     * Display the specified news item (public detail page)
     */
    public function show($slug)
    {
        $news = News::with(['category', 'author'])
            ->where('slug', $slug)
            ->firstOrFail();

        // Check if user can view (published or is author/admin)
        $user = Auth::user();

        if ($user?->hasRole('Trainee')) {
            abort(403);
        }

        $canView = $news->published ||
                   ($user && ($user->id === $news->author_id || $user->hasAnyRole(['CEO', 'SuperAdmin', 'OperationsDirector', 'MarketingDirector'])));

        if (!$canView) {
            abort(404);
        }

        // Increment views
        $news->increment('views');

        return Inertia::render('News/Show', [
            'news' => [
                'id' => $news->id,
                'title' => $news->title,
                'content' => $news->content,
                'excerpt' => $news->excerpt,
                'image_url' => $news->image_url,
                'published_at' => $news->published_at?->format('d/m/Y H:i'),
                'created_at' => $news->created_at->format('d/m/Y H:i'),
                'author' => $news->author ? $news->author->name : null,
                'category' => $news->category ? $news->category->name : null,
                'time_elapsed' => $news->time_elapsed,
                'likes' => $news->likes,
                'views' => $news->views,
            ],
        ]);
    }

    /**
     * Show the form for editing the specified news item
     */
    public function edit($id)
    {
        $news = News::findOrFail($id);
        $categories = NewsCategory::orderBy('name')->get();

        return Inertia::render('News/Edit', [
            'news' => [
                'id' => $news->id,
                'title' => $news->title ?? '',
                'content' => $news->content ?? '',
                'excerpt' => $news->excerpt ?? '',
                'category_id' => $news->category_id,
                'image_url' => $news->image_url,
                'published' => $news->published ?? false,
                'is_public' => $news->is_public ?? false,
            ],
            'categories' => $categories,
        ]);
    }

    /**
     * Update the specified news item
     */
    public function update(Request $request, $id)
    {
        $news = News::findOrFail($id);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required|string',
            'excerpt' => 'nullable|string|max:500',
            'category_id' => 'nullable|exists:news_categories,id',
            'image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:16384',
            'published' => 'boolean',
            'is_public' => 'boolean',
        ]);

        // Generate or update slug if missing or title changed
        if (empty($news->slug) || $news->title !== $validated['title']) {
            $slug = Str::slug($validated['title']);
            $originalSlug = $slug;
            $counter = 1;
            while (News::where('slug', $slug)->where('id', '!=', $id)->exists()) {
                $slug = $originalSlug . '-' . $counter;
                $counter++;
            }
            $news->slug = $slug;
        }

        $news->title = $validated['title'];
        $news->content = $validated['content'];
        $news->excerpt = $validated['excerpt'] ?? null;
        $news->category_id = $validated['category_id'] ?? null;
        $news->published = $validated['published'] ?? false;
        $news->is_public = $validated['is_public'] ?? false;

        if ($request->hasFile('image')) {
            // Delete old image if exists
            if ($news->image_url) {
                $oldPath = str_replace('/storage/', '', $news->image_url);
                Storage::disk('public')->delete($oldPath);
            }
            $path = $request->file('image')->store('news', 'public');
            $news->image_url = Storage::url($path);
        }

        // Set published_at if being published for the first time
        if ($news->published && !$news->published_at) {
            $news->published_at = now();
        }

        $news->save();

        return redirect()->route('news.index')->with('success', 'Notícia atualizada com sucesso.');
    }

    /**
     * Remove the specified news item
     */
    public function destroy($id)
    {
        $news = News::findOrFail($id);

        // Delete image if exists
        if ($news->image_url) {
            $oldPath = str_replace('/storage/', '', $news->image_url);
            Storage::disk('public')->delete($oldPath);
        }

        $news->delete();

        return redirect()->route('news.index')->with('success', 'Notícia eliminada com sucesso.');
    }

    /**
     * Toggle publish status
     */
    public function togglePublish($id)
    {
        $news = News::findOrFail($id);
        $news->published = !$news->published;
        
        if ($news->published && !$news->published_at) {
            $news->published_at = now();
        }
        
        $news->save();

        return redirect()->back()->with('success', 'Estado de publicação atualizado.');
    }
}

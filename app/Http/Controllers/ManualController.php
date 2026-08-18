<?php

namespace App\Http\Controllers;

use App\Models\ManualArticle;
use Illuminate\Http\Request;
use Inertia\Inertia;

class ManualController extends Controller
{
    /**
     * Roles that unlock the "ver tudo" toggle (see every published article).
     */
    private const PRIVILEGED = [
        'CEO',
        'SuperAdmin',
        'FinancialDirector',
        'OperationsDirector',
        'MarketingDirector',
        'AcademyDirector',
        'Trainer',
    ];

    /**
     * Roles that can manage (create/edit) the manual.
     */
    private const MANAGERS = [
        'CEO',
        'SuperAdmin',
        'OperationsDirector',
        'MarketingDirector',
    ];

    public function index(Request $request)
    {
        $user = $request->user();
        $userRoleNames = $user->roles->pluck('name')->all();

        $isPrivileged = (bool) array_intersect($userRoleNames, self::PRIVILEGED);
        $seeAll = $request->boolean('all') && $isPrivileged;

        $articles = ManualArticle::published()
            ->with('roles')
            ->orderBy('category')
            ->orderBy('order')
            ->get();

        if (! $seeAll) {
            $articles = $articles->filter(function (ManualArticle $article) use ($userRoleNames) {
                if ($article->is_general) {
                    return true;
                }

                return (bool) array_intersect(
                    $article->roles->pluck('name')->all(),
                    $userRoleNames
                );
            })->values();
        }

        return Inertia::render('Manual/Index', [
            'articles' => $articles->map(fn (ManualArticle $article) => [
                'id' => $article->id,
                'slug' => $article->slug,
                'title' => $article->title,
                'category' => $article->category,
                'summary' => $article->summary,
                'is_general' => $article->is_general,
                'roles' => $article->roles->pluck('display_name')->all(),
            ])->all(),
            'canSeeAll' => $isPrivileged,
            'seeAll' => $seeAll,
            'canManage' => $user->hasAnyRole(self::MANAGERS),
        ]);
    }

    public function show(Request $request, string $slug)
    {
        $user = $request->user();
        $userRoleNames = $user->roles->pluck('name')->all();
        $isPrivileged = (bool) array_intersect($userRoleNames, self::PRIVILEGED);

        $article = ManualArticle::published()
            ->with(['roles', 'images'])
            ->where('slug', $slug)
            ->firstOrFail();

        $isVisible = $article->is_general
            || $isPrivileged
            || (bool) array_intersect($article->roles->pluck('name')->all(), $userRoleNames);

        abort_unless($isVisible, 404);

        // Best-effort prev/next within the same visible + category ordering.
        $siblings = ManualArticle::published()
            ->with('roles')
            ->where('category', $article->category)
            ->orderBy('order')
            ->get()
            ->filter(function (ManualArticle $sibling) use ($isPrivileged, $userRoleNames) {
                if ($isPrivileged || $sibling->is_general) {
                    return true;
                }

                return (bool) array_intersect($sibling->roles->pluck('name')->all(), $userRoleNames);
            })
            ->values();

        $currentIndex = $siblings->search(fn (ManualArticle $sibling) => $sibling->id === $article->id);

        $prev = null;
        $next = null;
        if ($currentIndex !== false) {
            $prevArticle = $currentIndex > 0 ? $siblings[$currentIndex - 1] : null;
            $nextArticle = $currentIndex < $siblings->count() - 1 ? $siblings[$currentIndex + 1] : null;

            $prev = $prevArticle ? ['slug' => $prevArticle->slug, 'title' => $prevArticle->title] : null;
            $next = $nextArticle ? ['slug' => $nextArticle->slug, 'title' => $nextArticle->title] : null;
        }

        return Inertia::render('Manual/Show', [
            'article' => [
                'id' => $article->id,
                'slug' => $article->slug,
                'title' => $article->title,
                'category' => $article->category,
                'summary' => $article->summary,
                'body' => $article->body,
                'is_general' => $article->is_general,
                'roles' => $article->roles->pluck('display_name')->all(),
                'images' => $article->images->map(fn ($image) => [
                    'image_path' => $image->image_path,
                    'alt' => $image->alt,
                    'caption' => $image->caption,
                ])->all(),
            ],
            'prev' => $prev,
            'next' => $next,
            'canManage' => $user->hasAnyRole(self::MANAGERS),
        ]);
    }
}

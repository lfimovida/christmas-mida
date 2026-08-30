<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): string|null
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        
        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user ? [
                    // Spread the existing user data
                    ...$user->toArray(),
                    // Modify only the roles and permissions
                    'roles' => $user->roles->pluck('name')->toArray(),
                    'permissions' => $user->getAllPermissions()->pluck('name')->toArray(),
                ] : null,
            ],
            'unreadNotificationsCount' => $user ? $user->unreadNotifications->count() : 0,
            // Mida AI agent: only expose the widget when configured + logged in.
            'midaEnabled' => $user ? (bool) config('services.mida.enabled') : false,
            'flash' => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
                // "The action went through, but not everything it normally
                // implies did" — e.g. a devolução that was recorded while the
                // client's email failed validation. Without this channel such a
                // case had to choose between lying (success) or reporting a
                // failure that did not happen (error).
                'warning' => $request->session()->get('warning'),
                // Which banks a partial send reached and which it did not, so
                // the box can untick the ones that already have the documents
                // instead of letting a retry send to them twice.
                'bankSendPartial' => $request->session()->get('bankSendPartial'),
            ],
            // True only for users who can have an active personal post-training
            // form (Consultant / TeamDirector / JuniorDistrictDirector) AND are
            // still inside the 30-day window after their training_end_date.
            // Trainees never have an active form so they are excluded entirely.
            'postTrainingFollowupVisible' => $user
                && $user->hasAnyRole(['Consultant', 'TeamDirector', 'JuniorDistrictDirector'])
                && $user->withinPostTrainingWindow(),
            // The user's most-used features (90 days, frozen per day), for the
            // dynamic "Navegar por objetivo" cards. Only computed on dashboard
            // routes — the only pages that render them — so the rest of the
            // platform pays nothing. Cached until midnight per user.
            'objectiveShortcuts' => $user && $request->routeIs('dashboard*')
                ? app(\App\Services\FeatureUsage\ShortcutService::class)->topKeys($user)
                : null,
        ];
    }
}

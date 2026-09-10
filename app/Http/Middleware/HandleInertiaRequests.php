<?php

namespace App\Http\Middleware;

use App\Support\MidaAccess;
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

        // Mida: configured (MIDA_ENABLED) AND allowed for this user by the
        // «Quem vê a Mida» setting in Definições Gerais — or ?mode=god, the
        // escape hatch kept for testing on production. Exactly the answer the
        // web-api/mida/* routes give, so the UI and the API can never diverge.
        $midaEnabled = MidaAccess::forUser($user, $request);
        // On top of seeing her: the 3D avatar and the voice are per-role
        // capabilities from the environment (MIDA_AVATAR_ROLES / MIDA_VOICE_ROLES).
        // Both are false whenever $midaEnabled is — a capability never opens the door.
        $midaAvatar = $midaEnabled && MidaAccess::avatarForUser($user, $request);
        $midaVoice = $midaEnabled && MidaAccess::voiceForUser($user, $request);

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
            // Mida AI agent — see $midaEnabled above.
            'midaEnabled' => $midaEnabled,
            // This user's role gets the 3D avatar (otherwise the widget shows the static portrait
            // and never fetches the three.js chunk).
            'midaAvatar' => $midaAvatar,
            // This user's role gets the voice: microphone + read-aloud controls.
            'midaVoice' => $midaVoice,
            // Azure Speech tier available (key configured) → the voice, where the role has one,
            // uses the neural pt-PT voice + lip-sync instead of the browser APIs.
            'midaSpeech' => $midaVoice && (bool) config('services.mida.speech.key'),
            'flash' => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
                // LF-264 (H-A) — "guardado, MAS": a operação correu bem e ao
                // mesmo tempo houve uma consequência que quem gravou tem de
                // ver (ex.: alterar a tabela de IMT remove a confirmação da
                // L&F). Nem 'success' nem 'error' dizem isso.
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
            // LF-1131 — o cartão "Leads do Simulador" aparece a quem o servidor
            // deixa mesmo entrar: os papéis do CreditLeadsManagementAccess OU
            // quem tem leads atribuídas (e nesse caso só vê as suas). O segundo
            // caminho obriga a uma query, por isso só é calculado na homepage —
            // a única página que desenha os cartões.
            'creditLeadsVisible' => $user && $request->routeIs('homepage')
                ? \App\Http\Middleware\CreditLeadsManagementAccess::canAccess($user)
                : false,
            // LF-100167: the credit-intermediation legal disclosure, from
            // config/credit_intermediary.php — the same source the email footer
            // reads. GuestFooter and CreditIntermediationDisclosure render it
            // and hold no copy of their own.
            //
            // Shared unconditionally, deliberately unlike objectiveShortcuts
            // above. GuestFooter appears on 15 public pages plus the 404, and
            // several of them are rendered by controllers that pass no props at
            // all; a routeIs() gate that missed one would silently delete a
            // regulated disclosure from that page, which is the exact failure
            // this card exists to prevent. It is a static array with no query
            // behind it, so there is nothing to defer.
            'creditIntermediary' => \App\Support\CreditIntermediary::all(),
        ];
    }
}

<?php

namespace App\Support;

use App\Models\GeneralSetting;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Who gets to see (and call) the Mida assistant.
 *
 * Until now the widget was mounted for EVERY logged-in user wherever
 * MIDA_ENABLED=true, because the old `?mode=god` URL gate was removed. That is
 * fine on dev and wrong on production, so visibility became a business setting
 * edited in Definições Gerais — the same place as her voice — instead of a
 * deploy-time constant.
 *
 * ONE setting, one concept: `mida_visible_roles`, the list of Spatie roles that
 * see her. An empty list hides her from everyone; every role ticked shows her to
 * everyone. There is deliberately no separate on/off/mode switch on top of it —
 * a second control would only create states where the two disagree and nobody
 * can say from the screen who actually has her.
 *
 * The migration ships CEO + SuperAdmin only, so a deploy to production stays
 * quiet until someone widens it deliberately.
 *
 * MIDA_ENABLED still wins over everything: an environment without the agent
 * configured shows her to nobody, whatever the list says.
 *
 * ── God mode ────────────────────────────────────────────────────────────────
 * Loading any page with `?mode=god` gives the caller Mida regardless of the
 * list — the old behaviour, kept because it is how she is tested on production.
 * The flag is stamped on the SESSION and not re-read from the URL on every
 * request, because the widget's own calls (web-api/mida/*) never carry the
 * query string: without the session the escape hatch would open the UI and then
 * have every API call answer 404.
 */
class MidaAccess
{
    /** Production-safe default: only the two roles that asked for her. */
    public const DEFAULT_ROLES = ['CEO', 'SuperAdmin'];

    /** Session key holding the god-mode escape hatch, once ?mode=god was seen. */
    public const GOD_SESSION_KEY = 'mida.god_mode';

    /** Is the agent configured at all in this environment? */
    public static function configured(): bool
    {
        return (bool) config('services.mida.enabled');
    }

    /**
     * The roles that see her. An unset setting falls back to the safe default;
     * an explicitly EMPTY list means nobody, and is honoured as written.
     *
     * @return string[]
     */
    public static function visibleRoles(): array
    {
        $value = GeneralSetting::getValue('mida_visible_roles');

        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        if (! is_array($value)) {
            return self::DEFAULT_ROLES;
        }

        return array_values(array_filter(array_map('strval', $value), fn ($r) => $r !== ''));
    }

    /**
     * Does the LIST alone let this user see Mida? God mode is not considered
     * here — see forUser() for the answer the widget and the API act on.
     */
    public static function allowsUser(?User $user): bool
    {
        if (! $user || ! self::configured()) {
            return false;
        }

        $roles = self::visibleRoles();

        return $roles !== [] && $user->hasAnyRole($roles);
    }

    /**
     * Read (and, on `?mode=god`, stamp) the god-mode escape hatch. Only a
     * logged-in user can hold it; it lasts for the session.
     */
    public static function godMode(?Request $request = null): bool
    {
        $request ??= request();

        if (! $request || ! $request->hasSession()) {
            return false;
        }

        if ($request->query('mode') === 'god' && $request->user()) {
            $request->session()->put(self::GOD_SESSION_KEY, true);

            return true;
        }

        return (bool) $request->session()->get(self::GOD_SESSION_KEY, false);
    }

    /**
     * The single answer both the shared `midaEnabled` prop and the web-api gate
     * use: configured AND (the user's role is on the list OR god mode).
     */
    public static function forUser(?User $user, ?Request $request = null): bool
    {
        if (! $user || ! self::configured()) {
            return false;
        }

        return self::allowsUser($user) || self::godMode($request);
    }
}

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
 * A migração inicial trazia CEO + SuperAdmin apenas. Desde 11/09 (decisão
 * André, LF-100209) o default é CEO + SuperAdmin + MarketingDirector: a
 * Diretora de Marketing é uma das pessoas para quem a Mida foi feita. Continua
 * a ser um default estreito — nenhum outro cargo a vê sem alguém o escolher em
 * Definições Gerais.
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
 *
 * The hatch only opens for a user who holds one of GOD_MODE_ROLES (CEO or
 * SuperAdmin — "god mode" in the team's own vocabulary). Deliberately NOT
 * DEFAULT_ROLES: alargar a audiência por omissão não pode alargar o escape
 * hatch — é uma porta de teste para quem administra, não para quem vê a Mida.
 * It used to open for
 * ANY logged-in user, which meant a Consultant on production could give
 * themselves Mida by typing a query string; that made the setting above a
 * suggestion rather than a gate. Its purpose survives: when the list has been
 * emptied to switch her off for the company, a CEO can still test her.
 *
 * ── Avatar and voice ────────────────────────────────────────────────────────
 * Two further role lists, this time from the ENVIRONMENT (MIDA_AVATAR_ROLES,
 * MIDA_VOICE_ROLES — set in Coolify, default CEO + MarketingDirector), decide
 * who, among the people who already see her, also gets the 3D avatar and the
 * voice (microphone + read-aloud). They are capabilities on top of visibility,
 * never a way in: a role listed here that is not on `mida_visible_roles`
 * still sees nothing, and the shared props say so (both false). Com o default
 * de 11/09, o SuperAdmin vê a Mida mas — não estando nas listas de capacidades
 * — fica com o chat simples, sem avatar nem voz.
 */
class MidaAccess
{
    /** Quem a vê quando a definição ainda não foi gravada (11/09, LF-100209). */
    public const DEFAULT_ROLES = ['CEO', 'SuperAdmin', 'MarketingDirector'];

    /** Quem pode abrir o escape hatch `?mode=god` — só quem administra. */
    public const GOD_MODE_ROLES = ['CEO', 'SuperAdmin'];

    /** Session key holding the god-mode escape hatch, once ?mode=god was seen. */
    public const GOD_SESSION_KEY = 'mida.god_mode';

    /** Who gets the avatar and the voice when the env says nothing usable. */
    public const DEFAULT_CAPABILITY_ROLES = ['CEO', 'MarketingDirector'];

    /** Env value meaning "nobody" — the only way to switch a capability off. */
    public const NOBODY = 'none';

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

        // Checked on every read, not only when stamping: a session flagged
        // before a role change (or by an older build) must not outlive the role.
        $user = $request->user();
        if (! $user || ! $user->hasAnyRole(self::GOD_MODE_ROLES)) {
            return false;
        }

        if ($request->query('mode') === 'god') {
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

    // ------------------------------------------------------------ CAPABILITIES --

    /**
     * The roles that get the 3D avatar (MIDA_AVATAR_ROLES).
     *
     * @return string[]
     */
    public static function avatarRoles(): array
    {
        return self::roleList(config('services.mida.avatar_roles'));
    }

    /**
     * The roles that get the voice — microphone and read-aloud (MIDA_VOICE_ROLES).
     *
     * @return string[]
     */
    public static function voiceRoles(): array
    {
        return self::roleList(config('services.mida.voice_roles'));
    }

    /** Sees her AND is on the avatar list. */
    public static function avatarForUser(?User $user, ?Request $request = null): bool
    {
        return self::forUser($user, $request) && $user->hasAnyRole(self::avatarRoles());
    }

    /** Sees her AND is on the voice list. */
    public static function voiceForUser(?User $user, ?Request $request = null): bool
    {
        return self::forUser($user, $request) && $user->hasAnyRole(self::voiceRoles());
    }

    /**
     * Parse one comma-separated env list. Anything that does not amount to a
     * single role name (unset, "", stray commas) falls back to the default —
     * a mistyped variable must not silently take the avatar away from the two
     * people who asked for it. The literal `none` is the explicit "nobody".
     *
     * @return string[]
     */
    public static function roleList(mixed $value): array
    {
        $roles = array_values(array_filter(array_map('trim', explode(',', (string) $value))));

        if ($roles === []) {
            return self::DEFAULT_CAPABILITY_ROLES;
        }

        if (count($roles) === 1 && strcasecmp($roles[0], self::NOBODY) === 0) {
            return [];
        }

        return $roles;
    }
}

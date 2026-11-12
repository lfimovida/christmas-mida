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
 * The default includes CEO, SuperAdmin, MarketingDirector and the 3D Designer
 * responsible for MIDA's visual releases. An explicit business setting still
 * takes precedence.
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
 * MIDA_VOICE_ROLES — set in Coolify), decide
 * who, among the people who already see her, also gets the 3D avatar and the
 * voice (microphone + read-aloud). They are capabilities on top of visibility,
 * never a way in: a role listed here that is not on `mida_visible_roles`
 * still sees nothing, and the shared props say so (both false). Com o default
 * de 11/09, o SuperAdmin vê a Mida mas — não estando nas listas de capacidades
 * — fica com o chat simples, sem avatar nem voz.
 */
class MidaAccess
{
    /** Quem a vê quando a definição ainda não foi gravada. */
    public const DEFAULT_ROLES = ['CEO', 'SuperAdmin', 'MarketingDirector', '3D Designer'];

    /** Quem pode abrir o escape hatch `?mode=god` — só quem administra. */
    public const GOD_MODE_ROLES = ['CEO', 'SuperAdmin'];

    /** Session key holding the god-mode escape hatch, once ?mode=god was seen. */
    public const GOD_SESSION_KEY = 'mida.god_mode';

    /** Who gets the avatar when the env says nothing usable. */
    public const DEFAULT_AVATAR_ROLES = ['CEO', 'MarketingDirector', '3D Designer'];

    /** Who gets voice when the env says nothing usable. */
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
     * use: configured AND (the user's role is on the list OR god mode OR the
     * event account — LF-1737).
     *
     * LF-1737 — a conta do evento (MidaEventMode::forUser) vê a Mida seja qual
     * for o papel, para poder ter o papel mais baixo: a Mida dela não tem
     * ferramentas da plataforma (só greet_guest) e a conta só chega às rotas da
     * página do evento (RestrictMidaEventAccount).
     */
    public static function forUser(?User $user, ?Request $request = null): bool
    {
        if (! $user || ! self::configured()) {
            return false;
        }

        return self::allowsUser($user) || MidaEventMode::forUser($user) || self::godMode($request);
    }

    // ---------------------------------------------------------------- ACADEMY --

    /**
     * LF-1511 — o formando fala com a Mida durante a formação (módulos e
     * vídeos), no separador «Mida» da Área do Formando, mesmo que o papel
     * Trainee não esteja em «Quem vê a Mida».
     *
     * É uma porta para UM ecrã, não para a plataforma: o widget flutuante, o
     * resumo do dia, o avatar e a voz continuam a seguir forUser() e as listas
     * de capacidades. Abre a quem a plataforma oferece esse ecrã — o papel
     * Trainee (role:Trainee em routes/academy.php) com ficha de formando (sem
     * ela o controlador responde «Não é formando») — e o que a Mida lhe mostra
     * já segue o papel (MidaToolRegistry: sem processos, comissões só se a
     * plataforma lhas oferece).
     *
     * Não ressuscita o que está desligado: MIDA_ENABLED desligado ou uma lista
     * gravada VAZIA (a Mida desligada para a empresa) fecham-na também aqui.
     */
    public const ACADEMY_ROLES = ['Trainee'];

    public static function academyForUser(?User $user): bool
    {
        if (! $user || ! self::configured() || self::visibleRoles() === []) {
            return false;
        }

        return $user->hasAnyRole(self::ACADEMY_ROLES)
            && \App\Models\AcademyTrainee::where('user_id', $user->id)->exists();
    }

    /**
     * A porta da API da conversa (web-api/mida/conversations*): quem vê a
     * Mida (forUser) OU o formando na Academia (academyForUser) — o painel do
     * ecrã da formação fala pela mesma API que o widget.
     */
    public static function chatForUser(?User $user, ?Request $request = null): bool
    {
        return self::forUser($user, $request) || self::academyForUser($user);
    }

    // ------------------------------------------------------------ CAPABILITIES --

    /**
     * The roles that get the 3D avatar (MIDA_AVATAR_ROLES).
     *
     * @return string[]
     */
    public static function avatarRoles(): array
    {
        return self::roleList(config('services.mida.avatar_roles'), self::DEFAULT_AVATAR_ROLES);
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

    /** Sees her AND is on the avatar list (or is the event account, LF-1737). */
    public static function avatarForUser(?User $user, ?Request $request = null): bool
    {
        return self::forUser($user, $request)
            && (MidaEventMode::forUser($user) || $user->hasAnyRole(self::avatarRoles()));
    }

    /** Sees her AND is on the voice list (or is the event account, LF-1737). */
    public static function voiceForUser(?User $user, ?Request $request = null): bool
    {
        return self::forUser($user, $request)
            && (MidaEventMode::forUser($user) || $user->hasAnyRole(self::voiceRoles()));
    }

    /**
     * Parse one comma-separated env list. Anything that does not amount to a
     * single role name (unset, "", stray commas) falls back to the default —
     * a mistyped variable must not silently take the avatar away from the two
     * people who asked for it. The literal `none` is the explicit "nobody".
     *
     * @return string[]
     */
    public static function roleList(mixed $value, array $default = self::DEFAULT_CAPABILITY_ROLES): array
    {
        $roles = array_values(array_filter(array_map('trim', explode(',', (string) $value))));

        if ($roles === []) {
            return $default;
        }

        if (count($roles) === 1 && strcasecmp($roles[0], self::NOBODY) === 0) {
            return [];
        }

        return $roles;
    }
}

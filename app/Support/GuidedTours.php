<?php

namespace App\Support;

use App\Models\GuidedTourProgress;
use App\Models\User;

/**
 * LF-1553 — as visitas guiadas: quem as recebe, com que passos, e o que a
 * pessoa já viu. A definição vive em config/guided_tours.php; o motor é o
 * componente GuidedTour (resources/js/Components/GuidedTour).
 *
 * O servidor decide QUE visitas e QUE passos uma pessoa pode receber (a
 * página tem de a deixar entrar; `roles` / `except_roles` estreitam um passo
 * por função). O browser decide o resto: um passo cujo `data-tour` não está
 * na página é saltado, e a visita de primeiro acesso espera que não haja um
 * modal nem o aviso de cookies à vista.
 *
 * Nunca para o formando: a conta dele vive em modo de treino (MockModeService),
 * com cartões e dados simulados, e a visita mostraria uma página que não é a
 * dele. Nem para uma conta inativa.
 */
final class GuidedTours
{
    public static function enabled(): bool
    {
        return (bool) config('guided_tours.enabled', false);
    }

    /** Is this person offered tours at all (flag, account, trainee mock mode)? */
    public static function offeredTo(?User $user): bool
    {
        if (! $user || ! self::enabled()) {
            return false;
        }

        $roles = $user->getRoleNames();

        // MockModeService::isMockModeEnabled() é exatamente «tem o papel Trainee».
        return ! $roles->contains('Inactive') && ! $roles->contains('Trainee');
    }

    /**
     * The tours this person may take, keyed by tour key, each with only the
     * steps their role gets. [] when tours are not offered to them.
     *
     * @return array<string, array{key: string, version: int, title: string, url: string, page: string, auto: bool, steps: list<array{anchor: string, title: string, body: string}>}>
     */
    public static function available(?User $user): array
    {
        if (! self::offeredTo($user)) {
            return [];
        }

        $roleNames = $user->getRoleNames()->all();
        $tours = [];

        foreach ((array) config('guided_tours.tours', []) as $key => $tour) {
            if (! self::mayOpen($user, $tour['access'] ?? null)) {
                continue;
            }

            $steps = [];
            foreach ($tour['steps'] ?? [] as $step) {
                if (! self::stepForRoles($step, $roleNames)) {
                    continue;
                }
                $steps[] = [
                    'anchor' => (string) $step['anchor'],
                    'title' => (string) $step['title'],
                    'body' => (string) $step['body'],
                ];
            }
            if ($steps === []) {
                continue;
            }

            $tours[$key] = [
                'key' => (string) $key,
                'version' => (int) ($tour['version'] ?? 1),
                'title' => (string) ($tour['title'] ?? $key),
                'url' => self::url((string) $key, $tour),
                'page' => (string) ($tour['page'] ?? ''),
                'auto' => (bool) ($tour['auto'] ?? false),
                'steps' => $steps,
            ];
        }

        return $tours;
    }

    /**
     * The shared Inertia prop: null when tours are off for this person.
     *
     * @return array{tours: array<string, array>, progress: array<string, array{version: int, status: string}>}|null
     */
    public static function forUser(?User $user): ?array
    {
        $tours = self::available($user);
        if ($tours === []) {
            return null;
        }

        $progress = GuidedTourProgress::where('user_id', $user->id)
            ->whereIn('tour_key', array_keys($tours))
            ->get(['tour_key', 'version', 'status'])
            ->mapWithKeys(fn (GuidedTourProgress $row) => [
                $row->tour_key => ['version' => $row->version, 'status' => $row->status],
            ])
            ->all();

        return ['tours' => $tours, 'progress' => $progress];
    }

    /**
     * The tour a manual article opens, when this person may take it.
     *
     * @return array{key: string, title: string, url: string}|null
     */
    public static function forArticle(?User $user, ?string $seedSlug, ?string $slug): ?array
    {
        $wanted = array_values(array_filter([$seedSlug, $slug]));
        if ($wanted === []) {
            return null;
        }

        foreach (self::available($user) as $key => $tour) {
            $articles = (array) config("guided_tours.tours.{$key}.manual", []);
            if (array_intersect($wanted, $articles) !== []) {
                return ['key' => $key, 'title' => $tour['title'], 'url' => $tour['url']];
            }
        }

        return null;
    }

    /** Record that this person saw (or skipped) the current version of a tour. */
    public static function record(User $user, string $key, string $status): ?GuidedTourProgress
    {
        $tour = self::available($user)[$key] ?? null;
        if ($tour === null || ! in_array($status, GuidedTourProgress::STATUSES, true)) {
            return null;
        }

        return GuidedTourProgress::updateOrCreate(
            ['user_id' => $user->id, 'tour_key' => $key],
            ['version' => $tour['version'], 'status' => $status],
        );
    }

    /** Where the tour runs, with the parameter that starts it on arrival. */
    private static function url(string $key, array $tour): string
    {
        return route($tour['route'], [], false).'?visita='.rawurlencode($key);
    }

    /** The page the tour walks through must open for this person. */
    private static function mayOpen(User $user, ?string $access): bool
    {
        return match ($access) {
            null => true,
            'processes' => ProcessManagementAccess::allows($user),
            default => false,
        };
    }

    /** @param list<string> $roleNames */
    private static function stepForRoles(array $step, array $roleNames): bool
    {
        if (isset($step['roles']) && array_intersect((array) $step['roles'], $roleNames) === []) {
            return false;
        }

        return ! (isset($step['except_roles']) && array_intersect((array) $step['except_roles'], $roleNames) !== []);
    }
}

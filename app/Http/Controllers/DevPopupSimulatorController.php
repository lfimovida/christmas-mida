<?php

namespace App\Http\Controllers;

use App\Models\RvsSnapshotReceipt;
use App\Models\User;
use App\Services\Reminders\BirthdayReminderService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * DEV-ONLY helper to test the two homepage pop-ups (aniversários e apólices em
 * risco) without waiting for the right day or owning the right carteira.
 *
 * It changes NOTHING in the database and fabricates no clients: it stores, in
 * the session, "por quem" and "em que data" the homepage should build the
 * pop-up props, and HomepageController then runs the real services with those
 * two values. What appears on screen is real data going through the production
 * code path — the same idea as the credit-process reminder simulator
 * (DevReminderDebugController), which backdates real anchors instead of
 * inventing a parallel test path.
 *
 * Why "por quem" is needed at all: both pop-ups are for consultants with their
 * own carteira (see HomepageController::BIRTHDAY_POPUP_ROLES), so a CEO never
 * sees them with their own account, whatever the date.
 *
 * Hard-gated out of production: every route 404s when APP_ENV=production,
 * regardless of what the frontend shows.
 */
class DevPopupSimulatorController extends Controller
{
    public const SESSION_KEY = 'dev_popup_sim';

    /**
     * LF-101038 — who may use the simulator. It shows another person's real
     * clients (names, birthdays, policies at risk), and DEV runs on a prod
     * dump with APP_ENV=staging, so «not production» alone let any logged-in
     * account read any consultant's carteira. Only the roles that already see
     * every carteira in production.
     */
    public const ALLOWED_ROLES = ['CEO', 'SuperAdmin'];

    /** Not production AND a role in ALLOWED_ROLES; HomepageController reads it too. */
    public static function allows(?User $user): bool
    {
        return ! app()->environment('production')
            && $user !== null
            && $user->hasAnyRole(self::ALLOWED_ROLES);
    }

    /** 404 for everyone else: a refused tester learns nothing about the tool. */
    private static function guard(Request $request): void
    {
        abort_unless(self::allows($request->user()), 404);
    }

    /** Pop-up levels as HomepageController derives them, worst first. */
    private const LEVEL_LABELS = [
        5 => 'Cliente cancelado',
        4 => '2.º mês em atraso (em processo de anulação)',
        3 => 'Atraso ≥ 21 dias',
        2 => 'Atraso ≥ 11 dias',
        1 => 'Atraso inicial (< 11 dias)',
    ];

    /** Turn the simulation on (or update it). */
    public function apply(Request $request)
    {
        self::guard($request);

        $validated = $request->validate([
            'viewer_user_id' => 'nullable|integer|exists:users,id',
            'date'           => 'nullable|date_format:Y-m-d',
        ]);

        session([self::SESSION_KEY => [
            'viewer_user_id' => $validated['viewer_user_id'] ?? null,
            'date'           => $validated['date'] ?? null,
        ]]);

        return back();
    }

    /** Turn it off — the homepage goes back to the real user and real today. */
    public function clear(Request $request)
    {
        self::guard($request);

        session()->forget(self::SESSION_KEY);

        return back();
    }

    /**
     * What would actually produce a pop-up, so the tester picks a date and a
     * consultant that exist instead of guessing. Without this the honest answer
     * to "porque é que não aparece nada?" is usually "essa pessoa não tem
     * aniversários nessa data", which is invisible from the homepage.
     */
    public function help(Request $request)
    {
        self::guard($request);

        $validated = $request->validate([
            'date' => 'nullable|date_format:Y-m-d',
        ]);

        $date = !empty($validated['date'])
            ? Carbon::parse($validated['date'])->startOfDay()
            : Carbon::now(config('reminders.timezone', config('app.timezone')))->startOfDay();

        return response()->json([
            'date'            => $date->format('Y-m-d'),
            'birthdays_on'    => $this->birthdayOwnersOn($date),
            'birthday_dates'  => $this->nextBirthdayDates($date),
            'at_risk_levels'  => $this->atRiskOwnersByLevel(),
        ]);
    }

    /** Consultants with a client birthday exactly on $date. */
    private function birthdayOwnersOn(Carbon $date): array
    {
        return app(BirthdayReminderService::class)
            ->upcoming(1, $date->copy())
            ->filter(fn (array $c) => (int) ($c['days_until'] ?? -1) === 0)
            ->groupBy('owner_user_id')
            ->map(fn (Collection $clients, $ownerId) => [
                'user_id' => (int) $ownerId,
                'name'    => $clients->first()['owner_name'] ?? ('user ' . $ownerId),
                'clients' => $clients->count(),
                'sample'  => $clients->first()['name'] ?? null,
            ])
            ->values()
            ->all();
    }

    /**
     * The next dates that have any birthday at all, with who would see it.
     * This is the list that makes the date field usable.
     */
    private function nextBirthdayDates(Carbon $from, int $days = 90): array
    {
        return app(BirthdayReminderService::class)
            ->upcoming($days, $from->copy())
            ->groupBy('next_birthday')
            ->map(fn (Collection $clients, $day) => [
                'date'    => $day,
                'clients' => $clients->count(),
                'owners'  => $clients
                    ->groupBy('owner_user_id')
                    ->map(fn (Collection $g, $ownerId) => [
                        'user_id' => (int) $ownerId,
                        'name'    => $g->first()['owner_name'] ?? ('user ' . $ownerId),
                        'clients' => $g->count(),
                    ])
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * For each pop-up level, consultants who would see it today.
     *
     * Mirrors HomepageController::atRiskPolicies(): one level per policy, worst
     * report wins, and the "overdue" report is split by days. Built with three
     * grouped queries rather than by calling the service once per user.
     */
    private function atRiskOwnersByLevel(): array
    {
        $rows = RvsSnapshotReceipt::query()
            ->whereIn('report', ['cancelled', 'pending_cancellation', 'overdue'])
            ->whereNotNull('owner_user_id')
            ->selectRaw('owner_user_id, policy_number, report, MAX(days_overdue) AS days_overdue')
            ->groupBy('owner_user_id', 'policy_number', 'report')
            ->get();

        // Worst level per (owner, policy), exactly as the homepage decides it.
        $perPolicy = [];
        foreach ($rows as $row) {
            $level = match ($row->report) {
                'cancelled'            => 5,
                'pending_cancellation' => 4,
                default                => ((int) $row->days_overdue >= 21 ? 3 : ((int) $row->days_overdue >= 11 ? 2 : 1)),
            };
            $key = $row->owner_user_id . '|' . $row->policy_number;
            $perPolicy[$key] = max($perPolicy[$key] ?? 0, $level);
        }

        $counts = [];
        foreach ($perPolicy as $key => $level) {
            [$ownerId] = explode('|', $key, 2);
            $counts[$level][(int) $ownerId] = ($counts[$level][(int) $ownerId] ?? 0) + 1;
        }

        $names = User::whereIn('id', collect($counts)->flatMap(fn ($byOwner) => array_keys($byOwner))->unique()->all())
            ->pluck('name', 'id');

        $out = [];
        foreach (self::LEVEL_LABELS as $level => $label) {
            $owners = collect($counts[$level] ?? [])
                ->sortDesc()
                ->take(5)
                ->map(fn ($policies, $ownerId) => [
                    'user_id'  => (int) $ownerId,
                    'name'     => $names[$ownerId] ?? ('user ' . $ownerId),
                    'policies' => $policies,
                ])
                ->values()
                ->all();

            $out[] = [
                'level'  => $level,
                'label'  => $label,
                'owners' => $owners,
            ];
        }

        return $out;
    }
}

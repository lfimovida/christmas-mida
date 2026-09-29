<?php

namespace App\Console\Commands;

use App\Models\Supervision;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * LF-100117 — orphan supervisor-link SWEEP (report / dry-run).
 *
 * Some users who have since been demoted to `Consultant` still appear as the
 * supervisor of other people. LF-336 fixed this going forward (demotion clears
 * supervision from that point on) but is forward-only by André's decision, so
 * the historical links were left behind. Because the monthly commission close
 * walks the LIVE supervision chain with no date bound (subordinatesAt reads the
 * currently-active Supervision rows, falling back to users.supervisor_id), those
 * stale links keep moving real money to people who no longer lead anyone.
 *
 * This command ONLY COUNTS and REPORTS. It never writes. The actual unlinking is
 * a data operation that moves money and needs André's sign-off first (see the
 * card + the PR body). `--apply` is intentionally NOT implemented here — the
 * unwind must be a separate, explicitly-authorised step.
 *
 * Two independent link mechanisms are surveyed because the close reads both:
 *   1. active Supervision rows (end_date NULL or in the future) — the primary path;
 *   2. users.supervisor_id — the fallback used when a user has no Supervision rows.
 */
class SweepOrphanSupervisors extends Command
{
    protected $signature = 'commissions:sweep-orphan-supervisors
                            {--as-of= : Date to evaluate active supervision (default: today)}
                            {--json : Emit machine-readable JSON instead of tables}';

    protected $description = 'Report (never mutate) supervision links whose supervisor is already a Consultant (LF-100117)';

    public function handle(): int
    {
        $asOf = $this->option('as-of') ? Carbon::parse($this->option('as-of')) : Carbon::now();

        // --- Mechanism 1: active Supervision rows ---------------------------
        $activeSupervisions = Supervision::query()
            ->where('start_date', '<=', $asOf)
            ->where(function ($q) use ($asOf) {
                $q->whereNull('end_date')->orWhere('end_date', '>=', $asOf);
            })
            ->get(['id', 'supervisor_id', 'user_id']);

        // --- Mechanism 2: users.supervisor_id fallback ----------------------
        // Counted only for a subordinate that has NO active Supervision rows —
        // the one-supervisor-per-person rule of PR #302 (LF-100118). Before #302,
        // subordinatesAt() decides the fallback per SUPERVISOR, so this report
        // can undercount FK links the close still follows.
        $subordinatesWithActiveRows = $activeSupervisions->pluck('user_id')->unique()->all();
        $fkLinks = User::query()
            ->whereNotNull('supervisor_id')
            ->whereNotIn('id', $subordinatesWithActiveRows ?: [0])
            ->get(['id', 'supervisor_id']);

        // Collect every supervisor id referenced by either mechanism.
        $supervisorIds = $activeSupervisions->pluck('supervisor_id')
            ->merge($fkLinks->pluck('supervisor_id'))
            ->filter()
            ->unique()
            ->values();

        $supervisors = User::whereIn('id', $supervisorIds)->with('roles')->get()->keyBy('id');

        $orphans = [];          // supervisor_id => [supervisor, via_supervision_count, via_fk_count, subordinate_ids]
        foreach ($supervisorIds as $sid) {
            $supervisor = $supervisors->get($sid);
            if (! $supervisor) {
                // Supervision row pointing at a deleted user — also an orphan.
                $orphans[$sid] = [
                    'supervisor' => null,
                    'role' => '(missing user)',
                    'via_supervision' => $activeSupervisions->where('supervisor_id', $sid)->count(),
                    'via_fk' => $fkLinks->where('supervisor_id', $sid)->count(),
                    'subordinate_ids' => $activeSupervisions->where('supervisor_id', $sid)->pluck('user_id')
                        ->merge($fkLinks->where('supervisor_id', $sid)->pluck('id'))->unique()->values()->all(),
                ];
                continue;
            }

            $role = $supervisor->getRoleNames()->first();
            // A Consultant must never supervise anyone. That is the orphan
            // signature. (Any other role is a legitimate leader and is skipped.)
            if ($role !== 'Consultant') {
                continue;
            }

            $viaSupervision = $activeSupervisions->where('supervisor_id', $sid);
            $viaFk = $fkLinks->where('supervisor_id', $sid);
            $orphans[$sid] = [
                'supervisor' => $supervisor,
                'role' => $role,
                'via_supervision' => $viaSupervision->count(),
                'via_fk' => $viaFk->count(),
                'subordinate_ids' => $viaSupervision->pluck('user_id')
                    ->merge($viaFk->pluck('id'))->unique()->values()->all(),
            ];
        }

        $affectedSubordinates = collect($orphans)
            ->flatMap(fn ($o) => $o['subordinate_ids'])
            ->unique()
            ->count();

        if ($this->option('json')) {
            $this->line(json_encode([
                'as_of' => $asOf->toDateString(),
                'orphan_supervisor_count' => count($orphans),
                'affected_subordinate_count' => $affectedSubordinates,
                'orphans' => collect($orphans)->map(fn ($o, $sid) => [
                    'supervisor_id' => $sid,
                    'supervisor_name' => $o['supervisor']->name ?? null,
                    'role' => $o['role'],
                    'active_supervision_links' => $o['via_supervision'],
                    'supervisor_id_fk_links' => $o['via_fk'],
                    'subordinate_ids' => $o['subordinate_ids'],
                ])->values(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            return self::SUCCESS;
        }

        $this->info("LF-100117 orphan supervisor sweep — as of {$asOf->toDateString()}");
        $this->newLine();

        if (empty($orphans)) {
            $this->info('No orphan supervisor links found. Nothing to sign off.');
            return self::SUCCESS;
        }

        $rows = [];
        foreach ($orphans as $sid => $o) {
            $rows[] = [
                $sid,
                $o['supervisor']->name ?? '(missing user)',
                $o['role'],
                $o['via_supervision'],
                $o['via_fk'],
                count($o['subordinate_ids']),
            ];
        }
        $this->table(
            ['Supervisor ID', 'Name', 'Current role', 'Active Supervision links', 'supervisor_id FK links', 'Distinct subordinates'],
            $rows
        );

        $this->newLine();
        $this->warn("Orphan supervisors (already Consultant): " . count($orphans));
        $this->warn("Distinct subordinates still allocated to them: {$affectedSubordinates}");
        $this->newLine();
        $this->line('This is a REPORT only — no links were changed.');
        $this->line('Unwinding these links moves real money and requires André\'s sign-off (LF-100117 / LF-336 is forward-only).');

        return self::SUCCESS;
    }
}

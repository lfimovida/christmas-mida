<?php

namespace App\Console\Commands;

use App\Models\RoleHistory;
use App\Models\User;
use Illuminate\Console\Command;

class SeedRoleHistory extends Command
{
    protected $signature = 'seed:role-history {--force : Overwrite existing records}';

    protected $description = 'Seed role_history table with current roles for all users';

    public function handle()
    {
        $users = User::with('roles')->get();
        $created = 0;
        $skipped = 0;

        foreach ($users as $user) {
            $roleName = $user->getRoleNames()->first();
            if (!$roleName) {
                continue;
            }

            // Skip if user already has role history (unless --force)
            if (!$this->option('force') && RoleHistory::where('user_id', $user->id)->exists()) {
                $skipped++;
                continue;
            }

            if ($this->option('force')) {
                RoleHistory::where('user_id', $user->id)->delete();
            }

            $startDate = $user->register_date ?? $user->created_at->format('Y-m-d');

            RoleHistory::create([
                'user_id' => $user->id,
                'role_name' => $roleName,
                'start_date' => $startDate,
                'end_date' => null,
                'notes' => 'Seeded from current role',
            ]);

            $created++;
        }

        $this->info("Role history seeded: {$created} created, {$skipped} skipped (already had history).");

        return 0;
    }
}

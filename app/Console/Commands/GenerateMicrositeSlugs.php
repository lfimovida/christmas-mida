<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Spatie\Permission\Models\Role;

/**
 * Leads Fase 2 (LF-100053): fill in `users.microsite_slug` for every member of
 * the selling structure (User::MICROSITE_ROLES) that does not have one yet.
 *
 * The slug powers the public per-agent microsite at /consultor/{slug}. The
 * migration backfills existing sellers; run this after onboarding new
 * collaborators. Idempotent: existing slugs are never touched (they are shared
 * on social media, so regenerating them would break live links).
 */
class GenerateMicrositeSlugs extends Command
{
    protected $signature = 'microsite:generate-slugs';

    protected $description = 'Gera o slug do microsite (/consultor/{slug}) para a estrutura comercial sem slug';

    public function handle(): int
    {
        // Filter to roles that actually exist so a half-seeded database does
        // not make Spatie's role() scope throw.
        $roles = Role::whereIn('name', User::MICROSITE_ROLES)->pluck('name')->all();

        if (empty($roles)) {
            $this->warn('Nenhum dos perfis comerciais existe nesta base de dados — nada a fazer.');

            return self::SUCCESS;
        }

        $generated = 0;

        User::role($roles)
            ->whereNull('microsite_slug')
            ->orderBy('id')
            ->each(function (User $user) use (&$generated) {
                $user->microsite_slug = User::generateUniqueMicrositeSlug($user->name, $user->id);
                $user->save();
                $generated++;
                $this->line("  {$user->name} → /consultor/{$user->microsite_slug}");
            });

        $this->info("Slugs gerados: {$generated}.");

        return self::SUCCESS;
    }
}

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
 * migration backfills existing sellers and slugs are generated automatically
 * when a user gains a commercial role (User::assignRole/syncRoles), so this
 * command is a safety net / repair tool. Idempotent: healthy existing slugs
 * are never touched (they are shared on social media, so regenerating them
 * would break live links). The one exception: slugs that are digits-only
 * (e.g. a user named "298" → slug "298") are garbage from the pre-fallback
 * generator and get regenerated to consultor-{id}.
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

        // Repair pass: digits-only slugs came out of the generator before the
        // consultor-{id} fallback existed and must be replaced. PHP-side
        // filter (ctype_digit) keeps this portable across MySQL/SQLite.
        $repaired = 0;

        User::whereNotNull('microsite_slug')
            ->orderBy('id')
            ->each(function (User $user) use (&$repaired) {
                if (! ctype_digit($user->microsite_slug)) {
                    return;
                }
                $old = $user->microsite_slug;
                $user->microsite_slug = User::generateUniqueMicrositeSlug($user->name, $user->id);
                $user->save();
                $repaired++;
                $this->line("  {$user->name}: /consultor/{$old} → /consultor/{$user->microsite_slug} (slug numérico corrigido)");
            });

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

        $this->info("Slugs gerados: {$generated}. Slugs corrigidos: {$repaired}.");

        return self::SUCCESS;
    }
}

<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Leads Fase 2 (LF-100053) — repair microsite slugs generated before the
 * consultor-{id} fallback existed.
 *
 * The original generator turned a user literally named "298" into slug "298":
 * digits-only, colliding with the numeric-suffix dedupe space and unusable as
 * a public handle. The generator now falls back to consultor-{id}; this
 * migration regenerates any digits-only slug already persisted on databases
 * where 2026_08_15_100000 ran with the old generator. Fresh databases run the
 * fixed generator from the start, so this is a no-op there.
 *
 * Idempotent: only digits-only slugs are touched, healthy slugs (already
 * shared publicly) are never regenerated.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'microsite_slug')) {
            return;
        }

        User::query()
            ->whereNotNull('microsite_slug')
            ->orderBy('id')
            ->each(function (User $user) {
                if (! ctype_digit($user->microsite_slug)) {
                    return;
                }

                $user->microsite_slug = User::generateUniqueMicrositeSlug($user->name, $user->id);
                $user->save();
            });
    }

    public function down(): void
    {
        // Nothing to restore — the old digits-only slugs were defects.
    }
};

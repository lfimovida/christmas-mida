<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Leads Fase 2 (LF-100053) — per-agent microsite gerador de leads.
 *
 * Adds `users.microsite_slug`, the public handle behind /consultor/{slug},
 * and backfills it for the selling structure (User::MICROSITE_ROLES) from the
 * user's name. New collaborators added later get a slug via
 * `php artisan microsite:generate-slugs` (idempotent — only fills blanks).
 *
 * Idempotent guards throughout: prod runs migrations more than once via the
 * update.zip flow, so re-running must be a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'microsite_slug')) {
            Schema::table('users', function (Blueprint $table) {
                // Unique already implies an index for lookups by slug.
                $table->string('microsite_slug', 120)->nullable()->unique();
            });
        }

        $this->backfillSellingStructure();
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'microsite_slug')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropUnique(['microsite_slug']);
                $table->dropColumn('microsite_slug');
            });
        }
    }

    /**
     * Give every current seller without a slug one derived from their name
     * (João Silva → joao-silva, collisions get -2, -3…). DB-join based so the
     * migration stays runnable even on a half-seeded database.
     */
    private function backfillSellingStructure(): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('model_has_roles')) {
            return;
        }

        $sellerIds = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_type', User::class)
            ->whereIn('roles.name', User::MICROSITE_ROLES)
            ->pluck('model_has_roles.model_id');

        if ($sellerIds->isEmpty()) {
            return;
        }

        User::query()
            ->whereIn('id', $sellerIds)
            ->whereNull('microsite_slug')
            ->orderBy('id')
            ->each(function (User $user) {
                $user->microsite_slug = User::generateUniqueMicrositeSlug($user->name, $user->id);
                $user->save();
            });
    }
};

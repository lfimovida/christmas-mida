<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Package U — recruitment (LF-100082 / LF-100083 / LF-189).
 *
 * Two additive, nullable axes on the candidate so the director tier can own and
 * move a candidate through the recruitment funnel without touching the academy
 * `status` machine (which is mirrored into academy_trainees.status and feeds the
 * class-enrolment flow, so widening it is the riskier option).
 *
 *  - owner_id          — the director accountable for the candidate. Distinct
 *                        from referrer_id (which stays informational). Backfilled
 *                        from referrer_id for existing rows.
 *  - recruitment_stage — the pre-formando sub-funnel while status = 'pending':
 *                        novo → entrevista → documentacao → pronto. Backfilled to
 *                        'novo' for existing pending rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('academy_candidates', function (Blueprint $table) {
            if (! Schema::hasColumn('academy_candidates', 'owner_id')) {
                $table->unsignedBigInteger('owner_id')->nullable()->after('referrer_id');
                $table->foreign('owner_id')->references('id')->on('users')->onDelete('set null');
                $table->index('owner_id');
            }

            if (! Schema::hasColumn('academy_candidates', 'recruitment_stage')) {
                // Plain string (not an enum) so the funnel can grow without an
                // ALTER on a table that carries prod data.
                $table->string('recruitment_stage')->nullable()->after('owner_id');
                $table->index('recruitment_stage');
            }
        });

        // Backfill: existing candidates keep the referrer as their owner, and any
        // still-pending candidate starts at the first funnel stage.
        DB::table('academy_candidates')
            ->whereNull('owner_id')
            ->whereNotNull('referrer_id')
            ->update(['owner_id' => DB::raw('referrer_id')]);

        DB::table('academy_candidates')
            ->whereNull('recruitment_stage')
            ->where('status', 'pending')
            ->update(['recruitment_stage' => 'novo']);
    }

    public function down(): void
    {
        Schema::table('academy_candidates', function (Blueprint $table) {
            if (Schema::hasColumn('academy_candidates', 'owner_id')) {
                $table->dropForeign(['owner_id']);
                $table->dropIndex(['owner_id']);
                $table->dropColumn('owner_id');
            }

            if (Schema::hasColumn('academy_candidates', 'recruitment_stage')) {
                $table->dropIndex(['recruitment_stage']);
                $table->dropColumn('recruitment_stage');
            }
        });
    }
};

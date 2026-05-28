<?php

use App\Models\Proposal;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Realigns existing proposals' pending_side with their current stage. The
     * model now auto-syncs on every save, but historical rows were filled in
     * by hand (or never touched), so this brings them to the same source of
     * truth in one shot. Terminal stages are skipped so closed processes keep
     * whatever side was last marked.
     */
    public function up(): void
    {
        foreach (Proposal::STAGE_TO_PENDING_SIDE as $stage => $side) {
            if ($side === null) {
                continue;
            }
            DB::table('proposals')
                ->where('stage', $stage)
                ->update(['pending_side' => $side]);
        }
    }

    public function down(): void
    {
        // Non-reversible — original per-row values aren't recorded. No-op.
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Set existing trainees to 'in_training' if they have at least one active class enrollment,
     * and update the linked candidate status accordingly.
     */
    public function up(): void
    {
        // Find all trainees with status 'registered' that have at least one 'enrolled' class enrollment
        $traineeIds = DB::table('academy_trainees')
            ->where('status', 'registered')
            ->whereExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('academy_class_enrollments')
                    ->whereColumn('academy_class_enrollments.trainee_id', 'academy_trainees.id')
                    ->where('academy_class_enrollments.status', 'enrolled');
            })
            ->pluck('id');

        if ($traineeIds->isEmpty()) {
            return;
        }

        // Update trainee statuses
        DB::table('academy_trainees')
            ->whereIn('id', $traineeIds)
            ->update(['status' => 'in_training']);

        // Update linked candidate statuses (only those not already completed)
        $candidateIds = DB::table('academy_trainees')
            ->whereIn('id', $traineeIds)
            ->whereNotNull('candidate_id')
            ->pluck('candidate_id');

        if ($candidateIds->isNotEmpty()) {
            DB::table('academy_candidates')
                ->whereIn('id', $candidateIds)
                ->where('status', '!=', 'completed')
                ->update(['status' => 'in_training']);
        }
    }

    public function down(): void
    {
        // Not reversible - would need to know previous statuses
    }
};

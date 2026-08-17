<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Add a third commission_policies status, 'R' (Reversal / devolução revertida),
 * for the reactivation compensation (LF-150). An 'R' row credits back a
 * first-year devolution ('C') that was clawed on a policy later reactivated.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE commission_policies MODIFY COLUMN status ENUM('A','C','R') NOT NULL");
    }

    public function down(): void
    {
        // Drop any 'R' rows first so the narrowed enum can be re-applied.
        DB::table('commission_policies')->where('status', 'R')->delete();
        DB::statement("ALTER TABLE commission_policies MODIFY COLUMN status ENUM('A','C') NOT NULL");
    }
};

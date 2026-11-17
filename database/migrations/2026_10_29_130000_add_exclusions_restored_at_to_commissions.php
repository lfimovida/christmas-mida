<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * LF-100574: when a line that was excluded at this commission's generation
     * was restored. Restoring does not recalculate the stored gross/net — only
     * the next generation does, and a generation recreates the commission row,
     * so this is null again afterwards. (A line excluded after the generation
     * is told apart by its own excluded_at; see
     * Commission::hasExclusionChangesSinceGeneration.)
     */
    public function up(): void
    {
        Schema::table('commissions', function (Blueprint $table) {
            $table->timestamp('exclusions_restored_at')->nullable()->after('total_charged');
        });
    }

    public function down(): void
    {
        Schema::table('commissions', function (Blueprint $table) {
            $table->dropColumn('exclusions_restored_at');
        });
    }
};

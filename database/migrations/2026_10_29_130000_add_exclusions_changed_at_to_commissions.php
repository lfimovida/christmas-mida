<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * LF-100573: when a line of this commission was last excluded or restored.
     * Excluding/restoring does not recalculate the stored gross/net — only the
     * next generation does, and a generation recreates the commission row, so
     * this is null again afterwards. While it is set, «Resumo da Comissão» says
     * the net is only recalculated when the month is generated again.
     */
    public function up(): void
    {
        Schema::table('commissions', function (Blueprint $table) {
            $table->timestamp('exclusions_changed_at')->nullable()->after('total_charged');
        });
    }

    public function down(): void
    {
        Schema::table('commissions', function (Blueprint $table) {
            $table->dropColumn('exclusions_changed_at');
        });
    }
};

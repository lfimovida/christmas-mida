<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Soft-delete fields for commission_policies. CEO/FinancialDirector can mark individual
     * commission lines as excluded after generation. Excluded lines do not appear on the PDF
     * and do not count toward subtotals.
     */
    public function up(): void
    {
        Schema::table('commission_policies', function (Blueprint $table) {
            $table->timestamp('excluded_at')->nullable()->after('user_id');
            $table->foreignId('excluded_by')->nullable()->after('excluded_at')->constrained('users')->nullOnDelete();
            $table->string('exclusion_reason', 255)->nullable()->after('excluded_by');
        });
    }

    public function down(): void
    {
        Schema::table('commission_policies', function (Blueprint $table) {
            $table->dropForeign(['excluded_by']);
            $table->dropColumn(['excluded_at', 'excluded_by', 'exclusion_reason']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commissions', function (Blueprint $table) {
            if (!Schema::hasColumn('commissions', 'cancellation_debt_created')) {
                $table->decimal('cancellation_debt_created', 15, 2)->default(0)->after('commission_refund_total');
            }
        });
    }

    public function down(): void
    {
        Schema::table('commissions', function (Blueprint $table) {
            if (Schema::hasColumn('commissions', 'cancellation_debt_created')) {
                $table->dropColumn('cancellation_debt_created');
            }
        });
    }
};

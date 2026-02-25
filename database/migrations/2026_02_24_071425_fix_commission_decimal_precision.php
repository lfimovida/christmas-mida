<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Fix commissions table
        Schema::table('commissions', function (Blueprint $table) {
            $table->decimal('total_api', 15, 2)->default(0.0)->change();
            $table->decimal('gross_commission', 15, 2)->default(0.0)->change();
            $table->decimal('retention_fund', 15, 2)->default(0.0)->change();
            $table->decimal('net_amount', 15, 2)->default(0.0)->change();
            $table->decimal('commission_refund_total', 15, 2)->default(0.0)->change();
            $table->decimal('total_charged', 15, 2)->default(0.0)->change();
        });

        // Fix commission_insurance_totals table
        Schema::table('commission_insurance_totals', function (Blueprint $table) {
            $table->decimal('active_api', 15, 2)->default(0.0)->change();
            $table->decimal('active_charged', 15, 2)->default(0.0)->change();
            $table->decimal('commission_receivable', 15, 2)->default(0.0)->change();
            $table->decimal('bonus_receivable', 15, 2)->default(0.0)->change();
            $table->decimal('cancelled_api', 15, 2)->default(0.0)->change();
            $table->decimal('cancelled_charged', 15, 2)->default(0.0)->change();
            $table->decimal('commission_refund', 15, 2)->default(0.0)->change();
            $table->decimal('bonus_refund', 15, 2)->default(0.0)->change();
        });

        // Fix commission_policies table
        Schema::table('commission_policies', function (Blueprint $table) {
            $table->decimal('total_api', 15, 2)->change();
            $table->decimal('total_commission', 15, 2)->change();
            $table->decimal('charged_base_ammount', 15, 2)->change();
            $table->decimal('base_api', 15, 2)->change();
            $table->decimal('base_commission', 15, 2)->change();
            $table->decimal('charged_complementary_ammount', 15, 2)->change();
            $table->decimal('complementary_api', 15, 2)->change();
            $table->decimal('complementary_commission', 15, 2)->change();
        });

        // Fix commission_funding_totals table
        Schema::table('commission_funding_totals', function (Blueprint $table) {
            $table->decimal('total_deed_amount', 15, 2)->default(0.0)->change();
            $table->decimal('commission_receivable', 15, 2)->default(0.0)->change();
            $table->decimal('royal_receivable', 15, 2)->default(0.0)->change();
        });

        // Fix commission_fundings table
        Schema::table('commission_fundings', function (Blueprint $table) {
            $table->decimal('deed_amount', 15, 2)->change();
            $table->decimal('commission_rate', 15, 4)->change(); // keep 4 for rate precision
            $table->decimal('commission', 15, 2)->change();
        });
    }

    public function down(): void
    {
        Schema::table('commissions', function (Blueprint $table) {
            $table->decimal('total_api', 10, 4)->default(0.0)->change();
            $table->decimal('gross_commission', 10, 4)->default(0.0)->change();
            $table->decimal('retention_fund', 10, 4)->default(0.0)->change();
            $table->decimal('net_amount', 10, 4)->default(0.0)->change();
            $table->decimal('commission_refund_total', 10, 4)->default(0.0)->change();
            $table->decimal('total_charged', 10, 4)->default(0.0)->change();
        });

        Schema::table('commission_insurance_totals', function (Blueprint $table) {
            $table->decimal('active_api', 10, 4)->default(0.0)->change();
            $table->decimal('active_charged', 10, 4)->default(0.0)->change();
            $table->decimal('commission_receivable', 10, 4)->default(0.0)->change();
            $table->decimal('bonus_receivable', 10, 4)->default(0.0)->change();
            $table->decimal('cancelled_api', 10, 4)->default(0.0)->change();
            $table->decimal('cancelled_charged', 10, 4)->default(0.0)->change();
            $table->decimal('commission_refund', 10, 4)->default(0.0)->change();
            $table->decimal('bonus_refund', 10, 4)->default(0.0)->change();
        });

        Schema::table('commission_policies', function (Blueprint $table) {
            $table->decimal('total_api', 10, 4)->change();
            $table->decimal('total_commission', 10, 4)->change();
            $table->decimal('charged_base_ammount', 10, 4)->change();
            $table->decimal('base_api', 10, 4)->change();
            $table->decimal('base_commission', 10, 4)->change();
            $table->decimal('charged_complementary_ammount', 10, 4)->change();
            $table->decimal('complementary_api', 10, 4)->change();
            $table->decimal('complementary_commission', 10, 4)->change();
        });

        Schema::table('commission_funding_totals', function (Blueprint $table) {
            $table->decimal('total_deed_amount', 10, 4)->default(0.0)->change();
            $table->decimal('commission_receivable', 10, 4)->default(0.0)->change();
            $table->decimal('royal_receivable', 10, 4)->default(0.0)->change();
        });

        Schema::table('commission_fundings', function (Blueprint $table) {
            $table->decimal('deed_amount', 10, 4)->change();
            $table->decimal('commission_rate', 10, 4)->change();
            $table->decimal('commission', 10, 4)->change();
        });
    }
};

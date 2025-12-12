<?php

use App\Models\Commission;
use App\Models\SalaryPayment;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            // Link commission receipts
            $table->unsignedBigInteger('commission_id')->nullable()->after('proposal_id');
            $table->foreign('commission_id')->references('id')->on('commissions')->onDelete('cascade');
            
            // Link salary receipts
            $table->unsignedBigInteger('salary_payment_id')->nullable()->after('commission_id');
            $table->foreign('salary_payment_id')->references('id')->on('salary_payments')->onDelete('cascade');
            
            // Add index for performance
            $table->index('commission_id');
            $table->index('salary_payment_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropIndex(['commission_id']);
            $table->dropIndex(['salary_payment_id']);
            $table->dropForeign(['commission_id']);
            $table->dropForeign(['salary_payment_id']);
            $table->dropColumn([
                'commission_id',
                'salary_payment_id'
            ]);
        });
    }
};

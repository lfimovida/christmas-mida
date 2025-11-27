<?php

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
        Schema::table('funding_proposals', function (Blueprint $table) {
            $table->string('financing_type')->nullable()->after('requested_capital');
            $table->text('notes')->nullable()->after('financing_type');
            $table->decimal('down_payment', 10, 4)->nullable()->after('notes');
            $table->decimal('loan_capital', 10, 4)->nullable()->after('down_payment');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('funding_proposals', function (Blueprint $table) {
            $table->dropColumn(['financing_type', 'notes', 'down_payment', 'loan_capital']);
        });
    }
};

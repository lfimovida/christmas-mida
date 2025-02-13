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
        Schema::table('payment_splittings', function (Blueprint $table) {
            if (!Schema::hasColumn('payment_splittings', 'rv_code')) {
                $table->integer('rv_code')->nullable();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payment_splittings', function (Blueprint $table) {
            $table->dropColumn('rv_code');
        });
    }
};

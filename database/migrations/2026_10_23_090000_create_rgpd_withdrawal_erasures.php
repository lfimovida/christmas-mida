<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rgpd_withdrawal_erasures', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->unsignedBigInteger('proposal_id')->primary();
            $table->unsignedBigInteger('consent_id');
            // Technical discovery IDs survive anonymisation and source deletion.
            $table->longText('mida_plan');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamps();
        });
        Schema::table('mida_process_lifecycles', function (Blueprint $table) {
            $table->unsignedInteger('erasure_attempts')->default(0);
        });
    }

    public function down(): void
    {
        if (DB::table('rgpd_withdrawal_erasures')->exists()) {
            throw new RuntimeException('Complete pending RGPD withdrawals before schema rollback.');
        }
        Schema::dropIfExists('rgpd_withdrawal_erasures');
        Schema::table('mida_process_lifecycles', function (Blueprint $table) {
            $table->dropColumn('erasure_attempts');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposal_rgpd_consents', function (Blueprint $table) {
            $table->string('client_nif', 20)->nullable()->after('client_name');
            $table->string('client_phone', 30)->nullable()->after('client_nif');
        });
    }

    public function down(): void
    {
        Schema::table('proposal_rgpd_consents', function (Blueprint $table) {
            $table->dropColumn(['client_nif', 'client_phone']);
        });
    }
};

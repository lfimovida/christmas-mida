<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mida_dre_documents', function (Blueprint $table) {
            $table->string('representation_type', 32)->default('DRE_PDF')->after('origin_institution');
        });
    }

    public function down(): void
    {
        Schema::table('mida_dre_documents', function (Blueprint $table) {
            $table->dropColumn('representation_type');
        });
    }
};

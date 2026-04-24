<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('policyholders', function (Blueprint $table) {
            $table->boolean('resides_in_portugal')->default(true)->after('zip_code');
            $table->string('residence_country', 100)->nullable()->after('resides_in_portugal');
        });

        Schema::table('insured_people', function (Blueprint $table) {
            $table->boolean('resides_in_portugal')->default(true)->after('zip_code');
            $table->string('residence_country', 100)->nullable()->after('resides_in_portugal');
        });
    }

    public function down(): void
    {
        Schema::table('policyholders', function (Blueprint $table) {
            $table->dropColumn(['resides_in_portugal', 'residence_country']);
        });

        Schema::table('insured_people', function (Blueprint $table) {
            $table->dropColumn(['resides_in_portugal', 'residence_country']);
        });
    }
};

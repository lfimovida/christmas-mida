<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('policyholders', function (Blueprint $table) {
            $table->string('entity_type', 20)->default('singular')->after('id');
        });

        Schema::table('policyholders', function (Blueprint $table) {
            $table->string('citizen_card')->nullable()->change();
            $table->string('birth_date')->nullable()->change();
            $table->string('citizenship')->nullable()->change();
            $table->string('marital_status')->nullable()->change();
            $table->string('profession')->nullable()->change();
            $table->string('weight')->nullable()->change();
            $table->string('height')->nullable()->change();
            $table->text('health_issues')->nullable()->change();
        });

        Schema::table('policyholders', function (Blueprint $table) {
            $table->dropForeign(['gender_id']);
            $table->unsignedBigInteger('gender_id')->nullable()->change();
            $table->foreign('gender_id')->references('id')->on('genders')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::table('policyholders', function (Blueprint $table) {
            $table->dropForeign(['gender_id']);
            $table->unsignedBigInteger('gender_id')->nullable(false)->change();
            $table->foreign('gender_id')->references('id')->on('genders')->onDelete('cascade');
        });

        Schema::table('policyholders', function (Blueprint $table) {
            $table->string('citizen_card')->nullable(false)->change();
            $table->string('birth_date')->nullable(false)->change();
            $table->string('citizenship')->nullable(false)->change();
            $table->string('marital_status')->nullable(false)->change();
            $table->string('profession')->nullable(false)->change();
            $table->string('weight')->nullable(false)->change();
            $table->string('height')->nullable(false)->change();
            $table->text('health_issues')->nullable(false)->change();
        });

        Schema::table('policyholders', function (Blueprint $table) {
            $table->dropColumn('entity_type');
        });
    }
};

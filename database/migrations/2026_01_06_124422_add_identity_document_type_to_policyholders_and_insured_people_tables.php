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
        // Add identity_document_type to policyholders table
        Schema::table('policyholders', function (Blueprint $table) {
            $table->string('identity_document_type')->nullable()->default('cc')->after('citizen_card');
        });

        // Add identity_document_type to insured_people table
        Schema::table('insured_people', function (Blueprint $table) {
            $table->string('identity_document_type')->nullable()->default('cc')->after('citizen_card');
        });

        // Make citizen_card_expiration nullable in policyholders (for non-CC documents)
        Schema::table('policyholders', function (Blueprint $table) {
            $table->string('citizen_card_expiration')->nullable()->change();
        });

        // Make citizen_card_expiration nullable in insured_people (for non-CC documents)
        Schema::table('insured_people', function (Blueprint $table) {
            $table->string('citizen_card_expiration')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Remove identity_document_type from policyholders
        Schema::table('policyholders', function (Blueprint $table) {
            $table->dropColumn('identity_document_type');
        });

        // Remove identity_document_type from insured_people
        Schema::table('insured_people', function (Blueprint $table) {
            $table->dropColumn('identity_document_type');
        });

        // Revert citizen_card_expiration to not nullable (if needed)
        // Note: This might fail if there are null values, so we'll leave it nullable
        // Schema::table('policyholders', function (Blueprint $table) {
        //     $table->string('citizen_card_expiration')->nullable(false)->change();
        // });
        // Schema::table('insured_people', function (Blueprint $table) {
        //     $table->string('citizen_card_expiration')->nullable(false)->change();
        // });
    }
};

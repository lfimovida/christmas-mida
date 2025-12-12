<?php

use App\Models\Policyholder;
use App\Models\InsuredPerson;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            // Add titular fields for insurance proposals
            $table->foreignId('policyholder_id')->nullable()->after('account_holder_id')->constrained('policyholders')->onDelete('cascade');
            $table->foreignId('insured_person_id')->nullable()->after('policyholder_id')->constrained('insured_people')->onDelete('cascade');
            
            // Add sensitive document flag and encryption flag
            $table->boolean('is_sensitive')->default(false)->after('document_type');
            $table->boolean('encrypted')->default(false)->after('is_sensitive');
            
            // Add CC side field (front/back) for CC documents
            $table->string('cc_side')->nullable()->after('encrypted'); // 'front' or 'back'
            
            // Add index for performance
            $table->index('is_sensitive');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropIndex(['is_sensitive']);
            $table->dropForeign(['policyholder_id']);
            $table->dropForeign(['insured_person_id']);
            $table->dropColumn([
                'policyholder_id',
                'insured_person_id',
                'is_sensitive',
                'encrypted',
                'cc_side'
            ]);
        });
    }
};

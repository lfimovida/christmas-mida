<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insured_people', function (Blueprint $table) {
            $table->foreignId('family_relationship_id')
                ->nullable()
                ->after('health_issues')
                ->constrained('family_relationships')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('insured_people', function (Blueprint $table) {
            $table->dropConstrainedForeignId('family_relationship_id');
        });
    }
};

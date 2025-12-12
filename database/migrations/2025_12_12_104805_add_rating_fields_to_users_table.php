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
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'rating')) {
                $table->decimal('rating', 3, 1)->nullable()->after('phone_number');
            }
            if (!Schema::hasColumn('users', 'max_rating')) {
                $table->integer('max_rating')->nullable()->default(6)->after('rating');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['rating', 'max_rating']);
        });
    }
};

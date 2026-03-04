<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'pdeads_eligible_at')) {
            Schema::table('users', function (Blueprint $table) {
                $table->timestamp('pdeads_eligible_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'pdeads_eligible_at')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('pdeads_eligible_at');
            });
        }
    }
};

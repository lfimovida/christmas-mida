<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('commission_team_overrides')) {
            Schema::create('commission_team_overrides', function (Blueprint $table) {
                $table->id();
                $table->foreignId('commission_id')->constrained('commissions')->cascadeOnDelete();
                $table->foreignId('member_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('member_name');
                $table->string('member_role');
                $table->decimal('base_amount', 15, 2)->default(0);
                $table->decimal('override_rate', 15, 4)->default(0);
                $table->decimal('override_amount', 15, 2)->default(0);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_team_overrides');
    }
};

<?php

use App\Models\User;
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
        Schema::create('performance_analyses', function (Blueprint $table) {
            $table->id();
            $table->decimal('api', 10, 4);
            $table->integer('rgpds');
            $table->boolean('personal')->default(false);
            $table->boolean('team')->default(false);
            $table->foreignIdFor(User::class)->constrained('users')->onDelete('cascade');
            $table->date('created_date');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('performance_analyses');
    }
};

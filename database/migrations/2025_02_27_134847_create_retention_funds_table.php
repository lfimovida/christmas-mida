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
        if (! Schema::hasTable('retention_funds')) {
            Schema::create('retention_funds', function (Blueprint $table) {
                $table->id();
                $table->foreignIdFor(User::class)->constrained()->onDelete('cascade');
                $table->decimal('amount',  10, 4);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('retention_funds');
    }
};

<?php

use App\Models\Commission;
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
        if (! Schema::hasTable('commission_fundings')) {
            Schema::create('commission_fundings', function (Blueprint $table) {
                $table->id();
                $table->foreignIdFor(Commission::class)->constrained()->onDelete('cascade');
                $table->enum('type', ['T', 'P',]); // Team (T), Personal (P)
                $table->string('number');
                $table->date('deed_date');
                $table->decimal('deed_amount', 10, 4);
                $table->decimal('commission_rate', 10, 4);
                $table->decimal('commission', 10, 4);
                $table->foreignIdFor(User::class)->constrained()->onDelete('cascade');
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('commission_fundings');
    }
};

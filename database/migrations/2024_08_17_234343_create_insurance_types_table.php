<?php

use App\Models\BusinessSector;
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
        if (! Schema::hasTable('insurance_types')) {
            Schema::create('insurance_types', function (Blueprint $table) {
                $table->id();
                $table->foreignIdFor(BusinessSector::class)->constrained()->onDelete('cascade');
                $table->string('name')->unique();
                $table->string('slug')->unique();
                $table->string('rv_code')->unique();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('insurance_types');
    }
};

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
        if (! Schema::hasTable('houses')) {
            Schema::create('houses', function (Blueprint $table) {
                $table->id();
                $table->string('title')->nullable();
                $table->enum('listing_type', ['buy', 'rent']);
                $table->string('location');
                $table->string('city');
                $table->string('district')->nullable();
                $table->string('property_type');
                $table->decimal('price', 12, 2);
                $table->integer('bedrooms');
                $table->integer('bathrooms');
                $table->decimal('area', 8, 2);
                $table->decimal('lot_size', 8, 2)->nullable();
                $table->integer('year_built')->nullable();
                $table->string('energy_rating', 1)->nullable();
                $table->text('description')->nullable();
                $table->text('location_description')->nullable();
                $table->boolean('is_highlighted')->default(false);
                $table->string('highlight_message')->nullable();
                $table->boolean('is_active')->default(true);
                $table->foreignId('agent_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('agent_photo')->nullable();
                $table->string('agent_name')->nullable();
                $table->decimal('agent_rating', 3, 1)->nullable();
                $table->integer('agent_max_rating')->default(6);
                $table->decimal('latitude', 10, 8)->nullable();
                $table->decimal('longitude', 11, 8)->nullable();
                $table->timestamps();
                $table->softDeletes();
            
                $table->index('listing_type');
                $table->index('city');
                $table->index('property_type');
                $table->index('is_active');
                $table->index('is_highlighted');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('houses');
    }
};

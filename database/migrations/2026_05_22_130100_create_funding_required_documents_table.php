<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('funding_required_documents', function (Blueprint $table) {
            $table->id();
            $table->string('financing_type');
            $table->unsignedInteger('order')->default(0);
            $table->string('title');
            $table->string('subtitle')->nullable();
            $table->boolean('is_required')->default(true);
            $table->boolean('is_per_holder')->default(true);
            $table->timestamps();

            $table->index(['financing_type', 'order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('funding_required_documents');
    }
};

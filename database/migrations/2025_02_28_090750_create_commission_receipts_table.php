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
        if (! Schema::hasTable('commission_receipts')) {
            Schema::create('commission_receipts', function (Blueprint $table) {
                $table->id();
                $table->foreignIdFor(Commission::class)->constrained()->onDelete('cascade');
                $table->foreignIdFor(User::class)->constrained()->onDelete('cascade');
                $table->string('file_name');
                $table->string('path');
                $table->string('bucket');
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('commission_receipts');
    }
};

<?php

use App\Models\Proposal;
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
        if (! Schema::hasTable('fundings')) {
            Schema::create('fundings', function (Blueprint $table) {
                $table->id();
                $table->string("number");
                $table->date('deed_date');
                $table->decimal('deed_amount', 10, 4);
                $table->foreignIdFor(User::class)->nullable()->constrained()->onDelete('set null');
                $table->foreignIdFor(Proposal::class)->nullable()->constrained()->onDelete('cascade');
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('fundings');
    }
};

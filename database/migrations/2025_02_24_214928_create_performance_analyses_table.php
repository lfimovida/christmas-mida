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
        // NOTE: if the table already exists (update migration ran first on legacy DBs),
        // skip creation so existing data is preserved.
        if (Schema::hasTable('performance_analyses')) {
            return;
        }

        Schema::create('performance_analyses', function (Blueprint $table) {
            $table->id();
            $table->decimal('credits', 10, 2)->default(0);
            $table->decimal('api', 10, 4);
            $table->integer('year');
            $table->integer('month');
            $table->integer('rgpds');
            $table->integer('recruitment')->default(0);
            $table->boolean('personal')->default(false);
            $table->boolean('team')->default(false);
            $table->timestamp('submitted_at')->nullable();
            $table->foreignIdFor(User::class)->constrained('users')->onDelete('cascade');
            $table->text('challenges')->nullable();
            $table->text('improvements')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'year', 'month'], 'unique_user_month_year');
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

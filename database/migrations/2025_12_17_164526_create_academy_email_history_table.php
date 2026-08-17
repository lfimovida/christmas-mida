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
        if (! Schema::hasTable('academy_email_history')) {
            Schema::create('academy_email_history', function (Blueprint $table) {
                $table->id();
                $table->foreignId('candidate_id')->constrained('academy_candidates')->onDelete('cascade');
                $table->enum('email_type', ['1st_email', '2nd_email', 'refusal', 'welcome', 'training_start']);
                $table->timestamp('sent_at');
                $table->foreignId('sent_by')->nullable()->constrained('users')->onDelete('set null');
                $table->timestamps();
            
                $table->index('candidate_id');
                $table->index('email_type');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('academy_email_history');
    }
};

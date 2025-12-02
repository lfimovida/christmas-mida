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
        Schema::table('process_notes', function (Blueprint $table) {
            // Check if user_id column doesn't exist before adding it
            if (!Schema::hasColumn('process_notes', 'user_id')) {
                $table->foreignIdFor(User::class)->after('proposal_id')->constrained()->onDelete('cascade');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('process_notes', function (Blueprint $table) {
            if (Schema::hasColumn('process_notes', 'user_id')) {
                $table->dropForeign(['user_id']);
                $table->dropColumn('user_id');
            }
        });
    }
};

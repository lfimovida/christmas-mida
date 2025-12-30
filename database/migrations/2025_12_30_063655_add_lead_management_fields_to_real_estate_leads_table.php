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
        Schema::table('real_estate_leads', function (Blueprint $table) {
            $table->string('name')->nullable()->after('agent_id');
            $table->string('email')->nullable()->after('name');
            $table->string('phone')->nullable()->after('email');
            $table->date('inquiry_date')->nullable()->after('phone');
            $table->enum('status', ['interested', 'viewing', 'offer', 'closed', 'lost'])->default('interested')->after('inquiry_date');
            $table->text('notes')->nullable()->after('status');
            $table->date('follow_up_date')->nullable()->after('notes');
            
            $table->index('status');
            $table->index('inquiry_date');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('real_estate_leads', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropIndex(['inquiry_date']);
            $table->dropColumn(['name', 'email', 'phone', 'inquiry_date', 'status', 'notes', 'follow_up_date']);
        });
    }
};

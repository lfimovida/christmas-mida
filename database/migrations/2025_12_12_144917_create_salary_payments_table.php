<?php

use App\Models\Document;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasTable('salary_payments')) {
            Schema::create('salary_payments', function (Blueprint $table) {
                $table->id();
            
                // The Interno receiving payment
                $table->foreignIdFor(User::class)->constrained()->onDelete('cascade');
            
                // Month and year
                $table->integer('month'); // 1-12
                $table->integer('year');
            
                // Amount (REQUIRED for cost calculation)
                $table->decimal('amount', 10, 4);
            
                // Link to encrypted document
                $table->foreignIdFor(Document::class, 'document_id')->nullable()->constrained()->onDelete('set null');
            
                // Payment status
                $table->boolean('is_paid')->default(false);
                $table->timestamp('paid_at')->nullable();
                $table->foreignId('paid_by')->nullable()->constrained('users')->onDelete('set null');
            
                // Who created the record
                $table->foreignId('created_by')->constrained('users')->onDelete('cascade');
            
                // Optional notes
                $table->text('notes')->nullable();
            
                $table->timestamps();
            
                // Unique constraint: one salary per person per month
                $table->unique(['user_id', 'month', 'year']);
            
                // Indexes for performance
                $table->index(['year', 'month']);
                $table->index('is_paid');
            });
        }
        
        // Ensure table uses InnoDB engine (required for foreign keys)
        // Some MySQL configurations default to MyISAM
        try {
            $databaseName = DB::getDatabaseName();
            $engine = DB::selectOne(
                "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'salary_payments'",
                [$databaseName]
            );
            
            if ($engine && $engine->ENGINE !== 'InnoDB') {
                DB::statement('ALTER TABLE `salary_payments` ENGINE=InnoDB');
            }
        } catch (\Exception $e) {
            // If we can't check/fix engine, log and continue
            // The foreign keys will fail with a clear error if engine is wrong
            Log::warning('Could not verify/convert salary_payments table engine: ' . $e->getMessage());
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('salary_payments');
    }
};

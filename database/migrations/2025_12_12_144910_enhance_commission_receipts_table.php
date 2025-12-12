<?php

use App\Models\Document;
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
        // Check and add document_id
        if (!Schema::hasColumn('commission_receipts', 'document_id')) {
            Schema::table('commission_receipts', function (Blueprint $table) {
                $table->foreignId('document_id')->nullable()->after('id')->constrained('documents')->onDelete('set null');
            });
        }
        
        // Check and add is_paid
        if (!Schema::hasColumn('commission_receipts', 'is_paid')) {
            Schema::table('commission_receipts', function (Blueprint $table) {
                $table->boolean('is_paid')->default(false)->after('bucket');
            });
        }
        
        // Check and add paid_at
        if (!Schema::hasColumn('commission_receipts', 'paid_at')) {
            Schema::table('commission_receipts', function (Blueprint $table) {
                $table->timestamp('paid_at')->nullable()->after('is_paid');
            });
        }
        
        // Check and add paid_by
        if (!Schema::hasColumn('commission_receipts', 'paid_by')) {
            Schema::table('commission_receipts', function (Blueprint $table) {
                $table->foreignId('paid_by')->nullable()->after('paid_at')->constrained('users')->onDelete('set null');
            });
        }
        
        // Add index if is_paid column exists
        if (Schema::hasColumn('commission_receipts', 'is_paid')) {
            try {
                Schema::table('commission_receipts', function (Blueprint $table) {
                    $table->index('is_paid', 'commission_receipts_is_paid_index');
                });
            } catch (\Exception $e) {
                // Index might already exist, ignore
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('commission_receipts', function (Blueprint $table) {
            $table->dropIndex(['is_paid']);
            $table->dropForeign(['document_id']);
            $table->dropForeign(['paid_by']);
            $table->dropColumn([
                'document_id',
                'is_paid',
                'paid_at',
                'paid_by'
            ]);
        });
    }
};

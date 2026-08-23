<?php

use App\Models\Commission;
use App\Models\SalaryPayment;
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
        // Ensure tables use InnoDB engine (required for foreign keys)
        $databaseName = DB::getDatabaseName();
        try {
            $documentsEngine = DB::selectOne(
                "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'documents'",
                [$databaseName]
            );
            $salaryPaymentsEngine = DB::selectOne(
                "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'salary_payments'",
                [$databaseName]
            );
            $commissionsEngine = DB::selectOne(
                "SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'commissions'",
                [$databaseName]
            );
            
            // Convert to InnoDB if using MyISAM
            if ($documentsEngine && $documentsEngine->ENGINE !== 'InnoDB') {
                DB::statement('ALTER TABLE `documents` ENGINE=InnoDB');
            }
            if ($salaryPaymentsEngine && $salaryPaymentsEngine->ENGINE !== 'InnoDB') {
                DB::statement('ALTER TABLE `salary_payments` ENGINE=InnoDB');
            }
            if ($commissionsEngine && $commissionsEngine->ENGINE !== 'InnoDB') {
                DB::statement('ALTER TABLE `commissions` ENGINE=InnoDB');
            }
        } catch (\Exception $e) {
            // If we can't check/fix engine, continue and let the foreign key creation attempt fail with a clear error
            Log::warning('Could not verify/convert table engines: ' . $e->getMessage());
        }
        
        Schema::table('documents', function (Blueprint $table) {
            // Link commission receipts
            $table->foreignIdFor(Commission::class)->nullable()->after('proposal_id')->constrained()->onDelete('cascade');
            
            // Link salary receipts
            $table->foreignIdFor(SalaryPayment::class)->nullable()->after('commission_id')->constrained()->onDelete('cascade');
            
            // Add index for performance
            $table->index('commission_id');
            $table->index('salary_payment_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Drop the foreign keys BEFORE their backing indexes: the commission_id /
        // salary_payment_id FKs are backed by the indexes created here, so InnoDB
        // refuses to drop those indexes while the FKs exist (errno 1553). (LF-100114.)
        // NOTE: down() is unguarded (unlike a hasColumn-guarded up() would be) —
        // it assumes up() ran fully, which holds for the rollback-only cycle it
        // targets.
        Schema::table('documents', function (Blueprint $table) {
            $table->dropForeign(['commission_id']);
            $table->dropForeign(['salary_payment_id']);
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->dropIndex(['commission_id']);
            $table->dropIndex(['salary_payment_id']);
            $table->dropColumn([
                'commission_id',
                'salary_payment_id'
            ]);
        });
    }
};

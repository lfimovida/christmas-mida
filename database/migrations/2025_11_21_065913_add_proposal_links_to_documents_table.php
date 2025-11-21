<?php

use App\Models\AccountHolder;
use App\Models\Proposal;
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
        Schema::table('documents', function (Blueprint $table) {
            $table->foreignIdFor(Proposal::class)->nullable()->constrained()->onDelete('cascade')->after('id');
            $table->foreignIdFor(AccountHolder::class)->nullable()->constrained()->onDelete('cascade')->after('proposal_id');
            $table->string('document_type')->nullable()->after('account_holder_id'); // e.g., "identity", "income", "other"
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropForeign(['proposal_id']);
            $table->dropForeign(['account_holder_id']);
            $table->dropColumn(['proposal_id', 'account_holder_id', 'document_type']);
        });
    }
};

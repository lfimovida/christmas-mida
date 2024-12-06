<?php

use App\Models\CommissionType;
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
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'birth_date')) {
                $table->date('birth_date')->nullable();
            }

            if (!Schema::hasColumn('users', 'phone_number')) {
                $table->string('phone_number')->nullable();
            }
            if (!Schema::hasColumn('users', 'iban')) {
                $table->string('iban')->nullable();
            }
            if (!Schema::hasColumn('users', 'taxpayer_number')) {
                $table->string('taxpayer_number')->nullable();
            }

            if (!Schema::hasColumn('users', 'supervisor_id')) {
                $table->foreignIdFor(User::class, 'supervisor_id')->nullable()->constrained('users')->onDelete('set null');
            }

            if (!Schema::hasColumn('users', 'entry_responsible_id')) {
                $table->foreignIdFor(User::class, 'entry_responsible_id')->nullable()->constrained('users')->onDelete('set null');
            }

            if (!Schema::hasColumn('users', 'commission_type_id')) {
                $table->foreignIdFor(CommissionType::class)->nullable()->constrained('commission_types')->onDelete('set null');
            }

            if (!Schema::hasColumn('users', 'wallet_locked')) {
                $table->boolean('wallet_locked')->nullable();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('birth_date');
            $table->dropColumn('phone_number');
            $table->dropColumn('iban');
            $table->dropColumn('taxpayer_number');
            $table->dropForeign(['supervisor_id']);
            $table->dropColumn('supervisor_id');
            $table->dropForeign(['entry_responsible_id']);
            $table->dropColumn('entry_responsible_id');
            $table->dropForeign(['commission_type_id']);
            $table->dropColumn('commission_type_id');
            $table->dropColumn('wallet_locked');
        });
    }
};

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
                // Using foreignIdFor to create the foreign key
                $table->foreignIdFor(User::class, 'supervisor_id')->nullable()->constrained('users')->onDelete('set null');
            }

            if (!Schema::hasColumn('users', 'supervisor_id')) {
                // Using foreignIdFor to create the foreign key
                $table->foreignIdFor(CommissionType::class)->nullable()->constrained('users')->onDelete('set null');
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
            $table->dropForeign(['supervisor_id']); // Remove the foreign key
            $table->dropColumn('supervisor_id');    // Remove the supervisor_id column
        });
    }
};

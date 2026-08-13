<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Bank contact emails, so the Gestora de Crédito can send the process
     * documents to the banks. Seeded with the default banks (empty emails —
     * they get filled in on the process page and persist for next time).
     */
    public function up(): void
    {
        if (! Schema::hasTable('bank_contacts')) {
            Schema::create('bank_contacts', function (Blueprint $table) {
                $table->id();
                $table->string('bank_name')->unique();
                $table->string('email')->nullable();
                $table->timestamps();
            });
        }

        $now = now();
        $defaults = ['CGD', 'BPI', 'SANTANDER', 'UCI', 'CA', 'BANKINTER'];
        // insertOrIgnore: idempotent on replay after dump/restore drift —
        // the unique `bank_name` column detects existing rows
        DB::table('bank_contacts')->insertOrIgnore(array_map(fn ($name) => [
            'bank_name'  => $name,
            'email'      => null,
            'created_at' => $now,
            'updated_at' => $now,
        ], $defaults));
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_contacts');
    }
};

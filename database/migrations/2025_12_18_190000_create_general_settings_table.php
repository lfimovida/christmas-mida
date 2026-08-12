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
        if (! Schema::hasTable('general_settings')) {
            Schema::create('general_settings', function (Blueprint $table) {
                $table->id();
                $table->string('key')->unique();
                $table->text('value')->nullable();
                $table->string('type')->default('string'); // string, boolean, integer, json
                $table->string('description')->nullable();
                $table->timestamps();
            });
        }

        // Insert default settings (insertOrIgnore: idempotent on replay after
        // dump/restore drift — the unique `key` column detects existing rows)
        DB::table('general_settings')->insertOrIgnore([
            [
                'key' => 'cc_upload_mandatory',
                'value' => 'true',
                'type' => 'boolean',
                'description' => 'Define se o upload do CC é obrigatório nas propostas',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('general_settings');
    }
};


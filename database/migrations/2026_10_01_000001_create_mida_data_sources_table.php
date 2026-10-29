<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('mida_data_sources', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('type');
            $table->boolean('enabled')->default(true);
            $table->json('configuration')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->string('status')->default('never_run');
            $table->string('last_error', 500)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        $now = now();
        DB::table('mida_data_sources')->insertOrIgnore([
            ['key' => 'dre', 'name' => 'Diário da República', 'type' => 'dre', 'enabled' => true, 'status' => 'never_run', 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'impic', 'name' => 'IMPIC', 'type' => 'impic', 'enabled' => true, 'status' => 'never_run', 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('mida_data_sources');
    }
};

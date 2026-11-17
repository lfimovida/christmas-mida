<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Financial history is transactional; never add foreign keys to MIDA tables.
        Schema::create('mida_finance_imports', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->char('file_hash', 64)->unique();
            $table->string('source', 255);
            $table->unsignedInteger('schema_version');
            $table->json('document');
            $table->timestamp('created_at')->useCurrent();
        });
        Schema::create('mida_finance_records', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->unsignedBigInteger('import_id');
            $table->char('identity_hash', 64)->index();
            $table->unsignedInteger('version');
            $table->char('payload_hash', 64);
            $table->string('kind', 20);
            $table->string('provider', 80);
            $table->string('account', 80);
            $table->string('service', 80);
            $table->string('external_id', 120);
            $table->string('from', 32);
            $table->string('until', 32);
            $table->char('currency', 3)->nullable();
            $table->json('payload');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['identity_hash', 'version'], 'mida_finance_record_version');
        });
        Schema::create('mida_finance_reconciliations', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->char('input_hash', 64)->unique();
            $table->string('from', 32);
            $table->string('until', 32);
            $table->json('result');
            $table->timestamp('created_at')->useCurrent();
        });
        Schema::create('mida_finance_alerts', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->char('event_hash', 64)->unique();
            $table->char('input_hash', 64);
            $table->char('limit_identity', 64);
            $table->unsignedInteger('limit_version');
            $table->string('from', 32);
            $table->string('until', 32);
            $table->char('currency', 3);
            $table->string('basis', 20);
            $table->string('status', 20);
            $table->json('evaluation');
            $table->string('delivery', 20)->default('disabled');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        foreach (['alerts', 'reconciliations', 'records', 'imports'] as $name) {
            Schema::dropIfExists('mida_finance_'.$name);
        }
    }
};

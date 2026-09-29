<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The property documents are asked from the owner by link, like credit asks
 * its clients (Ricardo, 23/09/2026). Before, «Requisição de Documentos do
 * Imóvel» emailed nobody and only the consultant could upload.
 *
 * Its own table, like the listing-contract requests: a request can be sent
 * more than once, and the series is the trail. What the owner sends lives in
 * `documents` (review_status pending → approved/rejected by the consultant);
 * this table only holds the link.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('real_estate_property_docs_requests')) {
            return;
        }

        // Short explicit index names: MySQL cuts identifiers at 64 characters.
        Schema::create('real_estate_property_docs_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('real_estate_process_id');
            $table->unsignedBigInteger('consultant_id')->nullable();

            $table->string('token', 64)->unique();
            // Null means the email did not go out — the detail says so.
            $table->timestamp('sent_at')->nullable();

            $table->timestamp('superseded_at')->nullable();

            $table->timestamps();

            $table->index('real_estate_process_id', 'repdr_process_idx');
            $table->index(['real_estate_process_id', 'superseded_at'], 'repdr_process_superseded_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('real_estate_property_docs_requests');
    }
};

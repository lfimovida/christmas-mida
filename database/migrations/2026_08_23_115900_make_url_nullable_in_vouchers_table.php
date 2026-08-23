<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100075 — a vale no longer has a web-served URL.
 *
 * The column used to hold asset('storage/vouchers/…'), which is exactly the
 * unauthenticated link this work removes; file-backed rows now store null and
 * the payload emits the authenticated vouchers.download route instead. The same
 * change was made to documents.url back when CC documents went private.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            $table->string('url')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            $table->string('url')->nullable(false)->change();
        });
    }
};

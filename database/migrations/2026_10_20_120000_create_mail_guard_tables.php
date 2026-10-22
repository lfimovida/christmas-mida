<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100521 — the mail login guard and the mail breaker in tables of their
 * own (App\Support\MailGuardStore), so that `cache:clear` at container start
 * no longer resets the protection against the mail host's IP ban. Same shape
 * as Laravel's cache tables. Keys carry the mail host and sha256 hashes of
 * usernames; values carry times, random ids and pool names: no addresses.
 * InnoDB on purpose (dev has MyISAM tables from the prod dump).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_guard_state', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration')->index();
        });

        Schema::create('mail_guard_locks', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->string('key')->primary();
            $table->string('owner');
            $table->integer('expiration')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_guard_locks');
        Schema::dropIfExists('mail_guard_state');
    }
};

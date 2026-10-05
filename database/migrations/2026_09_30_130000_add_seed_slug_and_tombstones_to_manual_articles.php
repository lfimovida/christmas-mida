<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LF-100441. O ManualArticlesSeeder corre em cada arranque e fazia
 * firstOrCreate pelo slug. Por isso:
 *  - um artigo da matriz apagado em /admin/manual voltava a ser criado;
 *  - um artigo renomeado deixava o slug antigo livre, e nascia lá uma cópia.
 * Com imagem commitada, o ContentSeeder ainda publicava a cópia.
 *
 * Esta migração acrescenta:
 *  - `seed_slug`: o slug com que o seed criou o artigo, e que um rename não
 *    muda. Os seeders passam a procurar por ele;
 *  - `manual_article_tombstones`: o seed_slug de cada artigo da matriz que o
 *    admin apagou. O seeder não volta a criá-lo.
 *
 * Preenchimento inicial: seed_slug = slug nos artigos que o seed criou. Os
 * seeders nunca gravam created_by; o store do admin grava-o sempre.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('manual_articles', 'seed_slug')) {
            Schema::table('manual_articles', function (Blueprint $table) {
                $table->string('seed_slug')->nullable()->unique()->after('slug');
            });
        }

        if (! Schema::hasTable('manual_article_tombstones')) {
            Schema::create('manual_article_tombstones', function (Blueprint $table) {
                $table->id();
                $table->string('seed_slug')->unique();
                // Sem FK de propósito: apagar o utilizador não pode ressuscitar o artigo.
                $table->unsignedBigInteger('deleted_by')->nullable();
                $table->timestamps();
            });
        }

        $this->backfill();
    }

    /** Público para o teste o exercitar sem DDL (que faria commit da transação do teste). */
    public function backfill(): void
    {
        DB::table('manual_articles')
            ->whereNull('created_by')
            ->whereNull('seed_slug')
            ->update(['seed_slug' => DB::raw('slug')]);
    }

    public function down(): void
    {
        Schema::dropIfExists('manual_article_tombstones');
        Schema::table('manual_articles', function (Blueprint $table) {
            $table->dropUnique(['seed_slug']);
            $table->dropColumn('seed_slug');
        });
    }
};

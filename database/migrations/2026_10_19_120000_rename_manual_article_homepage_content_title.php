<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * LF-1487 — the manual article «Conteúdo da Homepage» becomes «Conteúdo da
 * página inicial». ManualArticlesSeeder only creates articles (an existing one
 * keeps its title), so on DBs that already have it the title needs this step.
 *
 * Only the untouched seeded title is renamed: a title an admin already changed
 * stays.
 */
return new class extends Migration
{
    private const SLUG = 'conteudo-da-homepage';
    private const OLD = 'Conteúdo da Homepage';
    private const NEW = 'Conteúdo da página inicial';

    public function up(): void
    {
        DB::table('manual_articles')
            ->where('seed_slug', self::SLUG)
            ->where('title', self::OLD)
            ->update(['title' => self::NEW]);
    }

    public function down(): void
    {
        DB::table('manual_articles')
            ->where('seed_slug', self::SLUG)
            ->where('title', self::NEW)
            ->update(['title' => self::OLD]);
    }
};

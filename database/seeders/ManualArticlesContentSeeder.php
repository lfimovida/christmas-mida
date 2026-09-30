<?php

namespace Database\Seeders;

use App\Models\ManualArticle;
use App\Models\ManualImage;
use Illuminate\Database\Seeder;

/**
 * Fills in the manual article bodies + screenshots authored for the initial
 * release and publishes them. Bodies live as Markdown files in
 * database/seeders/manual/<slug>.md; the matching screenshot (if any) is a
 * committed asset at public/img/manual/<slug>.png referenced from the body.
 *
 * Idempotent: safe to run repeatedly (updates body/status, re-syncs the
 * primary image). Runs after ManualArticlesSeeder, which creates the stubs.
 * Never touches an article edited in /admin/manual (admin_edited_at) —
 * LF-100437.
 */
class ManualArticlesContentSeeder extends Seeder
{
    public function run(): void
    {
        $dir = database_path('seeders/manual');
        if (!is_dir($dir)) {
            return;
        }

        foreach (glob($dir . '/*.md') as $file) {
            $slug = basename($file, '.md');
            $body = file_get_contents($file);
            if (trim($body) === '') {
                continue;
            }

            // LF-100441: pelo slug do seed, que um rename no admin não muda.
            $article = ManualArticle::where('seed_slug', $slug)->first();
            if (!$article) {
                continue; // stub not present (seeder order / renamed card)
            }

            // LF-100437: este seeder corre em CADA arranque (docker/entrypoint.sh).
            // Um artigo editado em /admin/manual (admin_edited_at, que só o
            // controlador grava) é da L&F a partir daí: reescrevê-lo com o .md
            // apagava em silêncio, a cada deploy, o que a equipa escreveu em
            // produção.
            if ($article->admin_edited_at !== null) {
                continue;
            }

            // Articles with a committed screenshot document a real, live screen
            // and are published; those without one (features still "Em Breve",
            // unwired cards, access-gated screens) keep their body but stay in
            // draft until the team completes and publishes them in the editor.
            $png = public_path("img/manual/{$slug}.png");
            $hasImage = is_file($png);

            $article->update([
                'body' => $body,
                'status' => $hasImage ? 'published' : 'draft',
            ]);

            // Attach the primary screenshot if it is committed.
            if ($hasImage) {
                $url = "/img/manual/{$slug}.png";
                $exists = ManualImage::where('article_id', $article->id)
                    ->where('image_path', $url)->exists();
                if (!$exists) {
                    ManualImage::create([
                        'article_id' => $article->id,
                        'image_path' => $url,
                        'alt' => $article->title,
                        'order' => 0,
                    ]);
                }
            }
        }
    }
}

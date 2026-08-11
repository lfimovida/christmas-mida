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

            $article = ManualArticle::where('slug', $slug)->first();
            if (!$article) {
                continue; // stub not present (seeder order / renamed card)
            }

            $article->update([
                'body' => $body,
                'status' => 'published',
            ]);

            // Attach the primary screenshot if it is committed.
            $png = public_path("img/manual/{$slug}.png");
            if (is_file($png)) {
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

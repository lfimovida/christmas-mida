<?php

namespace App\Console\Commands;

use App\Models\News;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class GenerateNewsSlugs extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'news:generate-slugs';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Generate slugs for news items that don\'t have them';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $newsItems = News::whereNull('slug')->orWhere('slug', '')->get();
        
        if ($newsItems->isEmpty()) {
            $this->info('All news items already have slugs.');
            return 0;
        }

        $this->info("Found {$newsItems->count()} news items without slugs. Generating...");

        $bar = $this->output->createProgressBar($newsItems->count());
        $bar->start();

        foreach ($newsItems as $news) {
            $slug = Str::slug($news->title);
            $originalSlug = $slug;
            $counter = 1;
            
            while (News::where('slug', $slug)->where('id', '!=', $news->id)->exists()) {
                $slug = $originalSlug . '-' . $counter;
                $counter++;
            }
            
            $news->slug = $slug;
            $news->save();
            
            $bar->advance();
        }

        $bar->finish();
        $this->newLine();
        $this->info('Slugs generated successfully!');

        return 0;
    }
}

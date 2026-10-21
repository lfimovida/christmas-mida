<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class News extends Model
{
    use HasFactory;
    protected $table = 'news';
    protected $guarded = [];

    protected $fillable = [
        'title',
        'content',
        'excerpt',
        'image_url',
        'published',
        'is_public',
        'published_at',
        'author_id',
        'category_id',
        'slug',
        'comments',
        'likes',
        'views',
    ];

    protected $casts = [
        'published' => 'boolean',
        'is_public' => 'boolean',
        'published_at' => 'datetime',
    ];

    protected $appends = ['time_elapsed'];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($news) {
            if (empty($news->slug)) {
                $news->slug = Str::slug($news->title);
            }
        });

        static::updating(function ($news) {
            if ($news->isDirty('title') && empty($news->slug)) {
                $news->slug = Str::slug($news->title);
            }
        });
    }

    public function getTimeElapsedAttribute()
    {
        $date = $this->published_at ?? $this->created_at;
        $givenDate = Carbon::parse($date);
        $currentDate = Carbon::now();

        $diffInMinutes = round($givenDate->diffInMinutes($currentDate));
        $diffInHours = round($givenDate->diffInHours($currentDate));
        $diffInDays = round($givenDate->diffInDays($currentDate));
        $diffInYears = round($givenDate->diffInYears($currentDate));

        // LF-100369 G11 — o cartão escreve «há {valor}»: sem «atrás» (era
        // «há 1 anos atrás», plural errado e pleonasmo). «poucos instantes»
        // para dar «há poucos instantes» em vez de «há agora».
        if ($diffInYears > 0) {
            return $diffInYears . ' ano' . ($diffInYears > 1 ? 's' : '');
        } elseif ($diffInDays > 0) {
            return $diffInDays . ' dia' . ($diffInDays > 1 ? 's' : '');
        } elseif ($diffInHours > 0) {
            return $diffInHours . ' hora' . ($diffInHours > 1 ? 's' : '');
        } elseif ($diffInMinutes > 0) {
            return $diffInMinutes . ' minuto' . ($diffInMinutes > 1 ? 's' : '');
        } else {
            return 'poucos instantes';
        }
    }

    public function author()
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function category()
    {
        return $this->belongsTo(NewsCategory::class);
    }
}

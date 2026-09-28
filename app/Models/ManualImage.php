<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ManualImage extends Model
{
    use HasFactory;

    protected $fillable = ['article_id', 'image_path', 'alt', 'caption', 'order'];

    public function article()
    {
        return $this->belongsTo(ManualArticle::class, 'article_id');
    }
}

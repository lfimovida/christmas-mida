<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ManualArticleChunk extends Model
{
    use HasFactory;

    protected $fillable = [
        'article_id',
        'chunk_index',
        'heading',
        'content',
        'token_estimate',
        'embedding',
    ];

    protected $casts = [
        'embedding' => 'array',
    ];

    public function article()
    {
        return $this->belongsTo(ManualArticle::class, 'article_id');
    }
}

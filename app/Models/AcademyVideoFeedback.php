<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Feedback (1-5 estrelas + comentário) do formando sobre um vídeo da Academia,
 * uma entrada por formando/vídeo.
 */
class AcademyVideoFeedback extends Model
{
    use HasFactory;

    protected $table = 'academy_video_feedback';

    protected $fillable = [
        'video_id',
        'user_id',
        'rating',
        'comment',
    ];

    protected $casts = [
        'rating' => 'integer',
    ];

    public function video()
    {
        return $this->belongsTo(AcademyModuleVideo::class, 'video_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}

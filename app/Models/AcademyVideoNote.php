<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Observação privada do formando sobre um vídeo da Academia (uma por
 * formando/vídeo). Só o autor a vê.
 */
class AcademyVideoNote extends Model
{
    use HasFactory;

    protected $fillable = [
        'video_id',
        'user_id',
        'body',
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

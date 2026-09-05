<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademyVideoProgress extends Model
{
    use HasFactory;

    protected $table = 'academy_video_progress';

    protected $fillable = [
        'user_id',
        'video_id',
        'furthest_position',
        // Orçamento cumulativo de tempo real creditado a esta linha (no-skip).
        'watch_seconds',
        'duration',
        'reached_end',
        'completed_at',
    ];

    protected $casts = [
        'furthest_position' => 'float',
        'watch_seconds' => 'float',
        'duration' => 'float',
        'reached_end' => 'boolean',
        'completed_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function video()
    {
        return $this->belongsTo(AcademyModuleVideo::class, 'video_id');
    }

    public function isCompleted(): bool
    {
        return $this->completed_at !== null;
    }
}

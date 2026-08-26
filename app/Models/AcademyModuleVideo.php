<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademyModuleVideo extends Model
{
    use HasFactory;

    protected $fillable = [
        'module_id',
        'titulo',
        'path',
        'original_name',
        'mime_type',
        'size',
        'ordem',
    ];

    protected $casts = [
        'size' => 'integer',
        'ordem' => 'integer',
    ];

    protected $appends = ['url'];

    public function module()
    {
        return $this->belongsTo(AcademyModule::class, 'module_id');
    }

    public function progress()
    {
        return $this->hasMany(AcademyVideoProgress::class, 'video_id');
    }

    /**
     * URL the frontend uses to play the video. Points to a Range-enabled
     * streaming route (the public storage symlink served by `artisan serve`
     * doesn't support Range requests, which breaks seeking).
     */
    public function getUrlAttribute(): ?string
    {
        return $this->path ? route('academy.modules.videos.stream', $this->id) : null;
    }
}

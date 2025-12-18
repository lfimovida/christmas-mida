<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademyTrainer extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'specialization',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function classes()
    {
        return $this->hasMany(AcademyClass::class, 'formador_id');
    }

    public function quizzes()
    {
        return $this->hasMany(AcademyQuiz::class, 'formador_id');
    }

    public function schedules()
    {
        return $this->hasMany(AcademySchedule::class, 'formador_id');
    }
}





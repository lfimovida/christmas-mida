<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademyTrainee extends Model
{
    use HasFactory;

    protected $fillable = [
        'candidate_id',
        'user_id',
        'class_id',
        'registration_date',
        'training_start_date',
        'training_end_date',
        'status',
    ];

    protected $casts = [
        'registration_date' => 'date',
        'training_start_date' => 'date',
        'training_end_date' => 'date',
    ];

    public function candidate()
    {
        return $this->belongsTo(AcademyCandidate::class, 'candidate_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function currentClass()
    {
        return $this->belongsTo(AcademyClass::class, 'class_id');
    }

    public function enrollments()
    {
        return $this->hasMany(AcademyClassEnrollment::class, 'trainee_id');
    }

    public function quizAttempts()
    {
        return $this->hasMany(AcademyQuizAttempt::class, 'trainee_id');
    }

    public function documents()
    {
        return $this->hasMany(Document::class, 'trainee_id');
    }

    public function schedules()
    {
        return $this->hasMany(AcademySchedule::class, 'trainee_id');
    }
}

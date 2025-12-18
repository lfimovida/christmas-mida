<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademyQuizAttempt extends Model
{
    use HasFactory;

    protected $fillable = [
        'quiz_id',
        'trainee_id',
        'enrollment_id',
        'started_at',
        'completed_at',
        'score',
        'status',
        'evaluated_by',
        'evaluated_at',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'evaluated_at' => 'datetime',
        'score' => 'decimal:2',
    ];

    public function quiz()
    {
        return $this->belongsTo(AcademyQuiz::class, 'quiz_id');
    }

    public function trainee()
    {
        return $this->belongsTo(AcademyTrainee::class, 'trainee_id');
    }

    public function enrollment()
    {
        return $this->belongsTo(AcademyClassEnrollment::class, 'enrollment_id');
    }

    public function evaluator()
    {
        return $this->belongsTo(User::class, 'evaluated_by');
    }

    public function answers()
    {
        return $this->hasMany(AcademyQuizAttemptAnswer::class, 'attempt_id');
    }
}





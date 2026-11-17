<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademyClassEnrollment extends Model
{
    use HasFactory;

    protected $fillable = [
        'class_id',
        'trainee_id',
        'enrollment_date',
        'attendance_count',
        'absences_count',
        'status',
    ];

    protected $casts = [
        'enrollment_date' => 'date',
    ];

    /** LF-100440 — «desistiu»: o formando saiu da turma mas o histórico fica. */
    public const STATUS_DROPPED = 'dropped';

    /** Inscrições que contam como «está na turma» (tudo menos desistiu). */
    public function scopeActive($query)
    {
        return $query->where($query->getModel()->getTable().'.status', '!=', self::STATUS_DROPPED);
    }

    public function academyClass()
    {
        return $this->belongsTo(AcademyClass::class, 'class_id');
    }

    public function trainee()
    {
        return $this->belongsTo(AcademyTrainee::class, 'trainee_id');
    }

    public function evaluations()
    {
        return $this->hasMany(AcademyModuleEvaluation::class, 'enrollment_id');
    }

    public function quizAttempts()
    {
        return $this->hasMany(AcademyQuizAttempt::class, 'enrollment_id');
    }
}

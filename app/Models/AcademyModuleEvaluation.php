<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\User;

class AcademyModuleEvaluation extends Model
{
    use HasFactory;

    /**
     * Allow mass assignment for evaluation fields used in quiz grading.
     */
    protected $fillable = [
        'enrollment_id',
        'module_id',
        'evaluation_type',
        'quiz_attempt_id',
        'grade',
        'evaluated_by',
        'evaluation_date',
    ];

    protected $casts = [
        'evaluation_date' => 'date',
        'grade' => 'decimal:2',
    ];

    public function enrollment()
    {
        return $this->belongsTo(AcademyClassEnrollment::class, 'enrollment_id');
    }

    public function module()
    {
        return $this->belongsTo(AcademyModule::class, 'module_id');
    }

    public function quizAttempt()
    {
        return $this->belongsTo(AcademyQuizAttempt::class, 'quiz_attempt_id');
    }

    public function evaluator()
    {
        return $this->belongsTo(User::class, 'evaluated_by');
    }
}

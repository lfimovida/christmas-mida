<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademyQuizAssignment extends Model
{
    use HasFactory;

    protected $fillable = [
        'quiz_id',
        'class_id',
        'trainee_id',
        'assigned_by',
        'available_from',
        'available_until',
        'notification_sent',
    ];

    protected $casts = [
        'available_from' => 'date',
        'available_until' => 'date',
        'notification_sent' => 'boolean',
    ];

    public function quiz()
    {
        return $this->belongsTo(AcademyQuiz::class, 'quiz_id');
    }

    public function academyClass()
    {
        return $this->belongsTo(AcademyClass::class, 'class_id');
    }

    public function trainee()
    {
        return $this->belongsTo(AcademyTrainee::class, 'trainee_id');
    }

    public function assignedBy()
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    /**
     * Check if the quiz is currently available
     */
    public function isAvailable(): bool
    {
        return $this->isAvailableOn(now());
    }

    /**
     * Was the quiz available on the day of $moment? (LF-100401: an attempt is
     * judged by the day it started, so one begun on the last day can still be
     * handed in after midnight.)
     */
    public function isAvailableOn(\DateTimeInterface $moment): bool
    {
        $day = \Illuminate\Support\Carbon::instance($moment)->startOfDay();

        if ($this->available_from && $day->lt($this->available_from)) {
            return false;
        }

        if ($this->available_until && $day->gt($this->available_until)) {
            return false;
        }

        return true;
    }

    /**
     * Get all trainees this assignment applies to
     */
    public function getTargetTrainees()
    {
        // LF-1932 — explicit queries, with the user eager-loaded: the old lazy
        // `$this->academyClass->enrollments` / `$e->trainee` tripped
        // Model::preventLazyLoading() outside production, so assigning a test
        // saved the row and then answered «Erro no servidor» without notifying.
        if ($this->trainee_id) {
            return AcademyTrainee::with('user')->whereKey($this->trainee_id)->get();
        }

        if ($this->class_id) {
            $traineeIds = AcademyClassEnrollment::where('class_id', $this->class_id)
                ->where('status', '!=', AcademyClassEnrollment::STATUS_DROPPED)
                ->pluck('trainee_id');

            return AcademyTrainee::with('user')->whereIn('id', $traineeIds)->get();
        }

        return collect();
    }
}


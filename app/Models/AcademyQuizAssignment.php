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
        // LF-1852 — preventLazyLoading está ligado fora de produção: com duas ou
        // mais inscrições, ler $e->trainee (e depois $trainee->user no envio do
        // aviso) rebentava com LazyLoadingViolationException. Carregar tudo aqui.
        if ($this->trainee_id) {
            $this->loadMissing('trainee.user');

            return collect([$this->trainee]);
        }

        if ($this->class_id) {
            $this->loadMissing('academyClass.enrollments.trainee.user');

            return $this->academyClass->enrollments->where('status', '!=', AcademyClassEnrollment::STATUS_DROPPED)->map(fn($e) => $e->trainee);
        }
        
        return collect();
    }
}


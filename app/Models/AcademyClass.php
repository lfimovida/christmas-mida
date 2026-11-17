<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademyClass extends Model
{
    use HasFactory;

    protected $fillable = [
        'nome',
        'tipo',
        'formador_id',
        'start_date',
        'end_date',
        'status',
    ];

    // Serialized as a plain Y-m-d: a bare `date` cast reaches the browser as
    // Lisbon midnight converted to UTC (2026-07-15 → 2026-07-14T23:00:00Z in
    // summer), so the edit form prefilled the previous day and every save
    // moved the class back one day (LF-328).
    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
    ];

    /**
     * O calendário das turmas é o da Academia (Lisboa): «a turma começa hoje»
     * decide-se neste fuso, seja qual for o APP_TIMEZONE do contentor. Em UTC,
     * entre as 00:00 e a 01:00 de Lisboa no verão ainda é «ontem» (LF-100237).
     */
    public const CALENDAR_TIMEZONE = 'Europe/Lisbon';

    public function trainer()
    {
        return $this->belongsTo(AcademyTrainer::class, 'formador_id');
    }

    /**
     * Additional trainers assigned to this turma (beyond the main formador_id).
     */
    public function additionalTrainers()
    {
        return $this->belongsToMany(AcademyTrainer::class, 'academy_class_trainer', 'class_id', 'trainer_id')
            ->withTimestamps();
    }

    /**
     * All trainer IDs for this turma: the main formador plus any additional trainers.
     */
    public function allTrainerIds(): array
    {
        return collect([$this->formador_id])
            ->merge($this->additionalTrainers->pluck('id'))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Classes a given trainer is attached to (main formador OR additional trainer).
     * $includeGlobal also matches "turmas globais" (formador_id IS NULL), preserving
     * the previous behaviour where trainers could also act on unassigned classes.
     */
    public function scopeForTrainer($query, $trainerId, $includeGlobal = false)
    {
        return $query->where(function ($w) use ($trainerId, $includeGlobal) {
            $w->where('formador_id', $trainerId)
                ->orWhereHas('additionalTrainers', fn ($t) => $t->where('academy_trainers.id', $trainerId));

            if ($includeGlobal) {
                $w->orWhereNull('formador_id');
            }
        });
    }

    public function enrollments()
    {
        return $this->hasMany(AcademyClassEnrollment::class, 'class_id');
    }

    /** LF-100440 — as inscrições que contam: exclui os formandos que desistiram. */
    public function activeEnrollments()
    {
        return $this->enrollments()->active();
    }

    public function schedules()
    {
        return $this->hasMany(AcademySchedule::class, 'class_id');
    }
}

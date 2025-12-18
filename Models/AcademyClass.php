<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademyClass extends Model
{
    use HasFactory;

    protected $fillable = [
        'nome',
        'module_id',
        'tipo',
        'formador_id',
        'start_date',
        'end_date',
        'status',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
    ];

    public function module()
    {
        return $this->belongsTo(AcademyModule::class, 'module_id');
    }

    public function trainer()
    {
        return $this->belongsTo(AcademyTrainer::class, 'formador_id');
    }

    public function enrollments()
    {
        return $this->hasMany(AcademyClassEnrollment::class, 'class_id');
    }

    public function trainees()
    {
        return $this->hasManyThrough(
            AcademyTrainee::class,
            AcademyClassEnrollment::class,
            'class_id',
            'id',
            'id',
            'trainee_id'
        );
    }

    public function schedules()
    {
        return $this->hasMany(AcademySchedule::class, 'class_id');
    }
}





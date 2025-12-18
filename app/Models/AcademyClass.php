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

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
    ];

    public function trainer()
    {
        return $this->belongsTo(AcademyTrainer::class, 'formador_id');
    }

    public function enrollments()
    {
        return $this->hasMany(AcademyClassEnrollment::class, 'class_id');
    }

    public function schedules()
    {
        return $this->hasMany(AcademySchedule::class, 'class_id');
    }
}

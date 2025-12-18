<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademySchedule extends Model
{
    use HasFactory;

    protected $fillable = [
        'class_id',
        'formador_id',
        'trainee_id',
        'title',
        'description',
        'start_time',
        'end_time',
        'location',
    ];

    protected $casts = [
        'start_time' => 'datetime',
        'end_time' => 'datetime',
    ];

    public function class()
    {
        return $this->belongsTo(AcademyClass::class, 'class_id');
    }

    public function trainer()
    {
        return $this->belongsTo(AcademyTrainer::class, 'formador_id');
    }

    public function trainee()
    {
        return $this->belongsTo(AcademyTrainee::class, 'trainee_id');
    }
}





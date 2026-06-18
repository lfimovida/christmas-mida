<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademyScheduleSession extends Model
{
    use HasFactory;

    protected $fillable = [
        'schedule_id',
        'start_time',
        'end_time',
        'ordem',
        'responsible_trainer_id',
    ];

    protected $casts = [
        'start_time' => 'datetime',
        'end_time' => 'datetime',
    ];

    public function schedule()
    {
        return $this->belongsTo(AcademySchedule::class, 'schedule_id');
    }

    public function responsibleTrainer()
    {
        return $this->belongsTo(AcademyTrainer::class, 'responsible_trainer_id');
    }

    public function attendances()
    {
        return $this->hasMany(AcademyScheduleAttendance::class, 'session_id');
    }
}

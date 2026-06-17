<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademyScheduleAttendance extends Model
{
    use HasFactory;

    protected $fillable = [
        'schedule_id',
        'session_id',
        'trainee_id',
        'status',
    ];

    public function schedule()
    {
        return $this->belongsTo(AcademySchedule::class, 'schedule_id');
    }

    public function session()
    {
        return $this->belongsTo(AcademyScheduleSession::class, 'session_id');
    }

    public function trainee()
    {
        return $this->belongsTo(AcademyTrainee::class, 'trainee_id');
    }
}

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
        'justified',
        'justification',
        'advanced_at',
        'advanced_to_schedule_id',
    ];

    protected $casts = [
        'justified' => 'boolean',
        'advanced_at' => 'datetime',
    ];

    public function schedule()
    {
        return $this->belongsTo(AcademySchedule::class, 'schedule_id');
    }

    /**
     * The next-training schedule this trainee was auto-moved to (LF-261), set once
     * the justified absence has been processed. Used as the idempotency marker.
     */
    public function advancedToSchedule()
    {
        return $this->belongsTo(AcademySchedule::class, 'advanced_to_schedule_id');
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

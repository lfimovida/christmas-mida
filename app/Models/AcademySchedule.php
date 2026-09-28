<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademySchedule extends Model
{
    use HasFactory;

    protected $fillable = [
        'schedule_type',
        'class_id',
        'module_id',
        'document_id',
        'formador_id',
        'trainee_id',
        'title',
        'description',
        'start_time',
        'end_time',
        'location',
        'status',
    ];

    protected $casts = [
        'start_time' => 'datetime',
        'end_time' => 'datetime',
    ];

    const STATUS_SCHEDULED = 'scheduled';
    const STATUS_IN_PROGRESS = 'in_progress';
    const STATUS_COMPLETED = 'completed';
    const STATUS_CANCELLED = 'cancelled';

    public function getStatusLabelAttribute()
    {
        return match($this->status) {
            self::STATUS_SCHEDULED => 'Agendado',
            self::STATUS_IN_PROGRESS => 'Em Progresso',
            self::STATUS_COMPLETED => 'Concluído',
            self::STATUS_CANCELLED => 'Cancelado',
            default => $this->status,
        };
    }

    public function isClassSession()
    {
        return $this->schedule_type === 'class_instance' && $this->class_id && $this->module_id;
    }

    public function academyClass()
    {
        return $this->belongsTo(AcademyClass::class, 'class_id');
    }

    public function module()
    {
        return $this->belongsTo(AcademyModule::class, 'module_id');
    }

    /**
     * The document issued to trainees for this day's training (LF-258) — the
     * "documento referente ao dia" delivered once the day's test is completed.
     */
    public function document()
    {
        return $this->belongsTo(Document::class, 'document_id');
    }

    public function trainer()
    {
        return $this->belongsTo(AcademyTrainer::class, 'formador_id');
    }

    public function trainee()
    {
        return $this->belongsTo(AcademyTrainee::class, 'trainee_id');
    }

    public function attendances()
    {
        return $this->hasMany(AcademyScheduleAttendance::class, 'schedule_id');
    }

    public function sessions()
    {
        return $this->hasMany(AcademyScheduleSession::class, 'schedule_id')->orderBy('ordem');
    }
}

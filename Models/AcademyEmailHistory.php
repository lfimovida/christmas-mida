<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademyEmailHistory extends Model
{
    use HasFactory;

    protected $fillable = [
        'candidate_id',
        'email_type',
        'sent_at',
        'sent_by',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
    ];

    public function candidate()
    {
        return $this->belongsTo(AcademyCandidate::class, 'candidate_id');
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'sent_by');
    }
}





<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AcademyEmailHistory extends Model
{
    use HasFactory;

    protected $table = 'academy_email_history';

    protected $guarded = [];

    protected $casts = [
        'sent_at' => 'datetime',
    ];

    /** LF-100644 — nunca histórico para um candidato já apagado (AcademyCandidate::whileExists). */
    public function save(array $options = [])
    {
        return AcademyCandidate::whileExists((int) $this->candidate_id, fn () => parent::save($options));
    }

    public function candidate()
    {
        return $this->belongsTo(AcademyCandidate::class, 'candidate_id');
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'sent_by');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * LF-1560 — uma linha por import do robô dos portais: quem, quando, que
 * documentos e com que resultado. Nunca dados de login nem texto das páginas.
 */
class PortalRobotRun extends Model
{
    protected $guarded = [];

    protected $casts = [
        'documents'   => 'array',
        'finished_at' => 'datetime',
    ];

    public function proposal()
    {
        return $this->belongsTo(Proposal::class);
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}

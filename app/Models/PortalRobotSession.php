<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * LF-1560 (fatia 2) — uma sessão de login transmitido: o cliente entra no
 * portal real num browser isolado e o robô recolhe depois os documentos.
 * Só ids, estados e códigos técnicos; nunca dados de login nem texto das
 * páginas (o nosso código nunca os vê).
 */
class PortalRobotSession extends Model
{
    public const ACTIVE = ['starting', 'waiting', 'streaming', 'collecting'];

    protected $guarded = [];

    protected $casts = [
        'documents'        => 'array',
        'expires_at'       => 'datetime',
        'authenticated_at' => 'datetime',
        'finished_at'      => 'datetime',
        'consented_at'     => 'datetime',
        // LF-1628
        'entry_logged_at'    => 'datetime',
        'exit_logged_at'     => 'datetime',
        'client_notified_at' => 'datetime',
    ];

    protected $hidden = ['tab_key_hash'];

    public function proposal()
    {
        return $this->belongsTo(Proposal::class);
    }

    public function run()
    {
        return $this->belongsTo(PortalRobotRun::class, 'portal_robot_run_id');
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}

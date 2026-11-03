<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * LF-100445 — um pedido à Mida para gerar o vídeo de um módulo a partir de um
 * guião. Cada pedido é uma versão (o guião é a fonte e fica guardado); o vídeo
 * pronto entra no módulo como um AcademyModuleVideo normal (`video_id`).
 *
 * Estados: queued (à espera de o worker aceitar) → generating → ready | failed | superseded.
 * Quem muda o estado: VideoGenerationService (pedido, worker, callbacks).
 */
class AcademyVideoGeneration extends Model
{
    public const QUEUED = 'queued';
    public const GENERATING = 'generating';
    public const READY = 'ready';
    public const FAILED = 'failed';
    /** Chegou depois de uma versão mais nova do mesmo título: não entrou no módulo. */
    public const SUPERSEDED = 'superseded';

    public const PENDING = [self::QUEUED, self::GENERATING];

    /** Um guião de ~25 min de fala. Acima disto, partir em vídeos (um por capítulo). */
    public const MAX_SCRIPT_CHARS = 30000;

    protected $fillable = [
        'uuid',
        'module_id',
        'section_id',
        'version',
        'titulo',
        'script',
        'status',
        'callback_token_hash',
        'video_id',
        'duration',
        'error',
        'attempts',
        'requested_by',
        'dispatched_at',
        'finished_at',
    ];

    protected $hidden = ['callback_token_hash', 'script'];

    protected $casts = [
        'module_id' => 'integer',
        'section_id' => 'integer',
        'version' => 'integer',
        'video_id' => 'integer',
        'duration' => 'float',
        'attempts' => 'integer',
        'requested_by' => 'integer',
        'dispatched_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function module()
    {
        return $this->belongsTo(AcademyModule::class, 'module_id');
    }

    public function video()
    {
        return $this->belongsTo(AcademyModuleVideo::class, 'video_id');
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function isPending(): bool
    {
        return in_array($this->status, self::PENDING, true);
    }

    public function tokenMatches(?string $token): bool
    {
        return $token !== null && $token !== '' && $this->callback_token_hash !== null
            && hash_equals($this->callback_token_hash, hash('sha256', $token));
    }
}

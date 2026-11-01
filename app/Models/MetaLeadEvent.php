<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * LF-100054 — uma lead que a Meta anunciou no webhook (lead ads).
 *
 * Só ids da Meta e o estado do tratamento; os dados da pessoa nunca passam por
 * aqui (vão da Graph API diretamente para a Lead). Única por `leadgen_id`: a
 * Meta reenvia o mesmo aviso e a segunda entrega não cria nada.
 */
class MetaLeadEvent extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_PROCESSED = 'processed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_IGNORED = 'ignored';

    /** Tentativas antes de desistir (falhas da Graph API, lead sem contacto…). */
    public const MAX_ATTEMPTS = 5;

    /** Um `processing` mais velho do que isto foi um processo que morreu a meio. */
    public const STALE_PROCESSING_MINUTES = 15;

    protected $fillable = [
        'leadgen_id',
        'page_id',
        'form_id',
        'ad_id',
        'status',
        'attempts',
        'last_error',
        'lead_id',
        'meta_created_at',
        'processed_at',
    ];

    protected $casts = [
        'attempts' => 'integer',
        'meta_created_at' => 'datetime',
        'processed_at' => 'datetime',
    ];

    public function lead()
    {
        return $this->belongsTo(Lead::class);
    }
}

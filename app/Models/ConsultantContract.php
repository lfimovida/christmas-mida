<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A single consultant's contract in the "Consulta de Contratos" area.
 *
 * One row per consultant (unique user_id). `status` is the state shown on the
 * dashboard cards and the page filter; the file fields hold the uploaded
 * contract once it is finalised. A consultant with no row at all is presented
 * as PENDENTE — no contract on file yet.
 */
class ConsultantContract extends Model
{
    use HasFactory;

    public const STATUS_FINALIZADO = 'finalizado';
    public const STATUS_PENDENTE = 'pendente';
    public const STATUS_REJEITADO = 'rejeitado';

    public const STATUSES = [
        self::STATUS_FINALIZADO,
        self::STATUS_PENDENTE,
        self::STATUS_REJEITADO,
    ];

    protected $fillable = [
        'user_id',
        'status',
        'file_path',
        'original_name',
        'size',
        'uploaded_by',
        'uploaded_at',
    ];

    protected $casts = [
        'uploaded_at' => 'datetime',
        'size' => 'integer',
    ];

    /** The consultant this contract belongs to. */
    public function consultant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Who uploaded the contract file. */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function hasFile(): bool
    {
        return !empty($this->file_path);
    }
}

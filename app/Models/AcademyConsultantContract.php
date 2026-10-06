<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * LF-100170 — contrato de consultor de um formando: minuta gerada pelo sistema,
 * devolução assinada + BI/CC, e a validação/rejeição de quem confere.
 */
class AcademyConsultantContract extends Model
{
    public const STATUS_GENERATED = 'generated';
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_VALIDATED = 'validated';
    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'trainee_id',
        'triggered_by_attempt_id',
        'status',
        'contract_path',
        'generated_at',
        'signed_contract_path',
        'signed_contract_mime',
        'id_document_path',
        'id_document_mime',
        'submitted_at',
        'validated_by',
        'validated_at',
        'target_role',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
    ];

    protected $casts = [
        'generated_at' => 'datetime',
        'submitted_at' => 'datetime',
        'validated_at' => 'datetime',
        'rejected_at' => 'datetime',
    ];

    /** Os caminhos no disco nunca vão para o cliente — só o estado. */
    protected $hidden = [
        'contract_path',
        'signed_contract_path',
        'id_document_path',
    ];

    /** Flags derivadas que o frontend usa em vez dos caminhos. */
    protected $appends = [
        'has_contract',
        'has_signed_contract',
        'has_id_document',
    ];

    public function trainee()
    {
        return $this->belongsTo(AcademyTrainee::class, 'trainee_id');
    }

    public function triggeringAttempt()
    {
        return $this->belongsTo(AcademyQuizAttempt::class, 'triggered_by_attempt_id');
    }

    public function validator()
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    public function rejecter()
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function getHasContractAttribute(): bool
    {
        return (bool) $this->contract_path;
    }

    public function getHasSignedContractAttribute(): bool
    {
        return (bool) $this->signed_contract_path;
    }

    public function getHasIdDocumentAttribute(): bool
    {
        return (bool) $this->id_document_path;
    }

    /** O formando pode (re)entregar enquanto ninguém validou. */
    public function acceptsSubmission(): bool
    {
        return in_array($this->status, [self::STATUS_GENERATED, self::STATUS_SUBMITTED, self::STATUS_REJECTED], true);
    }

    /** Só uma entrega completa (contrato + BI) pode ser validada ou rejeitada. */
    public function awaitsDecision(): bool
    {
        return $this->status === self::STATUS_SUBMITTED
            && $this->signed_contract_path
            && $this->id_document_path;
    }
}

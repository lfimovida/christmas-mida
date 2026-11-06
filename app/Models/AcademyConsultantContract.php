<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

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

    /** Motivos de eliminação da cópia do BI/CC (LF-100185). */
    public const PURGE_VALIDATED = 'validated';
    public const PURGE_REJECTED = 'rejected';
    public const PURGE_EXPIRED = 'expired';
    public const PURGE_CONVERTED = 'converted';
    public const PURGE_USER_DELETED = 'user_deleted';

    /** Motivo de eliminação do CONTRATO (minuta + assinado) — LF-1159. */
    public const PURGE_UNCONVERTED = 'unconverted';

    protected $fillable = [
        'trainee_id',
        'triggered_by_attempt_id',
        'status',
        'contract_path',
        'generated_at',
        'cc_read_at',
        'contract_data_sources',
        'data_confirmed_at',
        'signed_contract_path',
        'signed_contract_mime',
        'id_document_path',
        'id_document_mime',
        'id_document_purged_at',
        'id_document_purge_reason',
        'contract_purged_at',
        'contract_purge_reason',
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
        'cc_read_at' => 'datetime',
        'contract_data_sources' => 'array',
        'data_confirmed_at' => 'datetime',
        'id_document_purged_at' => 'datetime',
        'contract_purged_at' => 'datetime',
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

    /**
     * LF-100185 — apagar a LINHA tem de apagar os FICHEIROS.
     *
     * O cascadeOnDelete da migração limpa a linha quando o formando (ou o
     * candidato acima dele) desaparece, mas deixava os PDFs e a cópia do BI/CC
     * no disco privado sem nada que lhes aponte. O evento do modelo corre em
     * qualquer caminho de código que apague o registo — incluindo a cascata,
     * porque AcademyTrainee::deleting apaga o contrato pelo modelo antes de a
     * base de dados o fazer por si.
     */
    protected static function booted(): void
    {
        static::deleting(function (self $contract) {
            $contract->deleteStoredFiles();
        });

        // LF-1161 — `users.academy_contract_id` segue a devolução assinada: a
        // entrega (submit), o recomeço depois da purga (reset), a purga dos 180
        // dias (purgeContractFiles) e apagar o contrato passam todos por aqui.
        // A purga da cópia do BI/CC não mexe no assinado e não muda nada.
        static::saved(function (self $contract) {
            if ($contract->wasRecentlyCreated || $contract->wasChanged(['signed_contract_path', 'trainee_id'])) {
                $contract->refreshHolderAccess();
                if ($contract->wasChanged('trainee_id')) {
                    \App\Support\ConsultantContractAccess::refresh(
                        AcademyTrainee::whereKey($contract->getOriginal('trainee_id'))->value('user_id')
                    );
                }
            }
        });
        static::deleted(function (self $contract) {
            $contract->refreshHolderAccess();
        });
    }

    private function refreshHolderAccess(): void
    {
        \App\Support\ConsultantContractAccess::refresh(
            AcademyTrainee::whereKey($this->trainee_id)->value('user_id')
        );
    }

    /** Apaga do disco privado os três ficheiros do contrato (os que existirem). */
    public function deleteStoredFiles(): void
    {
        $disk = Storage::disk('private');

        foreach ([$this->contract_path, $this->signed_contract_path, $this->id_document_path] as $path) {
            if ($path && $disk->exists($path)) {
                $disk->delete($path);
            }
        }
    }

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

    /** Os ficheiros do contrato já saíram do disco ao abrigo da retenção (LF-1159). */
    public function contractPurged(): bool
    {
        return $this->contract_purged_at !== null;
    }

    /** A cópia do BI/CC já foi eliminada ao abrigo da regra de retenção (LF-100185). */
    public function idDocumentPurged(): bool
    {
        return $this->id_document_purged_at !== null;
    }

    /**
     * O formando pode (re)entregar enquanto ninguém validou — e enquanto o
     * contrato ainda existir. Passada a janela de retenção (LF-1159) a minuta
     * já não está no disco: aceitar uma entrega aqui era voltar a guardar NIF,
     * CC, morada e IBAN contra um processo que tinha terminado, e sem minuta
     * para conferir. Retomar exige uma minuta nova, que só a aprovação num teste
     * gera (handleEvaluatedAttempt).
     */
    public function acceptsSubmission(): bool
    {
        return ! $this->contractPurged()
            && in_array($this->status, [self::STATUS_GENERATED, self::STATUS_SUBMITTED, self::STATUS_REJECTED], true);
    }

    /** Só uma entrega completa (contrato + BI) pode ser validada ou rejeitada. */
    public function awaitsDecision(): bool
    {
        return $this->status === self::STATUS_SUBMITTED
            && $this->signed_contract_path
            && $this->id_document_path;
    }

    /**
     * LF-100652 — impressão digital desta entrega: o contrato, os caminhos (cada
     * entrega grava caminhos únicos), a data de entrega e o CONTEÚDO dos dois
     * ficheiros no disco. Uma substituição, mesmo no mesmo segundo e com os
     * mesmos formatos, muda o valor; o token de outro contrato nunca serve.
     * Vai na página de revisão e tem de voltar igual no Validar.
     */
    public function reviewToken(): string
    {
        return hash_hmac('sha256', implode('|', [
            $this->id,
            $this->signed_contract_path,
            self::fileDigest($this->signed_contract_path),
            $this->id_document_path,
            self::fileDigest($this->id_document_path),
            $this->submitted_at?->format('Y-m-d H:i:s.u'),
        ]), (string) config('app.key'));
    }

    /** sha256 do ficheiro no disco privado ('' se não existe). */
    private static function fileDigest(?string $path): string
    {
        if (!$path) {
            return '';
        }
        $disk = Storage::disk(\App\Services\Academy\AcademyConsultantContractService::DISK);
        if (!$disk->exists($path)) {
            return '';
        }
        $stream = $disk->readStream($path);
        if (!$stream) {
            return '';
        }
        $ctx = hash_init('sha256');
        hash_update_stream($ctx, $stream);
        fclose($stream);

        return hash_final($ctx);
    }
}

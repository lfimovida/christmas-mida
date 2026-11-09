<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * LF-1656 — um documento do pacote mensal para a contabilidade (ver a migração
 * 2026_11_09_120000_create_accounting_documents_table para as colunas).
 */
class AccountingDocument extends Model
{
    /** Documentos de contabilidade: 10 anos (art. 123.º CIRC, art. 52.º CIVA). Sem expurgo automático. */
    public const RETENTION_YEARS = 10;

    public const SOURCE_UPLOAD = 'upload';

    public const SOURCE_COMMISSION_RECEIPT = 'commission_receipt';

    /** «por ler» = pending/processing/failed; «lido» = read. */
    public const READ_PENDING = 'pending';

    public const READ_PROCESSING = 'processing';

    public const READ_DONE = 'read';

    public const READ_FAILED = 'failed';

    /** Código da falha => o que o ecrã diz (nunca o texto da exceção: pode trazer o documento). */
    public const READ_ERRORS = [
        'empty' => 'O ficheiro está vazio.',
        'missing_file' => 'O ficheiro não foi encontrado no servidor.',
        'no_text' => 'Não foi possível ler texto do documento (nem por OCR).',
        'no_pages' => 'O PDF não tem páginas ou está danificado.',
        'ai_unavailable' => 'O serviço de IA não está disponível — tente novamente mais tarde.',
        'ai_invalid' => 'A IA não devolveu um resultado válido.',
        'failed' => 'A leitura falhou.',
    ];

    public const TYPES = [
        'fatura' => 'Fatura',
        'fatura-recibo' => 'Fatura-recibo',
        'recibo' => 'Recibo',
        'nota-credito' => 'Nota de crédito',
        'extrato-bancario' => 'Extrato bancário',
        'guia-imposto' => 'Guia de imposto',
        'aviso-cobranca' => 'Aviso de cobrança',
        'outro' => 'Outro',
    ];

    public const DIRECTIONS = [
        'despesa' => 'Despesa',
        'receita' => 'Receita',
    ];

    /** Campos que a IA preenche e que ela pode corrigir. */
    public const EXTRACTED_FIELDS = [
        'doc_type', 'direction', 'entity_name', 'entity_nif', 'doc_number', 'doc_date', 'total', 'vat',
    ];

    /** Abaixo disto a leitura pede revisão (verificação «confiança baixa»). */
    public const LOW_CONFIDENCE = 0.7;

    protected $guarded = [];

    protected $casts = [
        'period_year' => 'integer',
        'period_month' => 'integer',
        'period_follows_date' => 'boolean',
        'size' => 'integer',
        'pages' => 'integer',
        'doc_date' => 'date:Y-m-d',
        'total' => 'decimal:2',
        'vat' => 'decimal:2',
        'confidence' => 'decimal:2',
        'reviewed_fields' => 'array',
        'read_at' => 'datetime',
        'excluded_at' => 'datetime',
    ];

    public function commissionReceipt()
    {
        return $this->belongsTo(CommissionReceipt::class);
    }

    public function document()
    {
        return $this->belongsTo(Document::class);
    }

    public function scopeForPeriod($query, int $year, int $month)
    {
        return $query->where('period_year', $year)->where('period_month', $month);
    }

    public function scopeIncluded($query)
    {
        return $query->whereNull('excluded_at');
    }

    public function isReceipt(): bool
    {
        return $this->source === self::SOURCE_COMMISSION_RECEIPT;
    }

    public function isReviewed(string $field): bool
    {
        return in_array($field, $this->reviewed_fields ?? [], true);
    }

    /** Ainda «por ler»: nunca lido com sucesso. */
    public function isUnread(): bool
    {
        return $this->read_status !== self::READ_DONE;
    }

    /** Lido, mas com confiança baixa e algum campo ainda não revisto por ela. */
    public function isLowConfidence(): bool
    {
        if ($this->read_status !== self::READ_DONE || $this->confidence === null) {
            return false;
        }
        if ((float) $this->confidence >= self::LOW_CONFIDENCE) {
            return false;
        }

        return array_diff(self::EXTRACTED_FIELDS, $this->reviewed_fields ?? []) !== [];
    }

    /** Ficheiro vazio (0 bytes) ou PDF sem páginas. */
    public function isEmptyOrUnreadable(): bool
    {
        return (int) $this->size === 0 || $this->pages === 0;
    }
}

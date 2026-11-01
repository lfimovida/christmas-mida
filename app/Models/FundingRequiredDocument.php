<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class FundingRequiredDocument extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'order' => 'integer',
        'is_required' => 'boolean',
        'is_per_holder' => 'boolean',
    ];

    /** O pedido «Cartão de Cidadão» (guarda-se por lados, é documento de identidade). */
    public const KIND_CC = 'cc';

    /** O título com que o pedido nasce; depois disso pode mudar em admin. */
    public const CC_TITLE = 'Cartão de Cidadão';

    /**
     * LF-1460 — os documentos do imóvel que o banco pede para a avaliação.
     *
     * Vivem nesta tabela (a mesma página por token, o mesmo armazenamento, o
     * mesmo ecrã de Administração), mas são um SEGUNDO pedido, separado do
     * ciclo dos documentos da análise: `kind = 'imovel'` marca-os e o
     * `financing_type` é o literal '*' (uma lista só, para todos os tipos com
     * imóvel). O '*' nunca é igual a um tipo real, por isso todas as leituras
     * da lista da análise (`forType()`, `where('financing_type', …)`) continuam
     * a não os ver — é isso que impede que contem para a submissão, para os
     * lembretes ou para a validação dos documentos da análise.
     */
    public const KIND_PROPERTY = 'imovel';

    public const PROPERTY_LIST_TYPE = '*';

    /**
     * LF-1101 — «Outros documentos»: um pedido OPCIONAL que a gestora acrescenta
     * a UM processo (proposal_id), com o título que ela escreve. O
     * financing_type '#processo' nunca é igual a um tipo real, por isso a lista
     * do tipo (forType(), FundingDocumentsMode::rows) não os vê; só
     * FundingDocumentsMode::rowsForProposal() os junta, de propósito.
     */
    public const KIND_EXTRA = 'extra';

    public const EXTRA_LIST_TYPE = '#processo';

    /** A lista inicial (Liliana, 02/10/2026). O CPCV é opcional: há clientes que o assinam, outros não. */
    public const PROPERTY_INITIAL_LIST = [
        ['title' => 'Plantas do Imóvel',        'subtitle' => 'Planta de arquitetura ou planta cadastral da casa.',             'is_required' => true],
        ['title' => 'Licença de Utilização',    'subtitle' => 'Emitida pela Câmara Municipal.',                                 'is_required' => true],
        ['title' => 'CPCV',                     'subtitle' => 'Contrato-Promessa de Compra e Venda, se já foi assinado.',       'is_required' => false],
        ['title' => 'Certificado Energético',   'subtitle' => 'Certificado emitido pela ADENE (SCE).',                          'is_required' => true],
        ['title' => 'Certidão Permanente',      'subtitle' => 'Certidão do registo predial (predialonline.pt), atualizada.',    'is_required' => true],
        ['title' => 'Caderneta Predial',        'subtitle' => 'Emitida pelo Portal das Finanças, atualizada.',                  'is_required' => true],
    ];

    protected static function booted(): void
    {
        // Um pedido criado com o título do CC (seeder, Admin → Documentos
        // obrigatórios, testes) nasce com a chave. A partir daí a chave é que
        // conta: renomear o pedido não o tira de ser o CC.
        //
        // As migrações antigas criam pedidos por este modelo ANTES de a coluna
        // existir (2026_10_01_090000 marca-os depois): sem a coluna não se toca.
        static::creating(function (self $doc) {
            // Um tipo tem um só pedido do CC: se o original foi renomeado, um
            // pedido novo com o título antigo é um pedido comum.
            if ($doc->kind === null && trim((string) $doc->title) === self::CC_TITLE
                && Schema::hasColumn($doc->getTable(), 'kind')
                && ! static::where('financing_type', $doc->financing_type)->ccSlot()->exists()) {
                $doc->kind = self::KIND_CC;
            }
        });
    }

    public function isCcSlot(): bool
    {
        return $this->kind === self::KIND_CC;
    }

    public function scopeCcSlot($query)
    {
        return $query->where('kind', self::KIND_CC);
    }

    public function isExtraSlot(): bool
    {
        return $this->kind === self::KIND_EXTRA;
    }

    /** LF-1101 — os pedidos «Outros documentos» de um processo, pela ordem em que foram criados. */
    public function scopeExtrasFor($query, int $proposalId)
    {
        return $query->where('kind', self::KIND_EXTRA)
            ->where('financing_type', self::EXTRA_LIST_TYPE)
            ->where('proposal_id', $proposalId)
            ->orderBy('order')->orderBy('id');
    }

    public function isPropertySlot(): bool
    {
        return $this->kind === self::KIND_PROPERTY;
    }

    /** A lista dos documentos do imóvel (LF-1460), pela ordem do ecrã. */
    public function scopePropertySlots($query)
    {
        return $query->where('kind', self::KIND_PROPERTY)->orderBy('order')->orderBy('id');
    }

    public function uploadedDocuments()
    {
        return $this->hasMany(Document::class);
    }

    public function scopeForType($query, string $financingType)
    {
        return $query->where('financing_type', $financingType)
            ->orderByRaw("CASE WHEN kind = 'cc' THEN 0 ELSE 1 END")
            ->orderBy('order');
    }
}

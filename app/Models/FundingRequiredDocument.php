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
                && !static::where('financing_type', $doc->financing_type)->ccSlot()->exists()) {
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

    public function uploadedDocuments()
    {
        return $this->hasMany(Document::class);
    }

    public function scopeForType($query, string $financingType)
    {
        return $query->where('financing_type', $financingType)->orderBy('order');
    }
}

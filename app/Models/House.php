<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class House extends Model
{
    use HasFactory, SoftDeletes;
    
    protected $fillable = [
        'title', 'listing_type', 'location', 'city', 'district',
        'property_type', 'price', 'bedrooms', 'bathrooms', 'area',
        'lot_size', 'year_built', 'energy_rating', 'description',
        'location_description', 'is_highlighted', 'highlight_message',
        'is_active', 'agent_id', 'agent_photo', 'agent_name',
        'agent_rating', 'agent_max_rating', 'latitude', 'longitude',
        'status', 'pending_changes', 'private_notes'
    ];
    
    protected $casts = [
        'price' => 'decimal:2',
        'area' => 'decimal:2',
        'lot_size' => 'decimal:2',
        'latitude' => 'decimal:8',
        'longitude' => 'decimal:8',
        'agent_rating' => 'decimal:1',
        'is_highlighted' => 'boolean',
        'is_active' => 'boolean',
        'year_built' => 'integer',
        'bedrooms' => 'integer',
        'bathrooms' => 'integer',
        'pending_changes' => 'array',
    ];
    
    // Relationships
    public function agent()
    {
        return $this->belongsTo(User::class, 'agent_id');
    }
    
    public function images()
    {
        return $this->hasMany(HouseImage::class)->orderBy('order');
    }
    
    public function leads()
    {
        return $this->hasMany(RealEstateLead::class);
    }

    public function realEstateProcesses()
    {
        return $this->hasMany(RealEstateProcess::class);
    }
    
    public function documents()
    {
        return $this->hasMany(Document::class)->orderBy('created_at', 'desc');
    }
    
    public function publicDocuments()
    {
        return $this->hasMany(Document::class)->where('is_public', true)->orderBy('created_at', 'desc');
    }
    
    // Accessors
    public function getFormattedPriceAttribute()
    {
        return number_format($this->price, 0, ',', '.') . '€';
    }
    
    public function getFormattedAreaAttribute()
    {
        return number_format($this->area, 0, ',', '.') . ' m²';
    }
    
    public function getFormattedLotSizeAttribute()
    {
        return $this->lot_size ? number_format($this->lot_size, 0, ',', '.') . ' m²' : null;
    }
    
    // Scopes
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
    
    public function scopeHighlighted($query)
    {
        return $query->where('is_highlighted', true);
    }
    
    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }
    
    public function scopeApproved($query)
    {
        return $query->where('status', 'approved');
    }
    
    public function hasPendingChanges()
    {
        return !empty($this->pending_changes);
    }

    // ------------------------------------------------- publicação (LF-100243)

    /**
     * O imóvel está anunciado ao público? — a ÚNICA definição.
     *
     * Duas condições, e são as duas necessárias:
     *
     *  1. `is_active` — o interruptor da Gestão de Imóveis. Continua a poder
     *     tirar um imóvel do ar (motivo legal, pedido do proprietário) mesmo
     *     com o processo na etapa de anúncio; é um **veto**, não a regra.
     *  2. **Se o imóvel tem processo de imobiliário**, esse processo manda:
     *     está anunciado enquanto estiver numa etapa de anúncio
     *     (RealEstateProcess::ADVERTISED_STAGES) e sai quando fica vendido,
     *     reservado ou cancelado. Um imóvel SEM processo mantém a regra antiga
     *     de sempre — só o `is_active` — porque a Gestão de Imóveis é anterior
     *     ao módulo e continua a ser dona desses.
     *
     * Isto é **derivado**, não guardado. Não há campo «publicado» para
     * sincronizar: entrar na etapa publica, sair despublica, e não há estado
     * intermédio que possa mentir sobre o outro.
     *
     * É esta função que fecha a LF-1421: as fotografias do imóvel deixaram o
     * disco público e passam por uma rota que faz **exactamente esta
     * pergunta** antes de servir os bytes. Anunciado, qualquer um vê; não
     * anunciado, só quem tem o processo.
     */
    public function isPubliclyAdvertised(): bool
    {
        if (! $this->is_active) {
            return false;
        }

        $processes = $this->relationLoaded('realEstateProcesses')
            ? $this->realEstateProcesses
            : $this->realEstateProcesses()->get(['id', 'stage']);

        if ($processes->isEmpty()) {
            return true;
        }

        return $processes->contains(fn (RealEstateProcess $p) => $p->advertises());
    }

    /**
     * A mesma regra em SQL, para as listagens do site público.
     *
     * Espelha `isPubliclyAdvertised()` linha a linha. São duas expressões da
     * mesma regra (uma por linha, outra em conjunto) e podiam divergir — por
     * isso há um teste que percorre todos os estados possíveis e exige que as
     * duas concordem sobre cada imóvel, em vez de confiar na leitura.
     */
    public function scopePubliclyAdvertised($query)
    {
        return $query->where('is_active', true)
            ->where(function ($q) {
                $q->whereDoesntHave('realEstateProcesses')
                    ->orWhereHas('realEstateProcesses', function ($p) {
                        $p->whereIn('stage', RealEstateProcess::ADVERTISED_STAGES);
                    });
            });
    }

    /**
     * Porque é que o imóvel NÃO está no site — a frase que o ecrã do processo
     * mostra. Null quando está publicado.
     *
     * Derivada do mesmo sítio que a decisão, para não poder contradizê-la.
     */
    public function notAdvertisedReason(): ?string
    {
        if ($this->isPubliclyAdvertised()) {
            return null;
        }

        $process = $this->realEstateProcesses()->orderByDesc('id')->first();

        // Sem processo, só pode ser o interruptor.
        if (! $process) {
            return 'O imóvel está desativado na Gestão de Imóveis, por isso não aparece no site público.';
        }

        // A ordem importa, e é deliberada: **o motivo que se dá tem de ser o
        // motivo que se aplica**. Um imóvel desativado E ainda longe da etapa
        // de anúncio não está fora do site «apesar de estar anunciado» — nunca
        // chegou lá. Dizê-lo ao contrário era uma frase verdadeira sobre um
        // estado que não existe, que é o defeito que esta fatia não repete.
        if (! $process->advertises()) {
            $exit = $process->advertisingExitReason();

            return $exit
                ? 'O imóvel saiu do site público: o processo ficou ' . $exit . ' («' . $process->stage . '»).'
                : 'O processo ainda não chegou à etapa «' . RealEstateProcess::ADVERTISING_STAGE . '».';
        }

        // A etapa manda publicar e mesmo assim não está no site: só sobra o veto.
        return 'O processo está em «' . $process->stage . '», mas o imóvel está desativado na '
            . 'Gestão de Imóveis, por isso não aparece no site público.';
    }
}

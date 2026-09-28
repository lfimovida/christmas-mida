<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Campanha / anúncio pago de um processo de imobiliário — LF-100243.
 *
 * **Registo manual** (André, 06/09): nome, canal, investimento, datas. Sem
 * integração com a Meta nesta fase — essa é cartão próprio, encadeado com a
 * LF-100054. Nada aqui contacta serviço nenhum: o que está escrito é o que o
 * consultor escreveu.
 *
 * Duas coisas que o XD mostra e que **não são colunas**, de propósito:
 *  - o **estado** (agendada / a decorrer / terminada) sai das datas;
 *  - as **leads recebidas** contam-se em `leads`.
 *
 * Nos dois casos guardar o valor daria uma frase verdadeira no dia em que foi
 * escrita e falsa no dia seguinte, sem nada a falhar — a família de defeitos
 * que a F3 produziu quatro vezes.
 */
class RealEstateCampaign extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'real_estate_process_id' => 'integer',
        'created_by' => 'integer',
        'investment' => 'decimal:2',
        'starts_at' => 'date',
        'ends_at' => 'date',
    ];

    /**
     * Canais possíveis. A Meta está na lista porque é onde a L&F anuncia — o
     * que não existe é a **integração**: a campanha é registada à mão como
     * qualquer outra.
     */
    public const CHANNELS = ['meta', 'google', 'portal', 'imprensa', 'flyers', 'outro'];

    public const CHANNEL_LABELS = [
        'meta' => 'Meta (Facebook/Instagram)',
        'google' => 'Google Ads',
        'portal' => 'Portal imobiliário',
        'imprensa' => 'Imprensa / outdoor',
        'flyers' => 'Flyers / distribuição',
        'outro' => 'Outro',
    ];

    /** Estados derivados das datas. */
    public const STATUS_LABELS = [
        'agendada' => 'Agendada',
        'a_decorrer' => 'A decorrer',
        'terminada' => 'Terminada',
        'sem_datas' => 'Sem datas definidas',
    ];

    public function process(): BelongsTo
    {
        return $this->belongsTo(RealEstateProcess::class, 'real_estate_process_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** As leads do Centro de Leads que esta campanha trouxe. */
    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class, 'real_estate_campaign_id')->orderByDesc('id');
    }

    /**
     * O estado da campanha **hoje**, a partir das datas. Nunca guardado: uma
     * campanha que terminou ontem tem de aparecer terminada hoje sem ninguém
     * lhe tocar.
     */
    public function status(?Carbon $today = null): string
    {
        $today = ($today ?: now())->copy()->startOfDay();

        if (! $this->starts_at && ! $this->ends_at) {
            return 'sem_datas';
        }

        if ($this->starts_at && $today->lt($this->starts_at->copy()->startOfDay())) {
            return 'agendada';
        }

        if ($this->ends_at && $today->gt($this->ends_at->copy()->startOfDay())) {
            return 'terminada';
        }

        return 'a_decorrer';
    }

    public function statusLabel(?Carbon $today = null): string
    {
        return self::STATUS_LABELS[$this->status($today)];
    }

    public function channelLabel(): string
    {
        return self::CHANNEL_LABELS[$this->channel] ?? $this->channel;
    }
}

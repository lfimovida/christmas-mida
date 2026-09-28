<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * O link público por onde os compradores enviam propostas — LF-100244.
 *
 * A via **principal** das duas que a Margarida deu (09/09, Q5). Ao contrário
 * do RGPD e do contrato de angariação, este link não é para uma pessoa: é para
 * quem vir o anúncio. Por isso não há `sent_at` nem destinatário — há um token
 * que o consultor cria, publica e **revoga** quando quer fechar a porta.
 *
 * Revogar não apaga nada: as propostas que entraram continuam presas ao link
 * por onde entraram, e é isso que permite dizer depois «esta proposta veio do
 * link que esteve aberto de X a Y».
 */
class RealEstateOfferLink extends Model
{
    protected $guarded = [];

    protected $casts = [
        'revoked_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $link) {
            if (empty($link->token)) {
                $link->token = self::generateUniqueToken();
            }
        });
    }

    public static function generateUniqueToken(): string
    {
        do {
            $token = Str::random(64);
        } while (self::where('token', $token)->exists());

        return $token;
    }

    public function process(): BelongsTo
    {
        return $this->belongsTo(RealEstateProcess::class, 'real_estate_process_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function offers(): HasMany
    {
        return $this->hasMany(RealEstateOffer::class, 'real_estate_offer_link_id');
    }

    public function isOpen(): bool
    {
        return $this->revoked_at === null;
    }

    public function publicUrl(): string
    {
        return route('public.real-estate-offer.show', ['token' => $this->token]);
    }

    /** O link activo do processo, ou null. */
    public static function activeFor(RealEstateProcess $process): ?self
    {
        return self::where('real_estate_process_id', $process->id)
            ->whereNull('revoked_at')
            ->latest('id')
            ->first();
    }
}

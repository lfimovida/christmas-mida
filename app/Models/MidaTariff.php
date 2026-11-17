<?php

namespace App\Models;

use App\Services\MidaMeet\Finance\Tariff;
use Illuminate\Database\Eloquent\Model;

class MidaTariff extends Model
{
    protected $table = 'mida_tariffs';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['price' => 'decimal:12', 'money_scale' => 'integer'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $tariff): void {
            $validated = $tariff->tariff();
            if (strlen(explode('.', $validated->price)[1] ?? '') > 12) {
                throw new \InvalidArgumentException('Tariff precision exceeds storage precision');
            }
            foreach (['effective_from', 'effective_until'] as $field) {
                if ($tariff->{$field} !== null) {
                    $tariff->{$field} = Tariff::date($tariff->{$field})->format('Y-m-d\TH:i:s.u\Z');
                }
            }
        });
        static::updating(fn (): never => throw new \LogicException('Tariffs are immutable; create a new version'));
        static::deleting(fn (): never => throw new \LogicException('Historical tariffs cannot be deleted'));
    }

    public function tariff(): Tariff
    {
        return new Tariff($this->provider, $this->service, $this->model, $this->unit, $this->currency,
            (string) $this->getRawOriginal('price', $this->getAttributes()['price'] ?? ''),
            $this->effective_from, $this->effective_until,
            $this->provenance, $this->version, $this->money_scale ?? 2);
    }
}

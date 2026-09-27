<?php

namespace App\Services\Mida\External;

use InvalidArgumentException;

class MidaExternalSourceRegistry
{
    public function __construct(
        private readonly MidaAsfSource $asf,
        private readonly MidaBdpSource $bdp,
        private readonly MidaImpicSource $impic,
    ) {}

    public function get(string $source): MidaExternalSource
    {
        return match ($source) {
            'asf' => $this->asf,
            'bdp' => $this->bdp,
            'impic' => $this->impic,
            default => throw new InvalidArgumentException("Fonte externa desconhecida: {$source}"),
        };
    }
}

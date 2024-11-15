<?php

namespace App\Enums;


enum PolicyStatusEnum: int
{
    case ACTIVE = 1;
    case CANCELED = 7;

    public function label(): string
    {
        return match ($this) {
            self::ACTIVE => 'Em vigor',
            self::CANCELED => 'Cancelada',
        };
    }
}

<?php

namespace App\Services\MidaMeet\Finance;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

final class Decimal
{
    public static function add(string $a, string $b, int $scale = 12): string
    {
        return BigDecimal::of($a)->plus($b)->toScale($scale, RoundingMode::DOWN)->__toString();
    }

    public static function mul(string $a, string $b, int $scale = 12): string
    {
        return BigDecimal::of($a)->multipliedBy($b)->toScale($scale, RoundingMode::DOWN)->__toString();
    }

    public static function cmp(string $a, string $b, int $scale = 12): int
    {
        return BigDecimal::of($a)->compareTo($b);
    }

    public static function money(string $value, int $scale = 2): string
    {
        return BigDecimal::of($value)->toScale($scale, RoundingMode::HALF_UP)->__toString();
    }
}

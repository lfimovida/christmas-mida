<?php

namespace App\Services\MidaMeet\Finance;

final class Tariff
{
    public function __construct(
        public readonly string $provider,
        public readonly string $service,
        public readonly string $model,
        public readonly string $unit,
        public readonly string $currency,
        public readonly string $price,
        public readonly ?string $effectiveFrom = null,
        public readonly ?string $effectiveUntil = null,
        public readonly string $provenance = 'synthetic',
        public readonly string $version = '1',
        public readonly int $moneyScale = 2,
    ) {
        if (! preg_match('/^[A-Z]{3}$/D', $this->currency) || ! preg_match('/^\d+(?:\.\d+)?$/D', $this->price) || $moneyScale < 0 || $moneyScale > 8) {
            throw new \InvalidArgumentException('Invalid currency or decimal price');
        }
        foreach ([$provider, $service, $model, $unit, $provenance, $version] as $value) {
            if (trim($value) === '') {
                throw new \InvalidArgumentException('Tariff dimensions and provenance are required');
            }
        }
        $from = $effectiveFrom !== null ? self::date($effectiveFrom) : null;
        $until = $effectiveUntil !== null ? self::date($effectiveUntil) : null;
        if ($from && $until && $until <= $from) {
            throw new \InvalidArgumentException('Invalid tariff interval');
        }
    }

    public static function fromSnapshot(array $snapshot): self
    {
        foreach (['provider', 'service', 'model', 'unit', 'currency', 'price', 'provenance', 'version'] as $key) {
            if (! is_string($snapshot[$key] ?? null)) {
                throw new \InvalidArgumentException('Incomplete tariff snapshot');
            }
        }

        return new self($snapshot['provider'], $snapshot['service'], $snapshot['model'], $snapshot['unit'], $snapshot['currency'], $snapshot['price'],
            $snapshot['effectiveFrom'] ?? null, $snapshot['effectiveUntil'] ?? null, $snapshot['provenance'], $snapshot['version'], $snapshot['moneyScale'] ?? 2);
    }

    public function snapshot(): array
    {
        return get_object_vars($this);
    }

    public function appliesTo(array $usage): bool
    {
        foreach (['provider', 'service', 'model', 'currency'] as $key) {
            if (($usage[$key] ?? null) !== $this->{$key}) {
                return false;
            }
        }
        $at = $usage['at'] ?? $usage['from'] ?? null;
        if ($at === null) {
            return $this->effectiveFrom === null && $this->effectiveUntil === null;
        }
        try {
            $point = self::date($at);
            $from = $this->effectiveFrom ? self::date($this->effectiveFrom) : null;
            $until = $this->effectiveUntil ? self::date($this->effectiveUntil) : null;
        } catch (\Exception) {
            return false;
        }
        if (($from && $point < $from) || ($until && $point >= $until)) {
            return false;
        }
        if (isset($usage['until'])) {
            try {
                $end = self::date($usage['until']);
            } catch (\Exception) {
                return false;
            }
            if ($end <= $point || ($until && $end > $until)) {
                return false;
            }
        }

        return true;
    }

    public static function date(string $value): \DateTimeImmutable
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}(?:T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2}))?$/D', $value)) {
            throw new \InvalidArgumentException('Invalid timestamp');
        }
        $date = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        $errors = \DateTimeImmutable::getLastErrors();
        if ($errors && ($errors['warning_count'] || $errors['error_count'])) {
            throw new \InvalidArgumentException('Invalid timestamp');
        }

        return $date->setTimezone(new \DateTimeZone('UTC'));
    }
}

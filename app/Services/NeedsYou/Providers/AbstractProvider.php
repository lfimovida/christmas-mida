<?php

namespace App\Services\NeedsYou\Providers;

use App\Services\NeedsYou\Contracts\NeedsYouProvider;
use App\Services\NeedsYou\NeedsYouGroup;
use App\Services\NeedsYou\NeedsYouItem;
use App\Services\NeedsYou\Support\Thresholds;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * LF-1710 — o que todos os fornecedores partilham: construir o grupo, contar
 * idades em dias/horas e o plural em pt-PT.
 */
abstract class AbstractProvider implements NeedsYouProvider
{
    public function mode(): string
    {
        return self::MODE_RECORD;
    }

    /** @param  list<NeedsYouItem>  $items */
    protected function group(int $count, array $items, ?string $moreUrl = null): NeedsYouGroup
    {
        if ($count < 1 || $items === []) {
            return $this->empty();
        }

        return new NeedsYouGroup($this->key(), $this->label(), $this->mode(), $count, array_values($items), $moreUrl);
    }

    protected function empty(): NeedsYouGroup
    {
        return NeedsYouGroup::empty($this->key(), $this->label(), $this->mode());
    }

    /** Um agregado: uma linha só, com a contagem no texto. */
    protected function single(NeedsYouItem $item, int $count = 1): NeedsYouGroup
    {
        return $this->group($count, [$item]);
    }

    protected function now(): Carbon
    {
        return Carbon::now(Thresholds::TIMEZONE);
    }

    protected function daysSince(mixed $at): int
    {
        $at = $this->carbon($at);

        return $at === null ? 0 : max(0, (int) $at->diffInDays($this->now()));
    }

    protected function hoursSince(mixed $at): int
    {
        $at = $this->carbon($at);

        return $at === null ? 0 : max(0, (int) $at->diffInHours($this->now()));
    }

    protected function carbon(mixed $at): ?CarbonInterface
    {
        if ($at === null || $at === '') {
            return null;
        }

        return $at instanceof CarbonInterface ? $at : Carbon::parse($at);
    }

    /** «1 lead» / «3 leads». */
    protected function plural(int $n, string $one, string $many): string
    {
        return $n . ' ' . ($n === 1 ? $one : $many);
    }

    /** «há 1 dia» / «há 3 dias» / «hoje». */
    protected function agoDays(int $days): string
    {
        return $days < 1 ? 'hoje' : 'há ' . $this->plural($days, 'dia', 'dias');
    }
}

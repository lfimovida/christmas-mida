<?php

namespace App\Support;

use App\Models\AccountHolder;
use App\Models\FundingProposal;
use Illuminate\Support\Collection;

/**
 * How a credit process names its holders on screen, in notes, in WhatsApp and
 * in the documents sent to banks.
 *
 * A private-person process has a «1.º titular» and at most a «2.º titular». A
 * company process (LF-1494) has its managing partners, numbered in the order
 * they were registered: «Sócio-gerente 1, 2, 3…». The order is the one the
 * process page uses (first holder first, then by id), so a number means the
 * same person everywhere.
 */
class HolderLabel
{
    /**
     * account_holder_id => label, for every holder of the process.
     *
     * @param  string  $style  'ordinal' («1.º titular») or 'title' («1º Titular»)
     * @return array<int, string>
     */
    public static function map(?FundingProposal $details, string $style = 'ordinal'): array
    {
        if (! $details) {
            return [];
        }

        return self::forHolders($details->accountHolders ?? collect(), FinancingType::isCompany($details->financing_type), $style);
    }

    /**
     * @param  Collection<int, AccountHolder>  $holders
     * @return array<int, string>
     */
    public static function forHolders(Collection $holders, bool $isCompany, string $style = 'ordinal'): array
    {
        $labels = [];
        $ordered = $holders->sortBy([['first_holder', 'desc'], ['id', 'asc']])->values();
        foreach ($ordered as $i => $holder) {
            $labels[(int) $holder->id] = $isCompany
                ? 'Sócio-gerente ' . ($i + 1)
                : self::privateLabel((bool) $holder->first_holder, $style);
        }

        return $labels;
    }

    private static function privateLabel(bool $first, string $style): string
    {
        if ($style === 'title') {
            return $first ? '1º Titular' : '2º Titular';
        }

        return $first ? '1.º titular' : '2.º titular';
    }
}

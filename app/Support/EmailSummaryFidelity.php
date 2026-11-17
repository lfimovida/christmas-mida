<?php

namespace App\Support;

/** Presentation policy, never a claim that model output is factually checked. */
final class EmailSummaryFidelity
{
    public const NOTICE = 'Gerado por IA — não validado. Confirmar no email original.';

    public const METADATA = [
        'fidelity' => 'unverified',
        'requires_review' => true,
        'notice' => self::NOTICE,
    ];

    public static function withoutNotice(string $text): string
    {
        $text = trim($text);
        while (str_starts_with($text, self::NOTICE)) {
            $text = ltrim(substr($text, strlen(self::NOTICE)));
        }

        return $text;
    }

    public static function label(string $text): string
    {
        return self::NOTICE."\n\n".self::withoutNotice($text);
    }
}

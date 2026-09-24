<?php

namespace App\Services\Mida\External;

use RuntimeException;

/**
 * The official site answered, but with an anti-bot interstitial instead of the
 * document it publishes. We surface this as its own failure so an operator can
 * tell "the institution is shielding automated access" apart from "the page
 * changed and the parser no longer recognises it". We never try to solve or
 * evade the challenge: the only legitimate fixes are an allowlist agreed with
 * the institution or an official feed they choose to publish.
 */
class MidaOfficialSourceBlocked extends RuntimeException
{
    public static function for(string $institution, string $url, string $mechanism): self
    {
        return new self(
            "{$institution} respondeu com uma proteção anti-robô ({$mechanism}) em {$url}. "
            .'O acesso automatizado está bloqueado na origem; não é contornado.'
        );
    }
}

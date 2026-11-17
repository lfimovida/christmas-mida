<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * #691 F4: the titular's RGPD consent does not allow the CC OCR. Carries only
 * the fixed pt-PT reason from Proposal::citizenCardOcrConsentRefusal() — never
 * document or provider data — so the endpoint can show it as is.
 */
class CitizenCardConsentRefused extends RuntimeException
{
}

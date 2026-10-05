<?php

namespace Tests\Unit;

use App\Services\WhatsAppService;
use PHPUnit\Framework\TestCase;

/**
 * The RGPD opt-in gate is the guarantee that no client is ever messaged via
 * WhatsApp without an explicit opt-in AND a usable phone number.
 */
class WhatsAppOptInGateTest extends TestCase
{
    public function test_opt_in_true_with_valid_phone_passes(): void
    {
        $this->assertTrue(WhatsAppService::optInSatisfied(true, '912345678'));
        $this->assertTrue(WhatsAppService::optInSatisfied(true, '+351 912 345 678'));
    }

    public function test_opt_in_false_never_passes(): void
    {
        $this->assertFalse(WhatsAppService::optInSatisfied(false, '912345678'));
    }

    public function test_opt_in_null_never_passes(): void
    {
        $this->assertFalse(WhatsAppService::optInSatisfied(null, '912345678'));
    }

    public function test_opt_in_true_but_no_usable_phone_fails(): void
    {
        $this->assertFalse(WhatsAppService::optInSatisfied(true, null));
        $this->assertFalse(WhatsAppService::optInSatisfied(true, ''));
        $this->assertFalse(WhatsAppService::optInSatisfied(true, '123'));
        $this->assertFalse(WhatsAppService::optInSatisfied(true, 'sem número'));
    }
}

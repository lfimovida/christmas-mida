<?php

namespace Tests\Unit;

use App\Support\PhoneNumber;
use PHPUnit\Framework\TestCase;

class PhoneNumberTest extends TestCase
{
    public function test_bare_national_mobile_is_prefixed_with_351(): void
    {
        $this->assertSame('+351912345678', PhoneNumber::toE164('912345678'));
    }

    public function test_spaces_and_separators_are_stripped(): void
    {
        $this->assertSame('+351912345678', PhoneNumber::toE164('912 345 678'));
        $this->assertSame('+351912345678', PhoneNumber::toE164('912-345-678'));
        $this->assertSame('+351912345678', PhoneNumber::toE164('912.345.678'));
    }

    public function test_national_landline_is_supported(): void
    {
        // PT landlines are also 9 digits (Lisbon 21…).
        $this->assertSame('+351211234567', PhoneNumber::toE164('211234567'));
    }

    public function test_plus_prefixed_pt_number_is_kept(): void
    {
        $this->assertSame('+351912345678', PhoneNumber::toE164('+351 912 345 678'));
        $this->assertSame('+351912345678', PhoneNumber::toE164('(+351) 912-345-678'));
    }

    public function test_double_zero_international_prefix_is_normalised(): void
    {
        $this->assertSame('+351912345678', PhoneNumber::toE164('00351912345678'));
        $this->assertSame('+351912345678', PhoneNumber::toE164('00 351 912 345 678'));
    }

    public function test_country_code_without_plus_is_normalised(): void
    {
        $this->assertSame('+351912345678', PhoneNumber::toE164('351912345678'));
    }

    public function test_foreign_qualified_number_is_preserved(): void
    {
        // A number that already carries a (non-PT) country code is kept as-is.
        $this->assertSame('+34600000000', PhoneNumber::toE164('+34 600 000 000'));
    }

    public function test_empty_and_null_and_junk_return_null(): void
    {
        $this->assertNull(PhoneNumber::toE164(null));
        $this->assertNull(PhoneNumber::toE164(''));
        $this->assertNull(PhoneNumber::toE164('   '));
        $this->assertNull(PhoneNumber::toE164('abc'));
    }

    public function test_too_short_number_returns_null(): void
    {
        $this->assertNull(PhoneNumber::toE164('123'));
        $this->assertNull(PhoneNumber::toE164('+351 912')); // 6 digits after CC
    }

    public function test_unattributable_length_without_country_code_returns_null(): void
    {
        // 10 un-prefixed digits: neither a PT national number (9) nor 351+9.
        $this->assertNull(PhoneNumber::toE164('1234567890'));
    }
}

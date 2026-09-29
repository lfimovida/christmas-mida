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

    /**
     * The formats that actually arrive from the wizard's free-text field, in
     * one place. Whatever a client types, the Meta Cloud API only ever accepts
     * one form, so every one of these has to land on the same E.164 string.
     */
    public function test_the_real_world_pt_formats_all_collapse_to_one_e164_string(): void
    {
        $written = [
            '912345678',
            '912 345 678',
            '912-345-678',
            '912.345.678',
            '91 23 45 678',
            '+351912345678',
            '+351 912 345 678',
            '(+351) 912 345 678',
            '00351912345678',
            '00 351 912 345 678',
            '351912345678',
            '351 912 345 678',
            "  912345678  ",
            "912\t345\t678",
        ];

        foreach ($written as $raw) {
            $this->assertSame('+351912345678', PhoneNumber::toE164($raw), var_export($raw, true));
        }
    }

    /**
     * And the inputs that must NOT be guessed at. A phone field that a client
     * used as a notes field is the common case, and inventing a number from it
     * would send this client's credit-process links to a stranger.
     */
    public function test_free_text_that_is_not_a_number_is_refused_rather_than_guessed(): void
    {
        $junk = [
            'sem número',
            'n/a',
            'ver email',
            '---',
            '+',
            '00',
            '912 345 67',        // 8 digits — one short
            '912 345 6789',      // 10 digits — one too many
        ];

        foreach ($junk as $raw) {
            $this->assertNull(PhoneNumber::toE164($raw), var_export($raw, true));
        }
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

    /**
     * The +351 is only ever INFERRED for a number that looks Portuguese.
     *
     * "612345678" is a perfectly ordinary Spanish mobile, and nine digits long
     * like every PT number. Blanket-prefixing it produced "+351612345678" —
     * which is not that person: it is either nobody or, worse, a real
     * Portuguese subscriber who would then receive this client's messages, and
     * whose own inbound messages would attach to that client's process.
     */
    public function test_a_nine_digit_number_that_is_not_portuguese_is_not_coerced_to_351(): void
    {
        $this->assertNull(PhoneNumber::toE164('612345678'));  // ES mobile
        $this->assertNull(PhoneNumber::toE164('712345678'));  // no PT 7xx range
        $this->assertNull(PhoneNumber::toE164('412345678'));  // no PT 4xx range
        // 9x is a PT mobile only for x in 1/2/3/6.
        $this->assertNull(PhoneNumber::toE164('945678901'));
        $this->assertNull(PhoneNumber::toE164('905678901'));
    }

    public function test_every_real_pt_shape_still_normalises(): void
    {
        foreach (['912345678', '922345678', '932345678', '962345678'] as $mobile) {
            $this->assertSame('+351' . $mobile, PhoneNumber::toE164($mobile), $mobile);
        }
        // Geographic landlines (21 Lisboa, 22 Porto, 253 Braga…) and the
        // nomadic/VoIP 30/31 ranges.
        foreach (['211234567', '221234567', '253123456', '301234567', '311234567'] as $landline) {
            $this->assertSame('+351' . $landline, PhoneNumber::toE164($landline), $landline);
        }
    }

    /**
     * The same restraint applies to the "351…" shape typed without a "+": the
     * country code is still being inferred from a prefix that could equally be
     * the start of some other country's number.
     */
    public function test_an_unprefixed_351_number_must_also_look_portuguese(): void
    {
        $this->assertSame('+351912345678', PhoneNumber::toE164('351912345678'));
        $this->assertNull(PhoneNumber::toE164('351612345678'));
    }

    /**
     * A country code the caller stated explicitly is never second-guessed — we
     * have no numbering plan for the rest of the world and must not pretend to.
     */
    public function test_an_explicit_country_code_is_trusted_even_when_it_is_not_pt(): void
    {
        $this->assertSame('+34612345678', PhoneNumber::toE164('+34 612 345 678'));
        $this->assertSame('+34612345678', PhoneNumber::toE164('0034612345678'));
    }

    // ---- Meta's webhook sender (already country-code-qualified) ----------

    public function test_meta_sender_digits_normalise_through_the_same_rules(): void
    {
        $this->assertSame('+351912345678', PhoneNumber::fromInternationalDigits('351912345678'));
        $this->assertSame('+351912345678', PhoneNumber::fromInternationalDigits('+351912345678'));
        // A foreign sender keeps his own country code — he is qualified, so no
        // PT plan check applies.
        $this->assertSame('+34612345678', PhoneNumber::fromInternationalDigits('34612345678'));
    }

    /**
     * The '+' . ltrim() shortcut this replaces turned a "00"-prefixed sender
     * into "+00351…" — a plausible-looking 14-digit string addressed to nobody.
     */
    public function test_meta_sender_with_the_00_access_prefix_is_not_mangled(): void
    {
        $this->assertSame('+351912345678', PhoneNumber::fromInternationalDigits('00351912345678'));
    }

    public function test_meta_sender_junk_returns_null(): void
    {
        $this->assertNull(PhoneNumber::fromInternationalDigits(null));
        $this->assertNull(PhoneNumber::fromInternationalDigits(''));
        $this->assertNull(PhoneNumber::fromInternationalDigits('abc'));
        $this->assertNull(PhoneNumber::fromInternationalDigits('12'));
    }
}

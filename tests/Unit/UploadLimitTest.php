<?php

namespace Tests\Unit;

use App\Support\UploadLimit;
use PHPUnit\Framework\TestCase;

/**
 * LF-100061 — php.ini shorthand parsing and the effective video upload limit
 * (min of app config, upload_max_filesize and post_max_size).
 */
class UploadLimitTest extends TestCase
{
    public function test_ini_to_mb_parses_shorthand_sizes(): void
    {
        $this->assertSame(512, UploadLimit::iniToMb('512M'));
        $this->assertSame(2048, UploadLimit::iniToMb('2G'));
        $this->assertSame(1, UploadLimit::iniToMb('1024K'));
        $this->assertSame(8, UploadLimit::iniToMb('8M'));
        $this->assertSame(516, UploadLimit::iniToMb('516M'));
        // Lowercase suffixes are valid ini shorthand too.
        $this->assertSame(512, UploadLimit::iniToMb('512m'));
        $this->assertSame(2048, UploadLimit::iniToMb('2g'));
        // Plain byte values.
        $this->assertSame(512, UploadLimit::iniToMb('536870912'));
        // Sub-MB values floor to 0 MB.
        $this->assertSame(0, UploadLimit::iniToMb('500K'));
    }

    public function test_ini_to_mb_treats_empty_zero_and_negative_as_unlimited(): void
    {
        $this->assertNull(UploadLimit::iniToMb(null));
        $this->assertNull(UploadLimit::iniToMb(''));
        $this->assertNull(UploadLimit::iniToMb('0'));
        $this->assertNull(UploadLimit::iniToMb('-1'));
    }

    public function test_effective_limit_is_min_of_config_and_php_limits(): void
    {
        // The production incident: app promised 2 GB but PHP only accepted 512M/516M.
        $this->assertSame(512, UploadLimit::effectiveVideoUploadMb(2048, '512M', '516M'));

        // Config lower than PHP: config wins.
        $this->assertSame(64, UploadLimit::effectiveVideoUploadMb(64, '2G', '2G'));

        // post_max_size is the bottleneck.
        $this->assertSame(100, UploadLimit::effectiveVideoUploadMb(2048, '2G', '100M'));
    }

    public function test_effective_limit_ignores_unlimited_php_values(): void
    {
        $this->assertSame(2048, UploadLimit::effectiveVideoUploadMb(2048, '0', '-1'));

        // Everything unlimited: falls back to the 2 GB product cap.
        $this->assertSame(2048, UploadLimit::effectiveVideoUploadMb(0, '0', ''));
    }
}

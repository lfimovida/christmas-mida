<?php

namespace Tests\Unit;

use Database\Seeders\CapabilitiesSeeder;
use PHPUnit\Framework\TestCase;

/**
 * LF-100495 (t44 MED-1, 22/11) — WHO holds each capability is frozen in
 * tests/fixtures/capability_grants.json. Once an area answers by `can:`, the
 * parity test only compares the route with its own capability, so a role added
 * to GRANTS would pass every test. Any change to who holds what must show in a
 * PR as a change to this file too, where a reviewer reads it.
 *
 * To change it on purpose: CAPABILITY_GRANTS_WRITE=1 vendor/bin/phpunit tests/Unit/CapabilityGrantsSnapshotTest.php
 */
class CapabilityGrantsSnapshotTest extends TestCase
{
    private const SNAPSHOT = __DIR__.'/../fixtures/capability_grants.json';

    /** @return array<string, list<string>> */
    private static function grants(): array
    {
        $grants = [];
        foreach (CapabilitiesSeeder::GRANTS as $capability => $roles) {
            $roles = array_values(array_unique($roles));
            sort($roles);
            $grants[$capability] = $roles;
        }
        ksort($grants);

        return $grants;
    }

    public function test_who_holds_each_capability_equals_the_frozen_snapshot(): void
    {
        $grants = self::grants();

        if (getenv('CAPABILITY_GRANTS_WRITE') === '1') {
            file_put_contents(self::SNAPSHOT, json_encode($grants, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
            $this->markTestSkipped('capability_grants.json rewritten: '.count($grants).' capabilities.');
        }

        $this->assertFileExists(self::SNAPSHOT);
        $frozen = json_decode((string) file_get_contents(self::SNAPSHOT), true);
        $this->assertIsArray($frozen);
        $this->assertGreaterThan(50, count($frozen), 'anchor: the snapshot was read');

        $diff = [];
        foreach (array_unique(array_merge(array_keys($frozen), array_keys($grants))) as $capability) {
            $was = $frozen[$capability] ?? null;
            $now = $grants[$capability] ?? null;
            if ($was === $now) {
                continue;
            }
            $added = array_values(array_diff($now ?? [], $was ?? []));
            $removed = array_values(array_diff($was ?? [], $now ?? []));
            $diff[] = $capability.': '.($was === null ? 'new' : ($now === null ? 'removed' : '')).
                ($added ? ' +'.implode(' +', $added) : '').($removed ? ' -'.implode(' -', $removed) : '');
        }

        $this->assertSame([], $diff, "CapabilitiesSeeder::GRANTS changed who holds a capability. If it is on purpose, rewrite the snapshot (see the class comment) so the change shows in the PR:\n".implode("\n", $diff));
    }
}

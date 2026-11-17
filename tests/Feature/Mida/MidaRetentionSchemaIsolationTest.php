<?php

namespace Tests\Feature\Mida;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MidaRetentionSchemaIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_retention_clock_is_ready_after_database_truncation_tests(): void
    {
        $this->assertTrue(DB::table('mida_memory_retention_state')->where('id', 1)->where('ready', true)->exists());
    }
}

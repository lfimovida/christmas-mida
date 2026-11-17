<?php

namespace Tests\Unit;

use App\Models\News;
use Carbon\Carbon;
use Tests\TestCase;

/**
 * LF-100369 G11 — o carrossel escreve «há {time_elapsed}». O modelo devolvia
 * «1 anos atrás» e «2 anoss atrás»: plural errado e «há … atrás».
 */
class NewsTimeElapsedTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function elapsed(string $publishedAt): string
    {
        Carbon::setTestNow(Carbon::parse('2026-09-27 12:00:00'));
        $news = new News();
        $news->published_at = Carbon::parse($publishedAt);

        return $news->time_elapsed;
    }

    public function test_singular_and_plural_without_atras(): void
    {
        $this->assertSame('1 ano', $this->elapsed('2025-09-01 12:00:00'));
        $this->assertSame('2 anos', $this->elapsed('2024-08-01 12:00:00'));
        $this->assertSame('1 dia', $this->elapsed('2026-09-26 11:00:00'));
        $this->assertSame('87 dias', $this->elapsed('2026-07-02 12:00:00'));
        $this->assertSame('3 horas', $this->elapsed('2026-09-27 09:00:00'));
        $this->assertSame('1 minuto', $this->elapsed('2026-09-27 11:59:00'));
    }

    public function test_just_now_reads_after_ha(): void
    {
        $this->assertSame('poucos instantes', $this->elapsed('2026-09-27 12:00:00'));
    }
}

<?php

namespace Tests\Feature\Mida;

use App\Http\Controllers\EmailAiSummaryController;
use App\Models\User;
use App\Services\Mida\MidaEmailContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Exercise the integration's TIMESTAMP schema without migrating permanent tables. */
class MidaMailboxVisitSqlTimezoneTest extends TestCase
{
    private string $timezone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->timezone = DB::selectOne('SELECT @@session.time_zone AS timezone', [], false)->timezone;
        config(['app.timezone' => 'Europe/Lisbon']);
    }

    protected function tearDown(): void
    {
        try {
            Carbon::setTestNow();
            DB::statement('DROP TEMPORARY TABLE IF EXISTS email_mailbox_visits');
            DB::statement('SET SESSION time_zone = ?', [$this->timezone]);
        } finally {
            parent::tearDown();
        }
    }

    public static function visits(): array
    {
        $cases = [];
        $instants = [
            'winter' => ['2026-01-15T12:00:00Z', '2026-01-15T14:00:00Z'],
            'summer' => ['2026-06-01T11:00:00Z', '2026-06-01T13:00:00Z'],
            'before spring' => ['2026-03-29T00:30:00Z', '2026-03-29T00:45:00Z'],
            'across spring' => ['2026-03-29T00:30:00Z', '2026-03-29T02:30:00Z'],
            'spring gap' => ['2026-03-29T01:30:00Z', '2026-03-29T02:30:00Z'],
            'before autumn' => ['2026-10-24T23:00:00Z', '2026-10-24T23:45:00Z'],
            'across autumn' => ['2026-10-24T23:00:00Z', '2026-10-25T03:00:00Z'],
            'first repeated hour' => ['2026-10-25T00:30:00Z', '2026-10-25T03:00:00Z'],
            'second repeated hour' => ['2026-10-25T01:30:00Z', '2026-10-25T03:00:00Z'],
            'after autumn' => ['2026-10-25T02:00:00Z', '2026-10-25T03:00:00Z'],
        ];
        foreach (['InnoDB', 'MyISAM'] as $engine) {
            foreach (['+00:00', '+01:00', 'SYSTEM'] as $zone) {
                foreach ($instants as $name => [$start, $end]) {
                    $cases[$engine.' '.$zone.' '.$name] = [$engine, $zone, $start, $end];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('visits')]
    public function test_writer_reader_and_snapshot_use_utc_without_leaking_session_state(string $engine, string $zone, string $start, string $end): void
    {
        DB::statement("CREATE TEMPORARY TABLE email_mailbox_visits (user_id BIGINT UNSIGNED PRIMARY KEY, visited_at TIMESTAMP NULL) ENGINE={$engine}");
        DB::statement('SET SESSION time_zone = ?', [$zone]);
        $pdo = DB::connection()->getPdo();
        $user = new User;
        $user->id = 900001;
        Carbon::setTestNow(Carbon::parse($start));
        $first = EmailAiSummaryController::visit($user->id);
        $this->assertTrue($first['first_visit']);
        $this->assertNull($first['from']);
        $this->assertSame($zone, DB::selectOne('SELECT @@session.time_zone AS timezone', [], false)->timezone);
        $row = DB::selectOne("SET STATEMENT time_zone = '+00:00' FOR SELECT visited_at, UNIX_TIMESTAMP(visited_at) AS epoch FROM email_mailbox_visits WHERE user_id = ?", [$user->id], false);
        $this->assertSame(Carbon::parse($start)->format('Y-m-d H:i:s'), $row->visited_at);
        $this->assertSame(Carbon::parse($start)->getTimestamp(), (int) $row->epoch);

        // Reuse the same PDO under a different SQL zone between write and read.
        $readZone = $zone === 'SYSTEM' ? '+01:00' : 'SYSTEM';
        DB::statement('SET SESSION time_zone = ?', [$readZone]);
        Carbon::setTestNow(Carbon::parse($end));
        $method = new \ReflectionMethod(MidaEmailContext::class, 'period');
        [$from, $to] = $method->invoke(app(MidaEmailContext::class), ['period' => 'since_last_visit'], $user);
        $this->assertSame(Carbon::parse($start)->getTimestamp(), $from->getTimestamp());
        $this->assertSame(Carbon::parse($end)->getTimestamp(), $to->getTimestamp());
        $this->assertSame($readZone, DB::selectOne('SELECT @@session.time_zone AS timezone', [], false)->timezone);

        $next = EmailAiSummaryController::visit($user->id);
        $this->assertFalse($next['first_visit']);
        $this->assertSame(Carbon::parse($start)->setTimezone('Europe/Lisbon')->toIso8601String(), $next['from']);
        $this->assertSame(Carbon::parse($end)->setTimezone('Europe/Lisbon')->toIso8601String(), $next['to']);
        Carbon::setTestNow(Carbon::parse($end)->addMinute());
        $this->assertSame($next, EmailAiSummaryController::visit($user->id, $next['snapshot']));
        $this->assertSame($end, Carbon::parse(DB::selectOne("SET STATEMENT time_zone = '+00:00' FOR SELECT visited_at FROM email_mailbox_visits WHERE user_id = ?", [$user->id], false)->visited_at, 'UTC')->format('Y-m-d\TH:i:s\Z'));
        $this->assertSame($readZone, DB::selectOne('SELECT @@session.time_zone AS timezone', [], false)->timezone);
        $this->assertSame($pdo, DB::connection()->getPdo());
    }

    public static function sessions(): array
    {
        return [['+00:00'], ['+01:00'], ['SYSTEM']];
    }

    #[DataProvider('sessions')]
    public function test_sql_errors_do_not_change_the_reused_session(string $zone): void
    {
        DB::statement('CREATE TEMPORARY TABLE email_mailbox_visits (user_id BIGINT UNSIGNED PRIMARY KEY, visited_at TIMESTAMP NULL, CHECK (visited_at IS NULL)) ENGINE=InnoDB');
        DB::statement('SET SESSION time_zone = ?', [$zone]);
        $pdo = DB::connection()->getPdo();
        $user = new User;
        $user->id = 900001;
        Carbon::setTestNow(Carbon::parse('2026-03-29T01:30:00Z'));
        foreach (['writer', 'reader'] as $path) {
            if ($path === 'reader') {
                DB::statement('DROP TEMPORARY TABLE email_mailbox_visits');
                DB::statement('CREATE TEMPORARY TABLE email_mailbox_visits (user_id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
            }
            try {
                if ($path === 'writer') {
                    EmailAiSummaryController::visit($user->id);
                } else {
                    (new \ReflectionMethod(MidaEmailContext::class, 'period'))->invoke(app(MidaEmailContext::class), ['period' => 'since_last_visit'], $user);
                }
                $this->fail('The invalid schema must reject the query.');
            } catch (\Illuminate\Database\QueryException $exception) {
                $this->assertStringContainsString('visited_at', $exception->getMessage());
                $this->assertStringContainsString("SET STATEMENT time_zone = '+00:00'", $exception->getMessage());
                $this->assertSame($zone, DB::selectOne('SELECT @@session.time_zone AS timezone', [], false)->timezone);
                $this->assertSame(0, DB::connection()->transactionLevel());
                $this->assertSame($pdo, DB::connection()->getPdo());
            }
        }
    }
}

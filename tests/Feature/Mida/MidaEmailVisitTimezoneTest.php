<?php

namespace Tests\Feature\Mida;

use App\Http\Controllers\EmailAiSummaryController;
use App\Models\ProcessEmail;
use App\Services\Mida\MidaEmailContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

class MidaEmailVisitTimezoneTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        config(['app.timezone' => 'Europe/Lisbon', 'services.mida.email_context_enabled' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public static function intervals(): array
    {
        return [
            'winter' => ['2026-01-15T12:00:00Z', '2026-01-15T14:00:00Z'],
            'summer' => ['2026-06-01T11:00:00Z', '2026-06-01T13:00:00Z'],
            'before spring change' => ['2026-03-29T00:30:00Z', '2026-03-29T00:45:00Z'],
            'across spring change' => ['2026-03-29T00:30:00Z', '2026-03-29T02:30:00Z'],
            'after spring change' => ['2026-03-29T01:30:00Z', '2026-03-29T02:30:00Z'],
            'before autumn change' => ['2026-10-24T23:00:00Z', '2026-10-24T23:45:00Z'],
            'across autumn change' => ['2026-10-24T23:00:00Z', '2026-10-25T03:00:00Z'],
            'after autumn change' => ['2026-10-25T02:00:00Z', '2026-10-25T03:00:00Z'],
        ];
    }

    #[DataProvider('intervals')]
    public function test_real_visit_writer_and_reader_preserve_instants_and_exclusive_inclusive_bounds(string $visit, string $end): void
    {
        $user = $this->staff('CreditTeamManager', 'visit-timezone@example.test');
        [$proposal] = $this->creditProcess($user, 'SYN-VISIT-TIMEZONE');
        $start = Carbon::parse($visit)->setTimezone('Europe/Lisbon');
        $to = Carbon::parse($end)->setTimezone('Europe/Lisbon');
        Carbon::setTestNow($start);
        EmailAiSummaryController::visit($user->id);
        $stored = DB::selectOne("SET STATEMENT time_zone = '+00:00' FOR SELECT visited_at FROM email_mailbox_visits WHERE user_id = ?", [$user->id], false)->visited_at;
        $this->assertSame($start->copy()->utc()->format('Y-m-d H:i:s'), $stored);

        $expected = [];
        foreach ([$start->copy()->subSecond(), $start, $start->copy()->addSecond(), $to, $to->copy()->addSecond()] as $index => $sentAt) {
            $email = ProcessEmail::create([
                'proposal_id' => $proposal->id, 'user_id' => $user->id,
                'direction' => 'in', 'matched_by' => 'token',
                'message_id_hash' => sha1('visit-timezone-'.$index),
                'subject' => 'Synthetic boundary '.$index, 'body_text' => 'Synthetic local content '.$index,
                'sent_at' => $sentAt,
            ]);
            if ($index === 2 || $index === 3) {
                $expected[] = $email->id;
            }
        }

        Carbon::setTestNow($to);
        $context = app(MidaEmailContext::class)->read($user, ['process_id' => $proposal->id, 'period' => 'since_last_visit']);
        $this->assertSame($expected, array_column($context['content']['emails'], 'source_id'));
        $this->assertSame($start->toIso8601String(), $context['content']['from']);
        $this->assertSame($to->toIso8601String(), $context['content']['to']);
        $this->assertSame($stored, DB::selectOne("SET STATEMENT time_zone = '+00:00' FOR SELECT visited_at FROM email_mailbox_visits WHERE user_id = ?", [$user->id], false)->visited_at);
    }

    public static function ambiguousBounds(): array
    {
        return [
            'visit in first repeated hour' => ['2026-10-25T00:30:00Z', '2026-10-25T03:00:00Z'],
            'visit in second repeated hour' => ['2026-10-25T01:30:00Z', '2026-10-25T03:00:00Z'],
            'end in first repeated hour' => ['2026-10-24T23:30:00Z', '2026-10-25T00:30:00Z'],
            'end in second repeated hour' => ['2026-10-24T23:30:00Z', '2026-10-25T01:30:00Z'],
        ];
    }

    #[DataProvider('ambiguousBounds')]
    public function test_repeated_local_source_hour_still_requires_unambiguous_bounds(string $visit, string $end): void
    {
        $user = $this->staff('CreditTeamManager', 'ambiguous-visit@example.test');
        [$proposal] = $this->creditProcess($user, 'SYN-AMBIGUOUS-VISIT');
        Carbon::setTestNow(Carbon::parse($visit));
        EmailAiSummaryController::visit($user->id);
        Carbon::setTestNow(Carbon::parse($end));
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Escolhe limites fora da hora repetida');
        app(MidaEmailContext::class)->read($user, ['process_id' => $proposal->id, 'period' => 'since_last_visit']);
    }
}

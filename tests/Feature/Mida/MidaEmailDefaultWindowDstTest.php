<?php

namespace Tests\Feature\Mida;

use App\Models\ProcessEmail;
use App\Services\Mida\MidaEmailContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-101146 — the default «last 30 days» window of Mida's email context. Thirty
 * days after the autumn change, for one hour (01:00–02:00Z on 24/11/2026), that
 * default start fell in the repeated hour of 25/10 and the summary was refused.
 * Synthetic people and emails only.
 */
class MidaEmailDefaultWindowDstTest extends TestCase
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

    public static function nowsThirtyDaysAfterTheRepeatedHour(): array
    {
        return [
            'start of the hour' => ['2026-11-24T01:00:00Z'],
            'middle of the hour (t41 triage)' => ['2026-11-24T01:30:00Z'],
            'last second of the hour' => ['2026-11-24T01:59:59Z'],
        ];
    }

    #[DataProvider('nowsThirtyDaysAfterTheRepeatedHour')]
    public function test_the_default_window_steps_out_of_the_repeated_hour_and_keeps_its_emails(string $now): void
    {
        $user = $this->staff('CreditTeamManager', 'dst-default@example.test');
        [$proposal] = $this->creditProcess($user, 'SYN-DST-DEFAULT');
        Carbon::setTestNow(Carbon::parse($now));

        $before = $this->email($proposal, $user, 'before', Carbon::parse('2026-10-24T23:30:00Z'));    // 00:30 local, before the hour
        $firstCopy = $this->email($proposal, $user, 'first', Carbon::parse('2026-10-25T00:30:00Z')); // 01:30 local, summer time
        $secondCopy = $this->email($proposal, $user, 'second', Carbon::parse('2026-10-25T01:30:00Z')); // 01:30 local, winter time
        $recent = $this->email($proposal, $user, 'recent', Carbon::parse('2026-11-20T10:00:00Z'));

        $context = app(MidaEmailContext::class)->read($user, ['process_id' => $proposal->id]);

        // The second before the repeated hour: 25/10 00:59:59 local (summer time).
        $this->assertSame('2026-10-25T00:59:59+01:00', $context['content']['from']);
        $this->assertSame(Carbon::parse($now)->setTimezone('Europe/Lisbon')->toIso8601String(), $context['content']['to']);
        $ids = array_column($context['content']['emails'], 'source_id');
        $this->assertContains($firstCopy->id, $ids, 'an email of the 30 days is never dropped');
        $this->assertContains($secondCopy->id, $ids, 'an email of the 30 days is never dropped');
        $this->assertContains($recent->id, $ids);
        $this->assertNotContains($before->id, $ids, 'nothing older than the hour before the default start');
    }

    public function test_a_default_window_outside_that_hour_keeps_exactly_thirty_days(): void
    {
        $user = $this->staff('CreditTeamManager', 'dst-plain@example.test');
        [$proposal] = $this->creditProcess($user, 'SYN-DST-PLAIN');
        Carbon::setTestNow(Carbon::parse('2026-11-24T02:00:00Z'));

        $context = app(MidaEmailContext::class)->read($user, ['process_id' => $proposal->id]);

        $this->assertSame('2026-10-25T02:00:00+00:00', $context['content']['from']);
    }

    public static function startsTheUserChoseInTheRepeatedHour(): array
    {
        return [
            'recent with an explicit start, first copy' => [['from' => '2026-10-25T00:30:00Z']],
            'recent with an explicit start, second copy' => [['from' => '2026-10-25T01:30:00Z']],
            'explicit interval' => [['period' => 'explicit', 'from' => '2026-10-25T01:30:00+00:00', 'to' => '2026-11-20T10:00:00Z']],
        ];
    }

    #[DataProvider('startsTheUserChoseInTheRepeatedHour')]
    public function test_a_start_the_user_chose_in_the_repeated_hour_is_still_refused(array $args): void
    {
        $user = $this->staff('CreditTeamManager', 'dst-explicit@example.test');
        [$proposal] = $this->creditProcess($user, 'SYN-DST-EXPLICIT');
        Carbon::setTestNow(Carbon::parse('2026-11-24T01:30:00Z'));

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Escolhe limites fora da hora repetida');
        app(MidaEmailContext::class)->read($user, ['process_id' => $proposal->id] + $args);
    }

    public function test_the_spring_gap_needs_no_step_for_the_default_or_an_explicit_start(): void
    {
        $user = $this->staff('CreditTeamManager', 'dst-spring@example.test');
        [$proposal] = $this->creditProcess($user, 'SYN-DST-SPRING');
        // 30 days before 28/04 01:30 local is 29/03 01:30 local, a wall time that does not exist.
        Carbon::setTestNow(Carbon::parse('2026-04-28T00:30:00Z'));
        $after = $this->email($proposal, $user, 'spring', Carbon::parse('2026-03-29T02:00:00Z'));

        $default = app(MidaEmailContext::class)->read($user, ['process_id' => $proposal->id]);
        $this->assertContains($after->id, array_column($default['content']['emails'], 'source_id'));
        $this->assertLessThanOrEqual(Carbon::parse('2026-03-29T01:30:00Z')->timestamp, Carbon::parse($default['content']['from'])->timestamp);

        $explicit = app(MidaEmailContext::class)->read($user, ['process_id' => $proposal->id, 'from' => '2026-03-29T01:00:00Z']);
        $this->assertSame(Carbon::parse('2026-03-29T01:00:00Z')->timestamp, Carbon::parse($explicit['content']['from'])->timestamp);
        $this->assertContains($after->id, array_column($explicit['content']['emails'], 'source_id'));
    }

    private function email($proposal, $user, string $key, Carbon $sentAt): ProcessEmail
    {
        return ProcessEmail::create([
            'proposal_id' => $proposal->id, 'user_id' => $user->id,
            'direction' => 'in', 'matched_by' => 'token',
            'message_id_hash' => sha1('dst-default-'.$key),
            'subject' => 'Synthetic DST '.$key, 'body_text' => 'Synthetic content '.$key,
            'sent_at' => $sentAt->copy()->setTimezone('Europe/Lisbon'), // sources store local wall time
        ]);
    }
}

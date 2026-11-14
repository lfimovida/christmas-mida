<?php

namespace Tests\Feature;

use App\Models\ProcessEmail;
use App\Models\ProcessEmailAttachment;
use App\Models\ProcessEmailSummary;
use App\Models\User;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\ProcessEmail\EmailSummaryBatcher;
use App\Services\ProcessEmail\MailboxLinker;
use App\Services\ProcessEmail\ProcessEmailSummarizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-100590: two findings from the #787 re-review that came from main.
 *  - R2: an email unlinked from the process while the model writes the day
 *    summary must not leave its text behind in a summary nobody deletes.
 *  - R3: the day summary goes stale when what the prompt read changes, even
 *    with the same count and newest id. Summaries saved before this card (no
 *    content_hash) compare as before (card decision 1a).
 */
class ProcessEmailDaySummaryInvalidationTest extends TestCase
{
    use MakesProcessEmailFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        config(['process_email.ai_summaries' => true, 'services.mida.azure.endpoint' => 'https://ia.test', 'services.mida.azure.api_key' => 'k',
            'process_email.summary_batch_pause_ms' => 0]);
    }

    private function email(User $owner, $proposal, array $attrs): ProcessEmail
    {
        $messageId = uniqid('t', true).'@banco.test';

        return ProcessEmail::create(array_merge([
            'proposal_id' => $proposal->id, 'user_id' => $owner->id, 'direction' => 'in', 'folder' => 'INBOX',
            'message_id' => $messageId, 'message_id_hash' => ProcessEmail::hashMessageId($messageId),
            'from_email' => 'gestor@bpi.test', 'subject' => '['.'LF-'.$proposal->number.'] assunto',
            'body_text' => 'corpo', 'matched_by' => ProcessEmail::MATCHED_BY_MANUAL, 'sent_at' => now(),
        ], $attrs));
    }

    /** A model that runs $during on its first call, then answers. */
    private function provider(?\Closure $during = null): MidaProvider
    {
        $provider = new class($during) implements MidaProvider {
            public int $calls = 0;

            public function __construct(private ?\Closure $during) {}

            public function chat(array $messages, array $tools = []): array
            {
                if ($this->calls++ === 0 && $this->during) {
                    ($this->during)();
                }

                return ['content' => 'Resumo do dia.', 'tool_calls' => [], 'finish_reason' => 'stop', 'prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0];
            }

            public function name(): string
            {
                return 'fake';
            }
        };
        $this->app->instance(MidaProvider::class, $provider);

        return $provider;
    }

    private function summarize(User $gc, $proposal, string $day)
    {
        return $this->actingAs($gc)->postJson(route('process.email.summarize', ['id' => $proposal->id]), ['day' => $day]);
    }

    private function stale(User $gc, $proposal, string $day): ?bool
    {
        return $this->actingAs($gc)->getJson(route('process.email.thread', ['id' => $proposal->id]))->json("summaries.{$day}.stale");
    }

    public function test_unlinking_an_email_while_the_day_is_summarised_leaves_no_summary(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $day = now()->startOfDay();
        $this->email($gc, $proposal, ['body_text' => 'Segue a FINE.', 'sent_at' => $day->copy()->addHours(10)]);
        $leaving = $this->email($gc, $proposal, ['body_text' => 'O cliente ganha 3000 euros.', 'sent_at' => $day->copy()->addHours(11)]);

        $this->provider(fn () => app(MailboxLinker::class)->unlink($gc, $leaving->fresh()));

        $this->summarize($gc, $proposal, $day->toDateString())
            ->assertStatus(422)->assertJsonPath('errors.summary.0', ProcessEmailSummarizer::EMAILS_CHANGED);

        $this->assertNull($leaving->fresh()->proposal_id, 'the unlink went through');
        $this->assertSame(0, ProcessEmailSummary::where('proposal_id', $proposal->id)->count());

        // Asking again summarises what is left.
        $this->provider();
        $this->summarize($gc, $proposal, $day->toDateString())->assertOk()->assertJsonPath('text', 'Resumo do dia.');
    }

    public function test_generate_does_not_write_after_an_email_left_the_day(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $day = now()->startOfDay();
        $emails = [];
        for ($i = 1; $i <= ProcessEmailSummarizer::MAX_EMAILS + 1; $i++) {
            $emails[] = $this->email($gc, $proposal, ['body_text' => "mensagem {$i}.", 'sent_at' => $day->copy()->addMinutes(10 * $i)]);
        }
        $this->provider(fn () => app(MailboxLinker::class)->unlink($gc, $emails[0]->fresh()));

        EmailSummaryBatcher::$pauser = function (int $ms) {};
        try {
            $this->summarize($gc, $proposal, $day->toDateString())->assertStatus(202);
        } finally {
            EmailSummaryBatcher::$pauser = null;
        }

        $this->assertSame(0, ProcessEmailSummary::where('proposal_id', $proposal->id)
            ->where('status', ProcessEmailSummary::STATUS_COMPLETED)->count());
    }

    public function test_day_summary_goes_stale_when_an_email_content_changes(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $day = now()->startOfDay();
        $first = $this->email($gc, $proposal, ['body_text' => 'Segue a FINE.', 'sent_at' => $day->copy()->addHours(10)]);
        $this->email($gc, $proposal, ['body_text' => 'Falta o IRS.', 'sent_at' => $day->copy()->addHours(11)]);
        $this->provider();
        $this->summarize($gc, $proposal, $day->toDateString())->assertOk();
        $d = $day->toDateString();

        $this->assertFalse($this->stale($gc, $proposal, $d), 'nothing changed');

        // The recorder writes bank_name after the email is stored; the prompt reads it.
        $first->update(['bank_name' => 'Banco X']);
        $this->assertTrue($this->stale($gc, $proposal, $d), 'bank_name changed, same count and id');
    }

    public function test_day_summary_goes_stale_when_an_attachment_is_stored_later(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $day = now()->startOfDay();
        $first = $this->email($gc, $proposal, ['body_text' => 'Segue a FINE.', 'sent_at' => $day->copy()->addHours(10)]);
        $this->provider();
        $this->summarize($gc, $proposal, $day->toDateString())->assertOk();
        $d = $day->toDateString();
        $this->assertFalse($this->stale($gc, $proposal, $d));

        ProcessEmailAttachment::forceCreate([
            'process_email_id' => $first->id, 'proposal_id' => $proposal->id, 'original_name' => 'FINE.pdf',
            'mime' => 'application/pdf', 'size' => 10, 'status' => 'stored',
        ]);
        $this->assertTrue($this->stale($gc, $proposal, $d), 'attachment count changed, same count and id');
    }

    public function test_a_summary_saved_before_the_content_hash_compares_as_before(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc.teste@lfimovida.pt');
        [$proposal] = $this->creditProcess($gc, '5001');
        $day = now()->startOfDay();
        $first = $this->email($gc, $proposal, ['body_text' => 'Segue a FINE.', 'sent_at' => $day->copy()->addHours(10)]);
        $this->provider();
        $this->summarize($gc, $proposal, $day->toDateString())->assertOk();
        $d = $day->toDateString();
        $this->assertNotNull(ProcessEmailSummary::where('proposal_id', $proposal->id)->value('content_hash'), 'new summaries store the hash');

        ProcessEmailSummary::where('proposal_id', $proposal->id)->update(['content_hash' => null]);
        $first->update(['bank_name' => 'Banco X']);
        $this->assertFalse($this->stale($gc, $proposal, $d), 'legacy row: count and id only');
    }
}

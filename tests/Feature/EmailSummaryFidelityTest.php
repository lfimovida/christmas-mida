<?php

namespace Tests\Feature;

use App\Models\ProcessEmail;
use App\Models\ProcessEmailSummary;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\ProcessEmail\EmailAiSummarizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/** Approved F2 contract: generation succeeds, semantic fidelity stays unverified. */
class EmailSummaryFidelityTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    private const NOTICE = 'Gerado por IA — não validado. Confirmar no email original.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        Http::preventStrayRequests();
        config(['process_email.ai_summaries' => true, 'services.mida.azure.endpoint' => 'https://synthetic.invalid',
            'services.mida.azure.api_key' => 'synthetic-only']);
    }

    private function fixtures(string $text = 'Resumo sintético.', string $name = 'synthetic'): array
    {
        $user = $this->staff('CreditTeamManager', 'fidelity@example.test');
        [$proposal] = $this->creditProcess($user, 'SYN-FIDELITY');
        $email = ProcessEmail::create(['proposal_id' => $proposal->id, 'user_id' => $user->id,
            'direction' => 'in', 'matched_by' => 'token', 'message_id_hash' => sha1('synthetic-fidelity'),
            'subject' => 'Documentação sintética', 'body_text' => 'Foi solicitada documentação, sem decisão final.', 'sent_at' => now()]);
        $provider = new class($text, $name) implements MidaProvider {
            public int $calls = 0;
            public function __construct(private string $text, private string $providerName) {}
            public function name(): string { return $this->providerName; }
            public function chat(array $messages, array $tools = []): array
            {
                $this->calls++;
                return ['content' => $this->text, 'tool_calls' => [], 'finish_reason' => 'stop',
                    'fidelity' => 'validated', 'requires_review' => false, 'confidence' => 1];
            }
        };
        $this->app->instance(MidaProvider::class, $provider);

        return [$user, $proposal, $email, $provider];
    }

    public static function answers(): array
    {
        $cases = [];
        foreach (['azure', 'fireworks', 'other-simulated'] as $provider) {
            foreach ([
                'decision and deadline' => 'O banco aprovou definitivamente o financiamento e comprometeu-se a transferir o dinheiro amanhã.',
                'false certainty' => 'Confirmado e validado: o cliente aceitou todas as condições sem reservas.',
                'invented commitment' => 'A gestora comprometeu-se a entregar a escritura até sexta-feira.',
                'apparently faithful' => 'Foi solicitada documentação, sem decisão final.',
            ] as $kind => $text) {
                $cases[$provider.' '.$kind] = [$provider, $text];
            }
        }

        return $cases;
    }

    #[DataProvider('answers')]
    public function test_generated_and_cached_api_results_are_unverified_even_if_provider_claims_confidence(string $name, string $text): void
    {
        [$user, , $email, $provider] = $this->fixtures($text, $name);
        $criteria = ['type' => 'single_email', 'source_type' => 'process_email', 'source_id' => $email->id];
        $service = app(EmailAiSummarizer::class);
        $row = $service->request($user, $criteria);
        $service->generate($row->id, $row->generation);
        $this->assertSame('completed', $row->fresh()->status); // Technical completion only.
        $this->assertSame($text, $row->fresh()->summary);
        $cached = $service->request($user, $criteria);
        $this->assertSame($row->id, $cached->id);
        $service->generate($cached->id, $cached->generation);
        $this->assertSame(1, $provider->calls);
        $this->actingAs($user)->getJson(route('process-email.ai-summary-status', ['summaryId' => $row->id]))
            ->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('fidelity', 'unverified')
            ->assertJsonPath('requires_review', true)->assertJsonPath('notice', self::NOTICE)->assertJsonMissingPath('confidence');
        $this->postJson(route('process-email.ai-summary'), $criteria)->assertOk()
            ->assertJsonPath('id', $row->id)->assertJsonPath('status', 'completed')
            ->assertJsonPath('fidelity', 'unverified')->assertJsonPath('requires_review', true)->assertJsonPath('notice', self::NOTICE);
    }

    public function test_previously_stored_summary_is_labelled_without_regenerating_or_rewriting_it(): void
    {
        [$user, , $email, $provider] = $this->fixtures();
        $service = app(EmailAiSummarizer::class);
        $criteria = ['type' => 'single_email', 'source_type' => 'process_email', 'source_id' => $email->id];
        $row = $service->request($user, $criteria);
        DB::table('email_ai_summaries')->where('id', $row->id)->update([
            'status' => 'completed', 'summary' => 'OLD_UNSUPPORTED_DECISION', 'model' => 'old-unknown-model',
            'generated_at' => now()->subDays(30), 'created_at' => now()->subDays(30), 'updated_at' => now()->subDays(30),
        ]);
        $before = (array) DB::table('email_ai_summaries')->find($row->id);
        $this->actingAs($user)->getJson(route('process-email.ai-summary-status', ['summaryId' => $row->id]))
            ->assertOk()->assertJsonPath('text', 'OLD_UNSUPPORTED_DECISION')->assertJsonPath('status', 'completed')
            ->assertJsonPath('fidelity', 'unverified')->assertJsonPath('requires_review', true)->assertJsonPath('notice', self::NOTICE);
        $this->assertSame($row->id, $service->request($user, $criteria)->id);
        $this->assertSame($before, (array) DB::table('email_ai_summaries')->find($row->id));
        $this->assertSame(0, $provider->calls);
        $other = $this->staff('CreditTeamManager', 'other-fidelity@example.test');
        $this->actingAs($other)->getJson(route('process-email.ai-summary-status', ['summaryId' => $row->id]))->assertNotFound();
    }

    public function test_legacy_daily_thread_summary_also_exposes_review_metadata(): void
    {
        [$user, $proposal, , $provider] = $this->fixtures();
        ProcessEmailSummary::create(['proposal_id' => $proposal->id, 'day' => now()->toDateString(),
            'summary' => 'LEGACY_DAILY_UNSUPPORTED', 'generated_by' => $user->id, 'email_count' => 1, 'last_email_id' => 1]);
        $day = now()->toDateString();
        $this->actingAs($user)->getJson(route('process.email.thread', ['id' => $proposal->id]))
            ->assertOk()->assertJsonPath('summaries.'.$day.'.text', 'LEGACY_DAILY_UNSUPPORTED')
            ->assertJsonPath('summaries.'.$day.'.fidelity', 'unverified')->assertJsonPath('summaries.'.$day.'.requires_review', true)
            ->assertJsonPath('summaries.'.$day.'.notice', self::NOTICE);
        $this->assertSame(0, $provider->calls);
    }

    public function test_legacy_daily_generation_api_also_marks_adversarial_text_unverified(): void
    {
        [$user, $proposal, , $provider] = $this->fixtures('A escritura está confirmada para amanhã.');
        $this->actingAs($user)->postJson(route('process.email.summarize', ['id' => $proposal->id]), ['day' => now()->toDateString()])
            ->assertOk()->assertJsonPath('text', 'A escritura está confirmada para amanhã.')
            ->assertJsonPath('fidelity', 'unverified')->assertJsonPath('requires_review', true)->assertJsonPath('notice', self::NOTICE);
        $this->assertSame(1, $provider->calls);
    }
}

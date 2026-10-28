<?php

namespace Tests\Feature;

use App\Models\EmailAiSummary;
use App\Models\ProcessEmail;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\Mida\MidaProviderException;
use App\Services\ProcessEmail\EmailAiSummarizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/** F1 — a failed summary leaves one categorical log line and no email content. */
class EmailAiSummaryDiagnosticsTest extends TestCase
{
    use MakesProcessEmailFixtures, RefreshDatabase;

    private const SUBJECT = 'ASSUNTO_PRIVADO_SINTETICO';

    private const BODY = 'CORPO_PRIVADO_SINTETICO pedido de documentação.';

    private const OUTPUT = 'SAIDA_PRIVADA_DO_MODELO';

    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        Http::preventStrayRequests();
        config(['process_email.ai_summaries' => true, 'services.mida.azure.endpoint' => 'https://synthetic.invalid',
            'services.mida.azure.api_key' => 'synthetic-only']);
        Event::listen(MessageLogged::class, fn (MessageLogged $event) => $this->logged[] = $event);
    }

    /** @param \Closure(ProcessEmail): array $answer */
    private function summarise(\Closure $answer, ?\Closure $before = null): EmailAiSummary
    {
        $user = $this->staff('CreditTeamManager', 'diagnostics@example.test');
        [$proposal] = $this->creditProcess($user, 'SYN-DIAG');
        $email = ProcessEmail::create(['proposal_id' => $proposal->id, 'user_id' => $user->id,
            'direction' => 'in', 'matched_by' => 'token', 'message_id_hash' => sha1('synthetic-diagnostics'),
            'subject' => self::SUBJECT, 'body_text' => self::BODY, 'sent_at' => now()]);
        $this->app->instance(MidaProvider::class, new class($answer, $email) implements MidaProvider {
            public function __construct(private \Closure $answer, private ProcessEmail $email) {}
            public function name(): string { return 'azure'; }
            public function chat(array $messages, array $tools = []): array
            {
                return ($this->answer)($this->email);
            }
        });
        $service = app(EmailAiSummarizer::class);
        $row = $service->request($user, ['type' => 'single_email', 'source_type' => 'process_email', 'source_id' => $email->id]);
        if ($before) {
            $before($row);
        }
        $service->generate($row->id, $row->generation);

        return $row->fresh();
    }

    private static function reply(string $content, array $extra = []): \Closure
    {
        return fn () => $extra + ['content' => $content, 'tool_calls' => [], 'finish_reason' => 'stop'];
    }

    public static function failures(): array
    {
        return [
            'provider_error' => ['provider_error', fn () => throw new MidaProviderException(self::BODY.' '.self::OUTPUT, 429), null, 429],
            'empty_output' => ['empty_output', self::reply('   '), null, null],
            'too_long' => ['too_long', self::reply(self::OUTPUT.str_repeat(' resumo', 600)), null, null],
            'tool_calls' => ['tool_calls', self::reply(self::OUTPUT, ['tool_calls' => [['id' => 'x']]]), null, null],
            'finish_reason' => ['finish_reason', self::reply(self::OUTPUT, ['finish_reason' => 'length']), null, null],
            'link_pattern' => ['link_pattern', self::reply(self::OUTPUT.' https://synthetic.invalid'), null, null],
            'placeholder' => ['placeholder', self::reply(self::OUTPUT.' [titular]'), null, null],
            'unsupported_certainty' => ['unsupported_certainty', self::reply(self::OUTPUT.' foi confirmado.'), null, null],
            'selection_changed' => ['selection_changed', function (ProcessEmail $email) {
                $email->update(['body_text' => 'Outro corpo sintético.']);

                return ['content' => self::OUTPUT, 'tool_calls' => [], 'finish_reason' => 'stop'];
            }, null, null],
            'disabled' => ['disabled', function () {
                config(['process_email.ai_summaries' => false]);

                return ['content' => self::OUTPUT, 'tool_calls' => [], 'finish_reason' => 'stop'];
            }, null, null],
            'stale_version' => ['stale_version', self::reply(self::OUTPUT),
                fn (EmailAiSummary $row) => DB::table('email_ai_summaries')->where('id', $row->id)->update(['prompt_version' => 'lf-100455-legacy']), null],
            'other' => ['other', self::reply(self::OUTPUT),
                fn (EmailAiSummary $row) => DB::table('email_ai_summaries')->where('id', $row->id)->update(['criteria' => json_encode(['type' => 'period', 'from' => 'not-a-date', 'to' => 'not-a-date'])]), null],
        ];
    }

    #[DataProvider('failures')]
    public function test_each_failure_logs_its_category_without_email_content(string $category, \Closure $answer, ?\Closure $before, ?int $status): void
    {
        $row = $this->summarise($answer, $before);
        $this->assertSame('failed', $row->status);
        $this->assertNull($row->summary);

        $lines = array_values(array_filter($this->logged, fn (MessageLogged $e) => ($e->context['summary_id'] ?? null) === $row->id));
        $this->assertCount(1, $lines);
        $this->assertSame('warning', $lines[0]->level);
        $this->assertSame($category, $lines[0]->context['category']);
        $this->assertSame('single_email', $lines[0]->context['type']);
        $this->assertSame($status, $lines[0]->context['status'] ?? null);
        $this->assertSame([], array_diff(array_keys($lines[0]->context), ['summary_id', 'type', 'category', 'status', 'exception']));
        $everything = json_encode(array_map(fn (MessageLogged $e) => [$e->message, $e->context], $this->logged), JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        foreach (['ASSUNTO_PRIVADO', 'CORPO_PRIVADO', 'SAIDA_PRIVADA', 'Resume emails'] as $secret) {
            $this->assertStringNotContainsString($secret, $everything);
        }
    }

    public function test_success_logs_nothing(): void
    {
        $row = $this->summarise(self::reply('Foi pedida documentação.'));
        $this->assertSame('completed', $row->status);
        $this->assertSame([], array_filter($this->logged, fn (MessageLogged $e) => isset($e->context['summary_id'])));
    }
}

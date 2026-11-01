<?php

namespace Tests\Feature;

use App\Models\ProcessEmail;
use App\Models\ProcessEmailSuggestion;
use App\Models\ProposalEmailLog;
use App\Services\Mida\Contracts\MidaProvider;
use App\Services\ProcessEmail\EmailTriage;
use App\Services\ProcessEmail\MailboxRetention;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\MakesProcessEmailFixtures;
use Tests\TestCase;

/**
 * LF-100456 — emails perdidos: a triagem sugere o processo de um email da
 * caixa sem processo; a dona confirma ou rejeita; nunca liga sozinha. O modelo
 * é sempre falso aqui (nenhuma chamada real).
 */
class EmailTriageTest extends TestCase
{
    use MakesProcessEmailFixtures;
    use RefreshDatabase;

    private object $model;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessEmail();
        Storage::fake('private');
        config([
            'process_email.triage.enabled' => true,
            'process_email.triage.min_likelihood' => 50,
            'process_email.triage.max_per_run' => 40,
            'process_email.triage.lookback_days' => 14,
            'services.mida.azure.endpoint' => 'https://fake.openai.azure.test',
            'services.mida.azure.api_key' => 'fake',
            'services.mida.azure.deployment' => 'gpt-fake',
        ]);

        $this->model = new class implements MidaProvider
        {
            /** @var array<int, array> */
            public array $calls = [];

            public ?string $answer = null;

            public bool $fail = false;

            public function name(): string
            {
                return 'fake';
            }

            public function chat(array $messages, array $tools = []): array
            {
                $this->calls[] = $messages;
                if ($this->fail) {
                    throw new \RuntimeException('down');
                }

                return ['content' => $this->answer, 'tool_calls' => [], 'finish_reason' => 'stop', 'prompt_tokens' => 210, 'completion_tokens' => 12, 'total_tokens' => 222];
            }
        };
        $this->app->instance(MidaProvider::class, $this->model);
    }

    private function triage(): array
    {
        return $this->app->make(EmailTriage::class)->run();
    }

    /** Um email do índice (sem processo, sem texto), também no IMAP falso para o «ligar» o ler. */
    private function indexed($owner, string $fromEmail, string $fromName, string $subject, array $attrs = []): ProcessEmail
    {
        $messageId = uniqid('t', true) . '@fora.test';
        $raw = $this->rawEmail(['message_id' => $messageId, 'from' => "{$fromName} <{$fromEmail}>", 'subject' => $subject, 'to' => $owner->email, 'body' => 'Segue a declaração de IRS 777-CORPO-777']);
        $uid = $this->imap->deliver($owner->email, $raw);

        return ProcessEmail::create($attrs + [
            'proposal_id'     => null,
            'user_id'         => $owner->id,
            'direction'       => 'in',
            'folder'          => 'INBOX',
            'imap_uid'        => $uid,
            'uid_validity'    => $this->imap->accounts[mb_strtolower($owner->email)]['folders']['INBOX']['uidvalidity'],
            'message_id'      => $messageId,
            'message_id_hash' => ProcessEmail::hashMessageId($messageId),
            'from_email'      => $fromEmail,
            'from_name'       => $fromName,
            'to'              => [['email' => $owner->email, 'name' => null]],
            'subject'         => $subject,
            'body_text'       => null,
            'matched_by'      => null,
            'sent_at'         => now()->subHour(),
        ]);
    }

    private function bankSent($proposal, string $bank, string $email): void
    {
        ProposalEmailLog::create([
            'proposal_id' => $proposal->id,
            'email_type_key' => 'documents_sent_to_bank',
            'recipient_email' => $email,
            'recipient_name' => $bank,
            'subject' => 'Documentos',
            'sent_at' => now()->subDays(2),
        ]);
    }

    public function test_off_by_default_nothing_is_triaged_and_nothing_reaches_the_model(): void
    {
        config(['process_email.triage.enabled' => false]);
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [, $holder] = $this->creditProcess($gc, '5001');
        $this->connectMailbox($gc);
        $this->indexed($gc, $holder->email, 'Joana Martins', 'Documentos');

        $this->assertSame(0, $this->triage()['emails']);
        $this->artisan('process-email:triage')->expectsOutputToContain('desligada')->assertSuccessful();
        $this->assertSame(0, ProcessEmailSuggestion::count());
        $this->assertSame([], $this->model->calls);
        // The env default really is off.
        $this->assertStringContainsString("EnvDefault::get('PROCESS_EMAIL_TRIAGE', false)", file_get_contents(config_path('process_email.php')));
    }

    public function test_the_sender_being_the_holder_suggests_without_the_model_and_she_confirms(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal, $holder] = $this->creditProcess($gc, '5001');
        $this->creditProcess($gc, '5002', 'Rui Costa', '123456789');
        $this->connectMailbox($gc);
        $email = $this->indexed($gc, $holder->email, 'Joana Martins', 'Segue o que pediu');

        $stats = $this->triage();

        $this->assertSame(1, $stats['suggested']);
        $this->assertSame([], $this->model->calls, 'um sinal inequívoco não gasta uma chamada');
        $s = ProcessEmailSuggestion::sole();
        $this->assertSame('pending', $s->status);
        $this->assertSame('rules', $s->source);
        $this->assertSame($proposal->id, (int) $s->proposal_id);
        $this->assertNull($email->fresh()->proposal_id, 'nunca liga sozinho');

        // A dona vê-a na página Email e na timeline do processo.
        $this->actingAs($gc)->get(route('process-email.inbox', ['email' => $email->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('emails.data.0.suggested', true)
                ->where('selected.suggestion.proposal_id', $proposal->id)
                ->where('selected.suggestion.number', '5001')
                ->where('selected.suggestion.reason', 'o remetente é o titular'));
        $tl = $this->actingAs($gc)->getJson(route('process.timeline', ['processId' => $proposal->id]))->assertOk();
        $this->assertSame([$email->id], array_column($tl->json('candidates'), 'id'));
        $this->assertSame([], $tl->json('items'), 'a sugestão não é um item da timeline antes de confirmada');

        // Confirmar liga, como o «Ligar a um processo».
        $this->actingAs($gc)->postJson(route('process-email.suggestion.confirm', ['emailId' => $email->id]))->assertOk();
        $email->refresh();
        $this->assertSame($proposal->id, $email->proposal_id);
        $this->assertSame('manual', $email->matched_by);
        $this->assertStringContainsString('777-CORPO-777', (string) $email->body_text);
        $this->assertSame('confirmed', $s->fresh()->status);
        $this->assertNotNull($s->fresh()->decided_at);
        $this->assertSame([], $this->actingAs($gc)->getJson(route('process.timeline', ['processId' => $proposal->id]))->json('candidates'));

        // Uma segunda confirmação é recusada.
        $this->actingAs($gc)->postJson(route('process-email.suggestion.confirm', ['emailId' => $email->id]))->assertStatus(422);
    }

    public function test_the_model_chooses_among_her_candidates_with_the_minimum_data_and_she_rejects(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$a] = $this->creditProcess($gc, '5001', 'Joana Martins', '245678913');
        [$b] = $this->creditProcess($gc, '5002', 'Rui Costa', '123456789');
        $this->bankSent($a, 'Banco Alfa', 'credito@alfa-banco.test');
        $this->bankSent($b, 'Banco Alfa', 'credito@alfa-banco.test');
        $this->connectMailbox($gc);
        $email = $this->indexed($gc, 'analista.privado@alfa-banco.test', 'Analista Alfa', 'Avaliação do imóvel - Rui Costa');
        $this->model->answer = json_encode(['ref' => 'C1', 'confidence' => 82, 'reason' => 'holder_named']);

        Log::spy();
        $stats = $this->triage();

        $this->assertSame(1, $stats['llm_calls']);
        $this->assertSame(1, $stats['suggested']);
        $s = ProcessEmailSuggestion::sole();
        $this->assertSame($b->id, (int) $s->proposal_id, 'C1 é o candidato com mais pontos (titular nomeado + banco)');
        $this->assertSame('llm', $s->source);
        $this->assertSame(82, $s->confidence);
        $this->assertSame(210, (int) $s->prompt_tokens);
        $this->assertSame(12, (int) $s->completion_tokens);

        // O que o modelo viu: o mínimo.
        $sent = $this->model->calls[0][1]['content'];
        $payload = json_decode($sent, true);
        $this->assertSame('alfa-banco.test', $payload['email']['from_domain']);
        $this->assertStringNotContainsString('analista.privado', $sent, 'nunca o endereço do remetente');
        $this->assertStringNotContainsString('777-CORPO-777', $sent, 'nunca o texto');
        $this->assertStringNotContainsString('123456789', $sent, 'nunca o NIF');
        $this->assertStringNotContainsString('@cliente.test', $sent, 'nunca o email do titular');
        $this->assertStringNotContainsString('"5002"', $sent, 'nunca o número do processo');
        $this->assertSame(['C1', 'C2'], array_column($payload['candidates'], 'ref'));
        $this->assertSame(['Rui Costa'], $payload['candidates'][0]['holders']);
        $this->assertSame(['Banco Alfa'], $payload['candidates'][0]['banks']);

        // O log da corrida só tem contagens.
        Log::shouldHaveReceived('info')->withArgs(fn ($msg, $ctx = []) => $msg === 'Triagem de emails perdidos'
            && ! str_contains(json_encode($ctx), 'Rui') && ! str_contains(json_encode($ctx), 'Avalia'))->once();

        // Rejeitar: a sugestão sai, o email fica na caixa, sem processo.
        $this->actingAs($gc)->post(route('process-email.suggestion.reject', ['emailId' => $email->id]))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('rejected', $s->fresh()->status);
        $this->assertNull($email->fresh()->proposal_id);
        $this->actingAs($gc)->get(route('process-email.inbox', ['email' => $email->id]))
            ->assertInertia(fn (Assert $page) => $page->where('selected.suggestion', null));

        // Nunca se reprocessa (custo).
        $this->triage();
        $this->assertCount(1, $this->model->calls);
    }

    public function test_an_answer_outside_the_contract_suggests_nothing_and_is_not_retried(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$a] = $this->creditProcess($gc, '5001', 'Joana Martins');
        $this->bankSent($a, 'Banco Alfa', 'credito@alfa-banco.test');
        $this->connectMailbox($gc);
        $this->indexed($gc, 'x@alfa-banco.test', 'Banco Alfa', 'Pedido de documentos Joana Martins');

        foreach (['{"ref":"C9","confidence":90,"reason":"holder_named"}', 'not json', '{"ref":"C1","confidence":90,"reason":"o titular é o Rui"}'] as $i => $answer) {
            DB::table('process_email_suggestions')->delete();
            $this->model->answer = $answer;
            $this->triage();
            $s = ProcessEmailSuggestion::sole();
            $this->assertSame('failed', $s->status, $answer);
            $this->assertNull($s->proposal_id);
            $this->assertNull($s->reason);
        }
        $calls = count($this->model->calls);
        $this->triage();
        $this->assertCount($calls, $this->model->calls);
    }

    public function test_a_model_outage_stores_nothing_so_the_next_run_retries(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$a] = $this->creditProcess($gc, '5001', 'Joana Martins');
        $this->bankSent($a, 'Banco Alfa', 'credito@alfa-banco.test');
        $this->connectMailbox($gc);
        $this->indexed($gc, 'x@alfa-banco.test', 'Banco Alfa', 'Joana Martins - FINE');

        $this->model->fail = true;
        $this->assertTrue($this->triage()['stopped']);
        $this->assertSame(0, ProcessEmailSuggestion::count());

        $this->model->fail = false;
        $this->model->answer = '{"ref":"C1","confidence":75,"reason":"holder_named"}';
        $this->assertSame(1, $this->triage()['suggested']);
    }

    public function test_only_her_own_processes_are_candidates_and_a_token_or_a_weak_signal_is_left_alone(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        $other = $this->staff('CreditTeamManager', 'outra@lfimovida.pt');
        [$theirs, $theirHolder] = $this->creditProcess($other, '6001', 'Rui Costa', '123456789');
        $this->bankSent($theirs, 'Banco Alfa', 'credito@alfa-banco.test');
        [$mine] = $this->creditProcess($gc, '5001', 'Joana Martins');
        $this->bankSent($mine, 'Banco Alfa', 'credito@alfa-banco.test');
        $this->connectMailbox($gc);

        $this->indexed($gc, $theirHolder->email, 'Rui Costa', 'Documentos do crédito');      // de outra gestora
        $this->indexed($gc, 'joana.martins@cliente.test', 'Joana', '[LF-9999] Documentos');      // token que não casou
        $this->indexed($gc, 'geral@alfa-banco.test', 'Banco Alfa', 'Newsletter de novembro');    // só o banco: 30 < 50
        $this->indexed($gc, 'amigo@gmail.com', 'Amigo', 'Jantar sábado');
        // O titular de OUTRA gestora nomeado, por um banco que as duas usaram:
        // o nome dele nunca chega ao modelo (só o banco dela conta: 30 + 15 < 50).
        $this->indexed($gc, 'analista@alfa-banco.test', 'Banco Alfa', 'Avaliação Rui Costa');

        $stats = $this->triage();

        $this->assertSame(5, $stats['emails']);
        $this->assertSame(5, $stats['none']);
        $this->assertSame([], $this->model->calls);
        $this->assertSame(0, ProcessEmailSuggestion::where('status', 'pending')->count());
        $this->assertSame(0, ProcessEmailSuggestion::whereNotNull('proposal_id')->count());
    }

    public function test_another_person_can_neither_see_nor_decide_her_suggestion(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        $ceo = $this->staff('CEO', 'ceo@lfimovida.pt');
        [$proposal, $holder] = $this->creditProcess($gc, '5001');
        $this->connectMailbox($gc);
        $this->connectMailbox($ceo);
        $email = $this->indexed($gc, $holder->email, 'Joana Martins', 'Olá');
        $this->triage();

        // O CEO vê o processo, mas não a caixa dela.
        $this->assertSame([], $this->actingAs($ceo)->getJson(route('process.timeline', ['processId' => $proposal->id]))->json('candidates'));
        $this->actingAs($ceo)->postJson(route('process-email.suggestion.confirm', ['emailId' => $email->id]))->assertNotFound();
        $this->actingAs($ceo)->postJson(route('process-email.suggestion.reject', ['emailId' => $email->id]))->assertNotFound();
        $this->assertSame('pending', ProcessEmailSuggestion::sole()->status);
        $this->assertNull($email->fresh()->proposal_id);
    }

    public function test_consent_withdrawal_clears_the_suggestion_and_the_mailbox_retention_deletes_it(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal, $holder, $consent] = $this->creditProcess($gc, '5001');
        $this->connectMailbox($gc);
        $email = $this->indexed($gc, $holder->email, 'Joana Martins', 'Olá');
        $this->triage();
        $this->assertSame('pending', ProcessEmailSuggestion::sole()->status);

        RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));

        $this->assertSame(0, ProcessEmailSuggestion::count(), 'a ligação email ↔ titular retirado sai');
        $this->actingAs($gc)->postJson(route('process-email.suggestion.confirm', ['emailId' => $email->id]))->assertStatus(422);
        $this->assertNull($email->fresh()->proposal_id);
        // Se voltar à triagem, o processo retirado já não é candidato (e os dados do titular foram anonimizados).
        $this->triage();
        $this->assertSame('none', ProcessEmailSuggestion::sole()->status);
        $this->assertNull(ProcessEmailSuggestion::sole()->proposal_id);
        $this->assertSame([], $this->model->calls);

        // Desligar a caixa apaga o índice e a triagem dele.
        MailboxRetention::forgetMailbox($gc->id);
        $this->assertSame(0, ProcessEmail::count());
        $this->assertSame(0, ProcessEmailSuggestion::count());
    }

    public function test_the_triage_is_scheduled_only_when_on_and_the_report_counts_usage(): void
    {
        $flat = preg_replace('/\s+/', '', file_get_contents(base_path('routes/console.php')));
        $this->assertStringContainsString("Schedule::command('process-email:triage')->everyFifteenMinutes()", $flat);
        $this->assertStringContainsString('->when(fn()=>\\App\\Services\\ProcessEmail\\EmailTriage::enabled());', $flat);

        DB::table('process_email_suggestions')->insert([
            ['process_email_id' => 1, 'user_id' => 1, 'status' => 'pending', 'source' => 'llm', 'prompt_tokens' => 200, 'completion_tokens' => 10, 'created_at' => now(), 'updated_at' => now()],
            ['process_email_id' => 2, 'user_id' => 1, 'status' => 'none', 'source' => null, 'prompt_tokens' => 0, 'completion_tokens' => 0, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->artisan('process-email:triage --report')
            ->expectsOutputToContain('2 emails; 1 chamadas ao modelo; 200 + 10 tokens')
            ->assertSuccessful();
    }
}

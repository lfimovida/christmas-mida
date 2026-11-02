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

            /** Corre a meio da chamada (o que muda enquanto o modelo pensa). */
            public ?\Closure $during = null;

            public function name(): string
            {
                return 'fake';
            }

            public function chat(array $messages, array $tools = []): array
            {
                $this->calls[] = $messages;
                if ($this->during) {
                    ($this->during)();
                }
                if ($this->fail) {
                    throw new \RuntimeException('down');
                }

                return ['content' => $this->answer, 'tool_calls' => [], 'finish_reason' => 'stop', 'prompt_tokens' => 210, 'completion_tokens' => 12, 'total_tokens' => 222];
            }
        };
        $this->app->instance(MidaProvider::class, $this->model);
    }

    /**
     * Um processo com o consentimento RGPD do titular assinado E ligado ao
     * titular (account_holder_id), que é o que Proposal::rgpdFullyAccepted pede
     * para a triagem poder mandar os nomes ao modelo.
     */
    private function signedProcess($gc, string $number, string $holderName = 'Joana Martins', string $nif = '245678913'): array
    {
        [$proposal, $holder, $consent] = $this->creditProcess($gc, $number, $holderName, $nif);
        $consent->forceFill(['account_holder_id' => $holder->id])->save();

        return [$proposal->fresh(), $holder, $consent->fresh()];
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
        [, $holder] = $this->signedProcess($gc, '5001');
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
        [$proposal, $holder] = $this->signedProcess($gc, '5001');
        $this->signedProcess($gc, '5002', 'Rui Costa', '123456789');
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
        [$a] = $this->signedProcess($gc, '5001', 'Joana Martins', '245678913');
        [$b] = $this->signedProcess($gc, '5002', 'Rui Costa', '123456789');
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
        [$a] = $this->signedProcess($gc, '5001', 'Joana Martins');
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
        [$a] = $this->signedProcess($gc, '5001', 'Joana Martins');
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
        [$theirs, $theirHolder] = $this->signedProcess($other, '6001', 'Rui Costa', '123456789');
        $this->bankSent($theirs, 'Banco Alfa', 'credito@alfa-banco.test');
        [$mine] = $this->signedProcess($gc, '5001', 'Joana Martins');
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
        [$proposal, $holder] = $this->signedProcess($gc, '5001');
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
        [$proposal, $holder, $consent] = $this->signedProcess($gc, '5001');
        $this->connectMailbox($gc);
        $email = $this->indexed($gc, $holder->email, 'Joana Martins', 'Olá');
        $this->triage();
        $this->assertSame('pending', ProcessEmailSuggestion::sole()->status);

        RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));

        // A ligação email ↔ titular retirado sai, mas o email fica marcado como
        // triado: nunca volta à triagem (o from_name dele continua no índice).
        $s = ProcessEmailSuggestion::sole();
        $this->assertSame('none', $s->status);
        $this->assertNull($s->proposal_id);
        $this->assertNull($s->reason);
        $this->assertSame($email->id, (int) $s->process_email_id);
        $this->actingAs($gc)->postJson(route('process-email.suggestion.confirm', ['emailId' => $email->id]))->assertStatus(422);
        $this->assertNull($email->fresh()->proposal_id);

        // Mesmo que outro processo dela passasse a nomear o remetente, o email não volta ao modelo.
        [$other] = $this->signedProcess($gc, '5002', 'Rui Costa', '123456789');
        $this->bankSent($other, 'Banco Alfa', 'credito@alfa-banco.test');
        $this->model->answer = '{"ref":"C1","confidence":90,"reason":"holder_named"}';
        $this->assertSame(0, $this->triage()['emails']);
        $this->assertSame(1, ProcessEmailSuggestion::count());
        $this->assertSame([], $this->model->calls);

        // Desligar a caixa apaga o índice e a triagem dele.
        MailboxRetention::forgetMailbox($gc->id);
        $this->assertSame(0, ProcessEmail::count());
        $this->assertSame(0, ProcessEmailSuggestion::count());
    }

    public function test_a_process_she_no_longer_manages_drops_her_suggestion_from_every_screen(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        $other = $this->staff('CreditTeamManager', 'outra@lfimovida.pt');
        [$proposal, $holder] = $this->signedProcess($gc, '5001');
        $this->connectMailbox($gc);
        $email = $this->indexed($gc, $holder->email, 'Joana Martins', 'Segue o que pediu');
        $this->triage();
        $this->assertSame('pending', ProcessEmailSuggestion::sole()->status);

        // O processo passa para outra gestora: a sugestão guardada continua «pending».
        $proposal->forceFill(['creator_id' => $other->id, 'credit_manager_id' => $other->id, 'assigned_id' => $other->id])->save();

        $this->actingAs($gc)->get(route('process-email.inbox', ['email' => $email->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('emails.data.0.suggested', false)
                ->where('selected.suggestion', null));
        $this->actingAs($gc)->postJson(route('process-email.suggestion.confirm', ['emailId' => $email->id]))->assertStatus(422);
        $this->assertNull($email->fresh()->proposal_id);
        $this->assertSame('pending', ProcessEmailSuggestion::sole()->status);
        // A nova gestora também não a vê: é da caixa da outra.
        $this->assertSame([], $this->actingAs($other)->getJson(route('process.timeline', ['processId' => $proposal->id]))->json('candidates'));
    }

    public function test_a_process_that_reached_recusado_rgpd_shows_no_suggestion_and_cannot_be_confirmed(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal, $holder] = $this->signedProcess($gc, '5001');
        $this->connectMailbox($gc);
        $email = $this->indexed($gc, $holder->email, 'Joana Martins', 'Segue o que pediu');
        $this->triage();
        $this->assertSame([$email->id], array_column($this->actingAs($gc)->getJson(route('process.timeline', ['processId' => $proposal->id]))->json('candidates'), 'id'));

        // Recusado sem passar pela retirada (a linha fica «pending» na base).
        $proposal->forceFill(['stage' => 'Recusado RGPD'])->save();

        $tl = $this->actingAs($gc)->getJson(route('process.timeline', ['processId' => $proposal->id]))->assertOk();
        $this->assertSame([], $tl->json('candidates'));
        $this->actingAs($gc)->get(route('process-email.inbox', ['email' => $email->id]))
            ->assertInertia(fn (Assert $page) => $page->where('selected.suggestion', null));
        $this->actingAs($gc)->postJson(route('process-email.suggestion.confirm', ['emailId' => $email->id]))->assertStatus(422);
        $this->assertNull($email->fresh()->proposal_id);
    }

    public function test_a_recusado_process_is_never_a_candidate(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$proposal, $holder] = $this->signedProcess($gc, '5001');
        $proposal->forceFill(['stage' => 'Recusado RGPD'])->save();
        $this->connectMailbox($gc);
        $this->indexed($gc, $holder->email, 'Joana Martins', 'Segue o que pediu');

        $this->triage();

        $this->assertSame('none', ProcessEmailSuggestion::sole()->status);
        $this->assertNull(ProcessEmailSuggestion::sole()->proposal_id);
        $this->assertSame([], $this->model->calls);
    }

    public function test_what_changes_while_the_model_thinks_is_checked_before_the_suggestion_is_stored(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$a] = $this->signedProcess($gc, '5001', 'Joana Martins', '245678913');
        [$b] = $this->signedProcess($gc, '5002', 'Rui Costa', '123456789');
        $this->bankSent($a, 'Banco Alfa', 'credito@alfa-banco.test');
        $this->bankSent($b, 'Banco Alfa', 'credito@alfa-banco.test');
        $this->connectMailbox($gc);
        $this->indexed($gc, 'analista@alfa-banco.test', 'Analista Alfa', 'Avaliação do imóvel - Rui Costa');
        $this->model->answer = json_encode(['ref' => 'C1', 'confidence' => 82, 'reason' => 'holder_named']);
        $this->model->during = fn () => $b->forceFill(['stage' => 'Recusado RGPD'])->save();

        $stats = $this->triage();

        $this->assertSame(1, $stats['llm_calls']);
        $this->assertSame(0, $stats['suggested']);
        $s = ProcessEmailSuggestion::sole();
        $this->assertSame('none', $s->status);
        $this->assertNull($s->proposal_id);
        $this->assertNull($s->reason);
    }

    private function unsign($consent): void
    {
        $consent->forceFill(['signed_at' => null])->save();
    }

    public function test_a_holder_without_signed_consent_never_reaches_the_model(): void
    {
        // A regra do OCR (André 28/10): IA só com o consentimento assinado.
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$a] = $this->signedProcess($gc, '5001', 'Joana Martins', '245678913');
        [$b, , $consentB] = $this->signedProcess($gc, '5002', 'Rui Costa', '123456789');
        $this->unsign($consentB);
        $this->bankSent($a, 'Banco Alfa', 'credito@alfa-banco.test');
        $this->bankSent($b, 'Banco Alfa', 'credito@alfa-banco.test');
        $this->connectMailbox($gc);
        // O nome de um titular sem consentimento no assunto: nem o email vai ao modelo.
        $this->indexed($gc, 'analista@alfa-banco.test', 'Analista Alfa', 'Avaliação do imóvel - Rui Costa');
        $this->model->answer = json_encode(['ref' => 'C1', 'confidence' => 82, 'reason' => 'holder_named']);

        $this->triage();

        $this->assertSame([], $this->model->calls);
        $s = ProcessEmailSuggestion::sole();
        $this->assertSame('none', $s->status);
        $this->assertSame('rules', $s->source);
        $this->assertNull($s->proposal_id);
    }

    public function test_without_signed_consent_the_rules_still_suggest_and_the_model_sees_only_consented_candidates(): void
    {
        $gc = $this->staff('CreditTeamManager', 'gc@lfimovida.pt');
        [$a, $holderA, $consentA] = $this->signedProcess($gc, '5001', 'Joana Martins', '245678913');
        [$b, , $consentB] = $this->signedProcess($gc, '5002', 'Rui Costa', '123456789');
        $this->unsign($consentA);
        $this->bankSent($a, 'Banco Alfa', 'credito@alfa-banco.test');
        $this->bankSent($b, 'Banco Alfa', 'credito@alfa-banco.test');
        $this->connectMailbox($gc);

        // 1. O remetente é o titular (regra local, nada sai): continua a sugerir.
        $mine = $this->indexed($gc, $holderA->email, 'Joana Martins', 'Segue o que pediu');
        // 2. O banco dos dois, o titular COM consentimento nomeado: o modelo só vê esse.
        $this->indexed($gc, 'analista@alfa-banco.test', 'Analista Alfa', 'Avaliação do imóvel - Rui Costa');
        $this->model->answer = json_encode(['ref' => 'C1', 'confidence' => 82, 'reason' => 'holder_named']);

        $this->triage();

        $rules = ProcessEmailSuggestion::where('process_email_id', $mine->id)->sole();
        $this->assertSame('pending', $rules->status);
        $this->assertSame('rules', $rules->source);
        $this->assertSame($a->id, (int) $rules->proposal_id);

        $this->assertCount(1, $this->model->calls);
        $sent = $this->model->calls[0][1]['content'];
        $payload = json_decode($sent, true);
        $this->assertSame(['C1'], array_column($payload['candidates'], 'ref'));
        $this->assertSame(['Rui Costa'], $payload['candidates'][0]['holders']);
        $this->assertStringNotContainsString('Joana', $sent);
        $this->assertSame($b->id, (int) ProcessEmailSuggestion::where('source', 'llm')->sole()->proposal_id);

        // O consentimento caiu enquanto o modelo pensava: a resposta não é guardada como sugestão.
        DB::table('process_email_suggestions')->where('source', 'llm')->delete();
        $this->model->during = fn () => $this->unsign($consentB);
        $this->triage();
        $this->assertSame('none', ProcessEmailSuggestion::where('source', 'llm')->sole()->status);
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

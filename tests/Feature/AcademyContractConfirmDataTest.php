<?php

namespace Tests\Feature;

use App\Models\AcademyCandidate;
use App\Models\AcademyClass;
use App\Models\AcademyConsultantContract;
use App\Models\AcademyTrainee;
use App\Models\Document;
use App\Models\User;
use App\Services\Academy\AcademyConsultantContractService;
use App\Services\Academy\CitizenCardReader;
use App\Services\Mida\Contracts\MidaProvider;
use App\Support\PortugueseIds;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1509 (parte 2) — leitura do CC da candidatura e confirmação dos dados
 * pelo formando antes de descarregar a minuta. O modelo é sempre falso: nenhum
 * pedido sai para a rede (Http::preventStrayRequests).
 */
class AcademyContractConfirmDataTest extends TestCase
{
    use RefreshDatabase;

    /** Um PNG de 1x1 sintético: o modelo falso não o lê, só tem de existir. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    /** N.º de exemplo publicado para o CC (passa o dígito de controlo). */
    private const CC = '00000000 0 ZZ4';

    private int $seq = 0;

    /** @var list<array> as mensagens que o modelo falso recebeu */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        Notification::fake();
        Http::preventStrayRequests();
        Role::findOrCreate('Trainee', 'web');
        config(['academy.contract_cc_reading_enabled' => true]);
    }

    /** @param (callable(): void)|null $during corre DENTRO da chamada ao modelo (o que acontece enquanto o Azure pensa) */
    private function fakeModel(array $answer, ?callable $during = null): void
    {
        $test = $this;
        $provider = new class($answer, $test, $during) implements MidaProvider {
            public function __construct(private array $answer, private $test, private $during)
            {
            }

            public function chat(array $messages, array $tools = []): array
            {
                $this->test->recordCall($messages);
                if ($this->during) {
                    ($this->during)();
                }

                return ['content' => json_encode($this->answer), 'tool_calls' => [], 'finish_reason' => 'stop',
                    'prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2];
            }

            public function name(): string
            {
                return 'fake';
            }
        };
        $this->app->instance(CitizenCardReader::class, new CitizenCardReader($provider));
    }

    public function recordCall(array $messages): void
    {
        $this->calls[] = $messages;
    }

    private function trainee(array $candidate = [], array $user = []): AcademyTrainee
    {
        $n = ++$this->seq;
        $u = User::factory()->create($user + ['email' => "trainee-lf1509b-$n@example.test", 'iban' => 'PT50000201231234567890154']);
        $u->assignRole('Trainee');
        $c = AcademyCandidate::create($candidate + [
            'nome_completo' => 'Formando Sintético',
            'email' => "cand-lf1509b-$n@example.test",
            'contacto' => '910000000',
            'telemovel' => '910000000',
            'data_nascimento' => '1990-05-04',
            'nif' => '123456789',
            'numero_cc' => self::CC,
            'validade_cc' => now()->addYears(3)->toDateString(),
            'morada' => 'Rua Sintética, 1',
            'codigo_postal' => '1000-001',
            'localidade' => 'Lisboa',
            'status' => 'registered',
        ]);
        $class = AcademyClass::create(['nome' => 'Turma A', 'tipo' => 'consultor', 'status' => 'in_progress']);

        return AcademyTrainee::create([
            'candidate_id' => $c->id,
            'user_id' => $u->id,
            'class_id' => $class->id,
            'registration_date' => now()->toDateString(),
            'status' => 'in_training',
        ])->load('candidate', 'user');
    }

    private function contract(AcademyTrainee $t, array $extra = []): AcademyConsultantContract
    {
        Storage::disk('private')->put("academy/contracts/{$t->id}/minuta.pdf", '%PDF-1.4 minuta');

        return AcademyConsultantContract::create($extra + [
            'trainee_id' => $t->id,
            'status' => 'generated',
            'contract_path' => "academy/contracts/{$t->id}/minuta.pdf",
            'generated_at' => now(),
        ]);
    }

    private function ccPhoto(AcademyTrainee $t, string $type = 'cc_frente'): Document
    {
        $path = "academy/candidates/{$t->candidate_id}/{$type}.png";
        Storage::disk('private')->put($path, Crypt::encrypt(base64_decode(self::PNG)));

        return Document::create([
            'name' => "$type.png", 'path' => $path, 'size' => 70, 'url' => null, 'is_public' => false,
            'encrypted' => true, 'academy_specific' => true, 'document_type' => $type,
            'candidate_id' => $t->candidate_id, 'created_by' => $t->user_id,
        ]);
    }

    private function service(): AcademyConsultantContractService
    {
        return app(AcademyConsultantContractService::class);
    }

    private function goodAnswer(): array
    {
        return [
            'document_number' => '000000000ZZ4',
            'expiry_date' => now()->addYears(4)->format('Y-m-d'),
            'nif' => '123456789',
            'full_name' => 'FORMANDO DA SILVA SINTÉTICO',
            'birth_date' => '1991-02-03',
        ];
    }

    private function props(User $user): array
    {
        return $this->actingAs($user)->get(route('academy.trainee.contract'))->assertOk()->viewData('page')['props'];
    }

    private function confirmPayload(array $over = []): array
    {
        return $over + [
            'nome_completo' => 'Formando Sintético',
            'data_nascimento' => '1990-05-04',
            'nif' => '123456789',
            'numero_cc' => self::CC,
            'validade_cc' => now()->addYears(3)->toDateString(),
            'morada' => 'Rua Confirmada, 2',
            'codigo_postal' => '4000-002',
            'localidade' => 'Porto',
            'email' => 'confirmado@example.test',
            'telemovel' => '920000000',
        ];
    }

    // ------------------------------------------------------------------ validação

    public function test_identifier_check_digits(): void
    {
        $this->assertSame('00000000 0 ZZ4', PortugueseIds::citizenCardNumber('000000000zz4'));
        $this->assertNull(PortugueseIds::citizenCardNumber('00000000 0 ZZ5'), 'dígito de controlo errado');
        $this->assertNull(PortugueseIds::citizenCardNumber('12345678'), 'formato curto');
        $this->assertSame('123456789', PortugueseIds::nif('123 456 789'));
        $this->assertNull(PortugueseIds::nif('123456780'));
        $this->assertNull(PortugueseIds::nif('412345678'), 'primeiro algarismo que não é de um NIF');
    }

    public function test_values_that_fail_validation_are_discarded(): void
    {
        $reader = new CitizenCardReader(new class implements MidaProvider {
            public function chat(array $messages, array $tools = []): array { return []; }
            public function name(): string { return 'x'; }
        });

        $this->assertSame([], $reader->validated([
            'document_number' => '00000000 0 ZZ5',
            'expiry_date' => now()->subDay()->format('Y-m-d'),
            'nif' => '123456780',
            'full_name' => 'X',
            'birth_date' => now()->subYears(5)->format('Y-m-d'),
        ]));
        $this->assertSame([], $reader->validated(['expiry_date' => '2031-02-30', 'birth_date' => 'ontem', 'full_name' => 'Nome 123 Teste']));

        $ok = $reader->validated($this->goodAnswer());
        $this->assertSame(self::CC, $ok['numero_cc']);
        $this->assertSame('123456789', $ok['nif']);
        $this->assertSame('Formando da Silva Sintético', $ok['nome_completo']);
        $this->assertSame('1991-02-03', $ok['data_nascimento']);
        $this->assertArrayHasKey('validade_cc', $ok);
        $this->assertSame('2030-06-15', $reader->validated(['expiry_date' => '15 06 2030'])['validade_cc'] ?? null);
    }

    // ------------------------------------------------------------------ leitura do CC

    public function test_cc_reading_fills_only_empty_fields_and_records_the_source(): void
    {
        $this->fakeModel($this->goodAnswer() + []);
        $t = $this->trainee(['numero_cc' => null, 'validade_cc' => null, 'nif' => '987654321'], ['taxpayer_number' => null]);
        $this->ccPhoto($t, 'cc_frente');
        $this->ccPhoto($t, 'cc_verso');
        $contract = $this->contract($t);

        $props = $this->props($t->user);

        $c = $t->candidate->fresh();
        $this->assertSame(self::CC, $c->numero_cc);
        $this->assertNotNull($c->validade_cc);
        $this->assertSame('987654321', $c->nif, 'o NIF escrito pelo formando não é tocado');
        $this->assertSame('Formando Sintético', $c->nome_completo, 'nem o nome');
        $this->assertSame('1990-05-04', $c->data_nascimento->toDateString());

        $contract->refresh();
        $this->assertSame(['numero_cc' => 'cc', 'validade_cc' => 'cc'], $contract->contract_data_sources);
        $this->assertNotNull($contract->cc_read_at);

        $this->assertCount(1, $this->calls);
        $images = array_filter($this->calls[0][1]['content'], fn ($p) => ($p['type'] ?? '') === 'image_url');
        $this->assertCount(2, $images, 'frente e verso');

        $byKey = collect($props['confirmation']['fields'])->keyBy('key');
        $this->assertTrue($byKey['numero_cc']['from_cc']);
        $this->assertFalse($byKey['nif']['from_cc']);
        $this->assertSame(self::CC, $byKey['numero_cc']['value']);
    }

    /** LF-1556 review LOW-1 — the shared reader asks the model only for the five fields of the application. */
    public function test_the_academy_reading_asks_only_for_its_own_fields(): void
    {
        $this->fakeModel($this->goodAnswer() + ['nationality' => 'PRT', 'sex' => 'M', 'birth_place' => 'LISBOA']);
        $t = $this->trainee(['numero_cc' => null]);
        $this->ccPhoto($t);
        $this->contract($t);

        $this->props($t->user);

        $this->assertCount(1, $this->calls);
        $prompt = $this->calls[0][0]['content'];
        foreach (['document_number', 'expiry_date', 'nif', 'full_name', 'birth_date'] as $key) {
            $this->assertStringContainsString('"'.$key.'"', $prompt, $key);
        }
        foreach (['nationality', 'sex', 'birth_place'] as $key) {
            $this->assertStringNotContainsString('"'.$key.'"', $prompt, $key);
        }
    }

    public function test_the_cc_is_read_once_even_when_the_reading_fails(): void
    {
        $this->fakeModel(['document_number' => 'ilegível']);
        $t = $this->trainee(['numero_cc' => null]);
        $this->ccPhoto($t);
        $contract = $this->contract($t);

        $this->props($t->user);
        $this->props($t->user);

        $this->assertCount(1, $this->calls);
        $this->assertNull($t->candidate->fresh()->numero_cc);
        $this->assertNotNull($contract->fresh()->cc_read_at);
        $this->assertEmpty($contract->fresh()->contract_data_sources);
    }

    public function test_no_reading_when_the_flag_is_off_or_nothing_is_missing(): void
    {
        $this->fakeModel($this->goodAnswer());

        config(['academy.contract_cc_reading_enabled' => false]);
        $off = $this->trainee(['numero_cc' => null]);
        $this->ccPhoto($off);
        $this->contract($off);
        $props = $this->props($off->user);
        $this->assertNotNull($props['confirmation'], 'desligada a leitura, o formulário pede o que falta');

        config(['academy.contract_cc_reading_enabled' => true]);
        $complete = $this->trainee();
        $this->ccPhoto($complete);
        $this->contract($complete);
        $this->assertNull($this->props($complete->user)['confirmation'], 'tudo escrito pelo formando: sem formulário');

        $this->assertCount(0, $this->calls);
    }

    public function test_extracted_values_are_not_logged(): void
    {
        $this->fakeModel($this->goodAnswer());
        $t = $this->trainee(['numero_cc' => null]);
        $this->ccPhoto($t);
        $this->contract($t);

        $logged = [];
        Log::listen(function ($event) use (&$logged) {
            $logged[] = $event->message . json_encode($event->context);
        });

        $this->props($t->user);

        foreach ($logged as $line) {
            $this->assertStringNotContainsString('ZZ4', $line);
            $this->assertStringNotContainsString('000000000', $line);
        }
    }

    // ------------------------------------------------------------------ formulário

    public function test_the_minuta_is_held_until_the_data_is_confirmed(): void
    {
        $t = $this->trainee(['morada' => null], ['morada' => null]);
        $this->contract($t);

        $this->actingAs($t->user)
            ->get(route('academy.trainee.contract.file', 'minuta'))
            ->assertRedirect(route('academy.trainee.contract'));

        $props = $this->props($t->user);
        $this->assertContains('morada', collect($props['confirmation']['fields'])->where('missing', true)->pluck('key')->all());
    }

    public function test_confirming_saves_to_the_application_and_regenerates_the_minuta(): void
    {
        $t = $this->trainee(['morada' => null, 'numero_cc' => null], ['morada' => null, 'iban' => null]);
        $contract = $this->contract($t, ['contract_data_sources' => ['validade_cc' => 'cc']]);
        $oldPath = $contract->contract_path;

        $this->actingAs($t->user)
            ->post(route('academy.trainee.contract.confirm'), $this->confirmPayload(['numero_cc' => '000000000zz4', 'iban' => 'pt50 0002 0123 1234 5678 9015 4']))
            ->assertRedirect(route('academy.trainee.contract'))
            ->assertSessionHasNoErrors();

        $c = $t->candidate->fresh();
        $this->assertSame('Rua Confirmada, 2', $c->morada);
        $this->assertSame(self::CC, $c->numero_cc, 'normalizado como vem impresso');
        $this->assertSame('4000-002', $c->codigo_postal);
        $this->assertSame("cand-lf1509b-{$this->seq}@example.test", $c->email, 'o email nunca se escreve aqui');
        $this->assertSame('PT50000201231234567890154', $t->user->fresh()->iban);

        $contract->refresh();
        $this->assertNotNull($contract->data_confirmed_at);
        $this->assertSame('cc_confirmado', $contract->contract_data_sources['validade_cc']);
        $this->assertSame('formando', $contract->contract_data_sources['morada']);
        $this->assertNotSame($oldPath, $contract->contract_path, 'minuta regenerada');
        Storage::disk('private')->assertExists($contract->contract_path);
        Storage::disk('private')->assertMissing($oldPath);

        $data = $this->service()->contractData($t->fresh(['candidate', 'user']));
        $this->assertSame('4000-002 Porto', $data['codigo_postal_localidade']);
        $this->assertSame('Rua Confirmada, 2', $data['morada']);

        $this->assertNull($this->props($t->user)['confirmation'], 'confirmado uma vez, não volta a pedir');
        $this->actingAs($t->user)->get(route('academy.trainee.contract.file', 'minuta'))->assertOk();
    }

    public function test_invalid_answers_are_refused(): void
    {
        $t = $this->trainee(['morada' => null]);
        $contract = $this->contract($t);

        $this->actingAs($t->user)
            ->post(route('academy.trainee.contract.confirm'), $this->confirmPayload([
                'nif' => '123456780', 'validade_cc' => now()->subDay()->toDateString(), 'codigo_postal' => '4000', 'morada' => '',
            ]))
            ->assertSessionHasErrors(['nif', 'validade_cc', 'codigo_postal', 'morada']);

        $this->assertNull($contract->fresh()->data_confirmed_at);
        $this->assertNull($t->candidate->fresh()->morada);
    }

    public function test_an_existing_iban_is_not_changed_by_the_form(): void
    {
        $t = $this->trainee(['morada' => null]);
        $this->contract($t);

        $this->actingAs($t->user)
            ->post(route('academy.trainee.contract.confirm'), $this->confirmPayload(['iban' => 'PT50999999999999999999999']))
            ->assertSessionHasNoErrors();

        $this->assertSame('PT50000201231234567890154', $t->user->fresh()->iban);
    }

    public function test_a_trainee_only_confirms_their_own_data(): void
    {
        $owner = $this->trainee(['morada' => null]);
        $ownerContract = $this->contract($owner);
        $other = $this->trainee(['morada' => null]);
        $this->contract($other);

        $this->actingAs($other->user)
            ->post(route('academy.trainee.contract.confirm'), $this->confirmPayload() + ['trainee_id' => $owner->id, 'candidate_id' => $owner->candidate_id])
            ->assertSessionHasNoErrors();

        $this->assertNull($owner->candidate->fresh()->morada, 'os dados do outro formando ficam como estavam');
        $this->assertNull($ownerContract->fresh()->data_confirmed_at);
        $this->assertSame('Rua Confirmada, 2', $other->candidate->fresh()->morada);

        // Sem papel de formando, a rota nem chega ao controller.
        $staff = User::factory()->create();
        $this->actingAs($staff)->post(route('academy.trainee.contract.confirm'), $this->confirmPayload())->assertRedirect();
        $this->assertNull($owner->candidate->fresh()->morada);
    }

    public function test_after_confirmation_or_delivery_the_form_refuses(): void
    {
        $t = $this->trainee(['morada' => null]);
        $this->contract($t, ['status' => 'validated']);

        $this->actingAs($t->user)
            ->post(route('academy.trainee.contract.confirm'), $this->confirmPayload())
            ->assertSessionHasErrors('error');
        $this->assertNull($t->candidate->fresh()->morada);
    }

    // ------------------------------------------------------- revisão (ronda 2)

    public function test_a_posted_email_is_ignored_and_linking_is_unaffected(): void
    {
        $t = $this->trainee(['morada' => null]);
        $this->contract($t);
        $original = $t->candidate->email;

        $byKey = collect($this->props($t->user)['confirmation']['fields'])->keyBy('key');
        $this->assertFalse($byKey['email']['editable'], 'o email só se mostra');
        $this->assertFalse($byKey['email']['missing']);

        $victimEmail = 'outra.pessoa-lf1509@example.test';
        $this->actingAs($t->user)
            ->post(route('academy.trainee.contract.confirm'), $this->confirmPayload(['email' => $victimEmail]))
            ->assertSessionHasNoErrors();

        $this->assertSame($original, $t->candidate->fresh()->email);
        $this->assertArrayNotHasKey('email', (array) AcademyConsultantContract::where('trainee_id', $t->id)->first()?->contract_data_sources);

        // Quem se registar com esse email não fica ligado à candidatura deste formando.
        $victim = User::factory()->create(['email' => $victimEmail]);
        $linked = AcademyTrainee::ensureRecordFor($victim);
        $this->assertNotSame($t->candidate_id, $linked->candidate_id);

        // Nem o serviço o escreve, venha de onde vier.
        $t3 = $this->trainee(['morada' => null]);
        $this->service()->confirmData($t3, $this->contract($t3), $this->confirmPayload(['email' => $victimEmail]));
        $this->assertNotSame($victimEmail, $t3->candidate->fresh()->email);

        // Um email inválido também não é motivo de recusa: nem é lido.
        $t2 = $this->trainee(['morada' => null]);
        $this->contract($t2);
        $this->actingAs($t2->user)
            ->post(route('academy.trainee.contract.confirm'), $this->confirmPayload(['email' => 'não é email']))
            ->assertSessionHasNoErrors();
    }

    public function test_a_blank_email_alone_does_not_ask_for_a_form_that_cannot_fix_it(): void
    {
        $t = $this->trainee(['email' => ''], ['email' => '']);
        $this->contract($t);

        $this->assertNotContains('email', $this->service()->missingContractFields($t));
        $this->assertNull($this->props($t->user)['confirmation'], 'o email não se escreve no formulário: não o pede');
    }

    public function test_the_reader_makes_one_short_attempt_without_waiting_out_a_429(): void
    {
        config(['services.mida.provider' => 'azure', 'services.mida.azure' => [
            'endpoint' => 'https://lf1509-fake.openai.azure.com', 'api_key' => 'k', 'deployment' => 'd', 'api_version' => '2024-10-21',
        ]]);
        Http::fake(['*' => Http::response(['error' => ['code' => '429']], 429, ['Retry-After' => '30'])]);

        $reader = app(CitizenCardReader::class);
        $provider = (new \ReflectionProperty($reader, 'provider'))->getValue($reader);
        $this->assertSame(20, (new \ReflectionProperty($provider, 'requestTimeoutSeconds'))->getValue($provider));
        $this->assertSame(1, (new \ReflectionProperty($provider, 'rateLimitMaxAttempts'))->getValue($provider));

        $t = $this->trainee(['numero_cc' => null]);
        $this->ccPhoto($t);
        $contract = $this->contract($t);

        $started = microtime(true);
        $props = $this->props($t->user);
        $this->assertLessThan(5, microtime(true) - $started, 'sem esperar o Retry-After');

        Http::assertSentCount(1);
        $this->assertNotNull($props['confirmation'], 'a falha só deixa o formulário a pedir o que falta');
        $this->assertNotNull($contract->fresh()->cc_read_at);
        $this->assertNull($t->candidate->fresh()->numero_cc);
    }

    public function test_a_confirmation_during_the_reading_wins(): void
    {
        $t = null;
        $contract = null;
        $this->fakeModel($this->goodAnswer(), function () use (&$t, &$contract) {
            // O formando (noutro separador) confirma enquanto o Azure lê.
            $t->candidate->newQuery()->whereKey($t->candidate_id)->update(['numero_cc' => '11111111 1 ZZ1']);
            AcademyConsultantContract::whereKey($contract->id)->update([
                'data_confirmed_at' => now(), 'contract_data_sources' => json_encode(['numero_cc' => 'formando']),
            ]);
        });
        $t = $this->trainee(['numero_cc' => null, 'validade_cc' => null]);
        $this->ccPhoto($t);
        $contract = $this->contract($t);

        $this->service()->prefillFromCitizenCard($t, $contract);

        $c = $t->candidate->fresh();
        $this->assertSame('11111111 1 ZZ1', $c->numero_cc, 'o que o formando confirmou fica');
        $this->assertNull($c->validade_cc, 'depois de confirmado, a leitura não toca em nada');
        $this->assertSame(['numero_cc' => 'formando'], $contract->fresh()->contract_data_sources);
        $this->assertCount(1, $this->calls);
    }

    public function test_the_reading_fills_only_what_is_still_empty_in_the_database_and_keeps_other_sources(): void
    {
        $t = null;
        $this->fakeModel($this->goodAnswer(), function () use (&$t) {
            $t->candidate->newQuery()->whereKey($t->candidate_id)->update(['numero_cc' => '11111111 1 ZZ1']);
        });
        $t = $this->trainee(['numero_cc' => null, 'validade_cc' => null]);
        $this->ccPhoto($t);
        $contract = $this->contract($t, ['contract_data_sources' => ['morada' => 'formando']]);

        $this->service()->prefillFromCitizenCard($t, $contract);

        $c = $t->candidate->fresh();
        $this->assertSame('11111111 1 ZZ1', $c->numero_cc, 'escrito entretanto: a leitura não o pisa');
        $this->assertNotNull($c->validade_cc);
        $this->assertSame(['morada' => 'formando', 'validade_cc' => 'cc'], $contract->fresh()->contract_data_sources);
        $this->assertSame(['morada' => 'formando', 'validade_cc' => 'cc'], $contract->contract_data_sources, 'o objeto do pedido também');
    }

    public function test_a_stale_contract_does_not_read_the_cc_twice(): void
    {
        $this->fakeModel($this->goodAnswer());
        $t = $this->trainee(['numero_cc' => null]);
        $this->ccPhoto($t);
        $contract = $this->contract($t);
        // Outro pedido já marcou a leitura; este ainda tem o contrato antigo em memória.
        // (Um minuto antes: o MySQL não conta como alterada uma linha que fica igual.)
        AcademyConsultantContract::whereKey($contract->id)->update(['cc_read_at' => now()->subMinute()]);

        $this->service()->prefillFromCitizenCard($t, $contract);

        $this->assertCount(0, $this->calls);
        $this->assertNull($t->candidate->fresh()->numero_cc);
    }

    public function test_a_second_confirmation_does_not_overwrite_the_first(): void
    {
        $t = $this->trainee(['morada' => null]);
        $contract = $this->contract($t);
        $stale = $contract->replicate()->forceFill(['id' => $contract->id]);
        $stale->exists = true;

        $this->service()->confirmData($t, $contract, $this->confirmPayload(['morada' => 'Primeira, 1']));
        $this->service()->confirmData($t->fresh(['candidate', 'user']), $stale, $this->confirmPayload(['morada' => 'Segunda, 2']));

        $this->assertSame('Primeira, 1', $t->candidate->fresh()->morada);
    }

    public function test_a_trainee_without_an_application_is_not_blocked_and_gets_no_500(): void
    {
        $t = $this->trainee(['morada' => null]);
        $this->contract($t);
        // Órfão: a candidatura desapareceu sem cascata (MyISAM no dev/prod).
        \Illuminate\Support\Facades\Schema::disableForeignKeyConstraints();
        \Illuminate\Support\Facades\DB::table('academy_candidates')->where('id', $t->candidate_id)->delete();
        \Illuminate\Support\Facades\Schema::enableForeignKeyConstraints();
        $this->assertNotNull(AcademyTrainee::find($t->id));

        $this->assertNull($this->props($t->user)['confirmation'], 'sem candidatura não há onde gravar: sem formulário');
        $this->actingAs($t->user)->get(route('academy.trainee.contract.file', 'minuta'))->assertOk();

        $this->actingAs($t->user)
            ->post(route('academy.trainee.contract.confirm'), $this->confirmPayload())
            ->assertRedirect(route('academy.trainee.contract'))
            ->assertSessionHasErrors(['error' => 'Não foi possível guardar os dados: a sua inscrição na Academia não foi encontrada. Fale com a Academia.']);
    }

    // ------------------------------------------------------------------ RGPD

    public function test_the_sources_go_with_the_id_copy_and_the_contract(): void
    {
        $t = $this->trainee();
        $contract = $this->contract($t, ['contract_data_sources' => ['numero_cc' => 'cc_confirmado']]);

        $this->service()->purgeIdDocument($contract, AcademyConsultantContract::PURGE_CONVERTED);
        $this->assertNull($contract->fresh()->contract_data_sources);

        $contract->forceFill(['contract_data_sources' => ['nif' => 'cc']])->save();
        $this->service()->purgeContractFiles($contract->fresh(), AcademyConsultantContract::PURGE_UNCONVERTED);
        $this->assertNull($contract->fresh()->contract_data_sources);
    }
}

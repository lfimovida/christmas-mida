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

    private function fakeModel(array $answer): void
    {
        $test = $this;
        $provider = new class($answer, $test) implements MidaProvider {
            public function __construct(private array $answer, private $test)
            {
            }

            public function chat(array $messages, array $tools = []): array
            {
                $this->test->recordCall($messages);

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
        $this->assertSame('confirmado@example.test', $c->email);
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

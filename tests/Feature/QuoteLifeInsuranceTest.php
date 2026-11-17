<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Insurance\RealVidaHabitacaoSimulator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\Feature\Support\FakesRealVida;
use Tests\TestCase;

/**
 * LF-1099 — o endpoint quoteLifeInsurance que a aplicação de uma FINE passa a
 * disparar automaticamente. O SOAP da Real Vida é sempre mockado (bind do
 * simulador no contentor): estes testes cobrem o CONTRATO que o frontend
 * automático precisa — sucesso devolve o prémio formatado + a proveniência
 * simulador_lf; qualquer falha é um 422 com mensagem legível (toast), NUNCA um
 * 500 — porque no fluxo automático não há GC a olhar para um stack trace.
 */
class QuoteLifeInsuranceTest extends TestCase
{
    use RefreshDatabase;
    use FakesRealVida;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function makeProposal(bool $withBirthDate = true): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'stage'              => 'Documentos Aprovados',
            'priority'           => 'media',
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'requested_capital' => 150000,
            'financing_type'    => 'Nova Aquisição',
        ]);

        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'João Silva',
            'email'               => 'joao@teste.pt',
            'phone_number'        => '912345678',
            'first_holder'        => true,
            'birth_date'          => $withBirthDate ? '1985-04-12' : null,
        ])->save();

        return $proposal;
    }

    private function quote(Proposal $proposal, array $overrides = [])
    {
        return $this->actingAs($this->makeUser('CreditManager'))->postJson(
            route('process.simulate-life-insurance', $proposal->id),
            $overrides + [
                'loan_amount' => '150.000,00€',
                'duracao'     => '30',
                'spread'      => '0,75%',
                'euribor'     => '3,346%',
            ]
        );
    }

    /**
     * Revisão L-19 (LF-100211): uma célula Duração com dois números não é «em
     * falta» — diz à GC que a corrija, e não chama o segurador.
     */
    public function test_a_duration_cell_with_two_numbers_says_what_to_fix(): void
    {
        $this->mock(RealVidaHabitacaoSimulator::class, function ($mock) {
            $mock->shouldNotReceive('quoteMonthly');
        });

        foreach (['35 anos (420 meses)', '2 anos e 6 meses'] as $duracao) {
            $this->quote($this->makeProposal(), ['duracao' => $duracao])
                ->assertStatus(422)
                ->assertJson(['success' => false, 'message' => 'A duração tem mais do que um valor — corrige a célula (ex.: 30).']);
        }
    }

    public function test_a_successful_quote_returns_the_formatted_premium_and_our_provenance(): void
    {
        $this->mock(RealVidaHabitacaoSimulator::class, function ($mock) {
            $mock->shouldReceive('quoteMonthly')
                ->once()
                ->withArgs(function (array $input) {
                    // O que a coluna do mapa tem de chegar ao segurador: a data
                    // de nascimento do titular, o capital e o prazo em ANOS.
                    return $input['birth_date_1'] === '1985-04-12'
                        && (int) $input['term_years'] === 30
                        && abs($input['capital'] - 150000.0) < 0.01;
                })
                ->andReturn(['monthly' => 85.86, 'annual' => 1030.32, 'raw' => []]);
        });

        $this->quote($this->makeProposal())
            ->assertStatus(200)
            ->assertJson([
                'success' => true,
                'value'   => '85,86€',
                'source'  => RealVidaHabitacaoSimulator::SOURCE,
            ]);
    }

    /**
     * LF-1145 — as coberturas do nosso seguro vêm das Configurações Gerais
     * (por omissão as três ligadas: ITP 60%, Doenças Graves, capital
     * atualizado) e a resposta diz o que está coberto e que o valor é estimado,
     * para o mapa e o PDF o poderem dizer ao cliente.
     */
    public function test_the_quote_carries_the_cover_settings_and_says_what_is_covered(): void
    {
        $this->mock(RealVidaHabitacaoSimulator::class, function ($mock) {
            $mock->shouldReceive('quoteMonthly')
                ->once()
                ->withArgs(fn (array $input) => $input['itp60'] === true
                    && $input['doencas_graves'] === true
                    && $input['update_capital'] === true)
                ->andReturn([
                    'monthly' => 10.59,
                    'annual' => 127.10,
                    'coverages' => ['Morte', 'Invalidez Absoluta e Definitiva', 'Invalidez Total e Permanente 60%', 'Doenças Graves'],
                    'coverages_label' => 'Morte, Invalidez Absoluta e Definitiva, Invalidez Total e Permanente 60% e Doenças Graves — capital atualizado com o empréstimo',
                    'projection' => [],
                    'raw' => [],
                ]);
        });

        $this->quote($this->makeProposal())
            ->assertStatus(200)
            ->assertJson([
                'success' => true,
                'value' => '10,59€',
                'annual' => 127.10,
                'estimated' => true,
                'coverages' => 'Morte, Invalidez Absoluta e Definitiva, Invalidez Total e Permanente 60% e Doenças Graves — capital atualizado com o empréstimo',
                'source' => RealVidaHabitacaoSimulator::SOURCE,
            ]);
    }

    public function test_covers_switched_off_in_the_backoffice_reach_the_insurer_switched_off(): void
    {
        \App\Models\GeneralSetting::setValue('life_quote_itp60', false);
        \App\Models\GeneralSetting::setValue('life_quote_doencas_graves', false);
        \App\Models\GeneralSetting::setValue('life_quote_update_capital', false);

        $this->mock(RealVidaHabitacaoSimulator::class, function ($mock) {
            $mock->shouldReceive('quoteMonthly')
                ->once()
                ->withArgs(fn (array $input) => $input['itp60'] === false
                    && $input['doencas_graves'] === false
                    && $input['update_capital'] === false)
                ->andReturn(['monthly' => 5.73, 'annual' => 68.768, 'coverages_label' => 'Morte e Invalidez Absoluta e Definitiva — capital fixo no montante do empréstimo', 'raw' => []]);
        });

        $this->quote($this->makeProposal())
            ->assertStatus(200)
            ->assertJson(['success' => true, 'value' => '5,73€']);
    }

    public function test_a_map_duration_in_months_reaches_the_insurer_in_years(): void
    {
        // Mapa antigo preenchido à mão: 360 MESES têm de virar 30 anos
        // (validação #190: 480 meses seguiam como 480 anos e tudo era recusado).
        $this->mock(RealVidaHabitacaoSimulator::class, function ($mock) {
            $mock->shouldReceive('quoteMonthly')
                ->once()
                ->withArgs(fn (array $input) => (int) $input['term_years'] === 30)
                ->andReturn(['monthly' => 42.10, 'annual' => null, 'raw' => []]);
        });

        $this->quote($this->makeProposal(), ['duracao' => '360'])
            ->assertStatus(200)
            ->assertJson(['success' => true, 'value' => '42,10€']);
    }

    public function test_a_business_refusal_is_a_422_with_the_insurers_reason(): void
    {
        $this->mock(RealVidaHabitacaoSimulator::class, function ($mock) {
            $mock->shouldReceive('quoteMonthly')
                ->andThrow(new \RuntimeException('Prazo (anos) máximo do empréstimo : 57'));
        });

        $this->quote($this->makeProposal())
            ->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'Prazo (anos) máximo do empréstimo : 57',
            ]);
    }

    public function test_a_transport_failure_is_a_422_with_a_fixed_message(): void
    {
        // Falha de transporte: o corpo da resposta do segurador (SOAP faults,
        // hostnames internos) fica no log — ao browser vai um texto fixo.
        $this->mock(RealVidaHabitacaoSimulator::class, function ($mock) {
            $mock->shouldReceive('quoteMonthly')
                ->andThrow(new \Exception('cURL error 7: connect() to internal-host:8443 failed'));
        });

        $response = $this->quote($this->makeProposal());

        $response->assertStatus(422)->assertJson(['success' => false]);
        $this->assertStringNotContainsString('internal-host', $response->json('message'));
    }

    /**
     * MED (revisão 4 do #337) — o tipo da excepção do simulador VH decide em
     * QUE ramo este endpoint cai, e os dois ramos mostram coisas diferentes:
     * `\RuntimeException` são as NOSSAS frases em pt-PT e vão para o ecrã da
     * Gestora de Crédito; tudo o resto leva um texto fixo, porque a mensagem
     * pode trazer coisas do segurador.
     *
     * `InsurerHttpException` («VH API call failed: HTTP 500») é técnica e em
     * inglês: tem de cair no segundo ramo, como caía a `\Exception` que
     * substituiu. Se alguém lhe mudar a classe-base para `\RuntimeException`,
     * a frase aparece no Mapa de Simulações — a mesma família de defeito que o
     * LF-1153 foi remover dos simuladores, mudada de ecrã.
     */
    public function test_an_insurer_http_failure_never_puts_its_technical_message_on_the_gc_screen(): void
    {
        $this->mock(RealVidaHabitacaoSimulator::class, function ($mock) {
            $mock->shouldReceive('quoteMonthly')->andThrow(new \App\Exceptions\InsurerHttpException(
                500,
                '<html><body>Server Error in Application — internal-host:8443</body></html>',
                'VH API call failed: HTTP 500'
            ));
        });

        $response = $this->quote($this->makeProposal());

        $response->assertStatus(422)->assertJson([
            'success' => false,
            'message' => 'O simulador da Real Vida não respondeu. Preencha o valor do nosso seguro à mão.',
        ]);
        // As duas primeiras são o discriminador de hoje: estão na MENSAGEM, e
        // é a mensagem que o ramo `\RuntimeException` mostraria.
        //
        // As duas últimas são do CORPO, que hoje vive só na propriedade e
        // nunca entra na mensagem («VH API call failed: HTTP {status}») — não
        // teriam caminho para o ecrã nem com a classe-base trocada. Ficam como
        // guarda para a frente: até este PR o serviço lançava
        // `new \Exception('VH API call failed: ' . $response->body())`, com o
        // corpo DENTRO da mensagem, e é essa combinação — corpo na mensagem
        // mais a classe-base errada — que põe um hostname interno no Mapa de
        // Simulações.
        foreach (['VH API call failed', 'HTTP 500', 'internal-host', 'Server Error'] as $leak) {
            $this->assertStringNotContainsString($leak, $response->getContent(), "«{$leak}» chegou ao ecrã da GC");
        }
    }

    /** O contrato por trás do teste acima, dito directamente. */
    public function test_the_insurer_http_exception_is_not_a_runtime_exception(): void
    {
        $e = new \App\Exceptions\InsurerHttpException(500, 'corpo', 'VH API call failed: HTTP 500');

        $this->assertInstanceOf(\Exception::class, $e);
        $this->assertNotInstanceOf(
            \RuntimeException::class,
            $e,
            'quoteLifeInsurance() separa por este tipo: uma RuntimeException põe a mensagem no ecrã da GC.'
        );
    }

    /**
     * LF-100406 — sem credenciais da Real Vida a GC lê que o simulador não está
     * configurado (a frase é nossa: `InsurerNotConfiguredException` é uma
     * `\RuntimeException` via `InsurerUnavailableException`), e nada sai.
     */
    public function test_without_real_vida_credentials_the_gc_is_told_to_fill_it_by_hand_and_nothing_is_sent(): void
    {
        $this->fakeRealVida();

        // Âncora: com credenciais o mesmo pedido chega ao SOAP falso.
        $this->quote($this->makeProposal())->assertStatus(200)->assertJson(['success' => true]);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'apiSimuladorRH'));
        $before = Http::recorded()->count();

        config(['services.real_vida.vh.username' => '']);

        $this->quote($this->makeProposal())
            ->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => (new \App\Exceptions\InsurerNotConfiguredException())->getMessage(),
            ]);
        $this->assertSame($before, Http::recorded()->count(), 'Sem credenciais saiu um pedido para a Real Vida.');
    }

    public function test_a_missing_birth_date_is_a_422_before_any_soap_call(): void
    {
        $this->mock(RealVidaHabitacaoSimulator::class, function ($mock) {
            $mock->shouldReceive('quoteMonthly')->never();
        });

        $this->quote($this->makeProposal(withBirthDate: false))
            ->assertStatus(422)
            ->assertJson(['success' => false]);
    }

    /**
     * LF-100418 — o 422 diz QUE titular não tem a data e onde se preenche. Os
     * nomes acabam em letras diferentes («Silva» / «Costa») para que um nome
     * cortado ou trocado de titular se veja.
     */
    public function test_a_missing_birth_date_names_the_holder_who_needs_it(): void
    {
        $this->mock(RealVidaHabitacaoSimulator::class, function ($mock) {
            $mock->shouldReceive('quoteMonthly')->never();
        });

        $proposal = $this->makeProposal(withBirthDate: false);

        $message = $this->quote($proposal)->assertStatus(422)->json('message');
        $this->assertSame(
            'Falta a data de nascimento do 1.º titular (João Silva). Preencha-a em «Editar» no cartão do titular e simule de novo, ou preencha o seguro de vida à mão.',
            $message
        );

        // Com um 2.º titular também sem data, a mensagem nomeia os dois.
        (new AccountHolder())->forceFill([
            'funding_proposal_id' => FundingProposal::where('proposal_id', $proposal->id)->value('id'),
            'name'                => 'Maria Costa',
            'email'               => 'maria@teste.pt',
            'phone_number'        => '912345679',
            'first_holder'        => false,
            'birth_date'          => null,
        ])->save();

        $message = $this->quote($proposal->fresh())->assertStatus(422)->json('message');
        $this->assertSame(
            'Faltam as datas de nascimento do 1.º titular (João Silva) e do 2.º titular (Maria Costa). Preencha-as em «Editar» no cartão de cada titular e simule de novo, ou preencha o seguro de vida à mão.',
            $message
        );
    }

    private function addSecondHolder(Proposal $proposal, ?string $birthDate): void
    {
        (new AccountHolder())->forceFill([
            'funding_proposal_id' => FundingProposal::where('proposal_id', $proposal->id)->value('id'),
            'name'                => 'Maria Costa',
            'email'               => 'maria2@teste.pt',
            'phone_number'        => '912345670',
            'first_holder'        => false,
            'birth_date'          => $birthDate,
        ])->save();
    }

    /**
     * LF-100439 — dois titulares, os dois com data: a cotação leva as DUAS
     * datas ao segurador e a resposta diz que cobre 2 pessoas.
     */
    public function test_two_dated_holders_are_both_quoted(): void
    {
        $this->mock(RealVidaHabitacaoSimulator::class, function ($mock) {
            $mock->shouldReceive('quoteMonthly')
                ->once()
                ->withArgs(fn (array $input) => $input['birth_date_1'] === '1985-04-12'
                    && $input['birth_date_2'] === '1988-11-23')
                ->andReturn(['monthly' => 120.40, 'annual' => 1444.80, 'raw' => []]);
        });

        $proposal = $this->makeProposal();
        $this->addSecondHolder($proposal, '1988-11-23');

        $this->quote($proposal->fresh())
            ->assertStatus(200)
            ->assertJson(['success' => true, 'value' => '120,40€', 'holders' => 2]);
    }

    /**
     * LF-100439 — o 2.º titular sem data de nascimento recusa com 422 e diz
     * quem é. Antes ia `birth_date_2 = null` ao simulador, que cotava UMA
     * pessoa para um crédito de duas (200, sem aviso).
     */
    public function test_a_second_holder_without_birth_date_is_a_422_naming_them(): void
    {
        $this->mock(RealVidaHabitacaoSimulator::class, function ($mock) {
            $mock->shouldReceive('quoteMonthly')->never();
        });

        $proposal = $this->makeProposal();
        $this->addSecondHolder($proposal, null);

        $this->quote($proposal->fresh())
            ->assertStatus(422)
            ->assertExactJson([
                'success' => false,
                'message' => 'Falta a data de nascimento do 2.º titular (Maria Costa). Preencha-a em «Editar» no cartão do titular e simule de novo, ou preencha o seguro de vida à mão.',
            ]);
    }

    public function test_a_consultant_cannot_quote(): void
    {
        $proposal = $this->makeProposal();

        $this->actingAs($this->makeUser('Consultant'))->postJson(
            route('process.simulate-life-insurance', $proposal->id),
            ['loan_amount' => '150.000,00€', 'duracao' => '30']
        )->assertStatus(403);
    }

    /**
     * LF-1529 — the map's «TAN» row (stored as `euribor`) is the loan's whole
     * rate. Sent as the SOAP <Euribor>, a fixed offer at 5,1% was refused by
     * Real Vida («… menor ou igual que 5 %», prod proposal 293) and the cell
     * stayed empty. It now reaches the insurer split within its limits
     * (Euribor 0–5%, spread 0–2,5%), adding up to the TAN.
     */
    public function test_a_fixed_offer_above_five_percent_reaches_the_insurer_within_its_limits(): void
    {
        $this->fakeRealVida();

        $this->quote($this->makeProposal(), ['euribor' => '5,1%', 'spread' => ''])
            ->assertStatus(200)
            ->assertJson(['success' => true]);

        $this->assertSame(['euribor' => '5', 'spread' => '0.1'], $this->sentRates());
    }

    /** LF-1529 — a variable offer sends the Euribor without the spread, and the spread once. */
    public function test_a_variable_offer_sends_the_euribor_without_the_spread(): void
    {
        $this->fakeRealVida();

        $this->quote($this->makeProposal(), ['euribor' => '3,622%', 'spread' => '0,9%'])
            ->assertStatus(200)
            ->assertJson(['success' => true]);

        $this->assertSame(['euribor' => '2.722', 'spread' => '0.9'], $this->sentRates());
    }

    /** The <Euribor> and <Spread> of the last SOAP request sent to the VH simulator. */
    private function sentRates(): array
    {
        $soap = Http::recorded()
            ->map(fn ($pair) => $pair[0])
            ->filter(fn ($request) => str_contains($request->url(), 'apiSimuladorRH'))
            ->last();
        $this->assertNotNull($soap, 'Nothing was sent to the VH simulator.');

        preg_match('#<Euribor>([^<]*)</Euribor>#', $soap->body(), $euribor);
        preg_match('#<Spread>([^<]*)</Spread>#', $soap->body(), $spread);

        return ['euribor' => $euribor[1] ?? null, 'spread' => $spread[1] ?? null];
    }
}

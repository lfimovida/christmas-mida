<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Commission;
use App\Models\CommissionStatus;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\MockModeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100151 — a rede de segurança do MODO DE FORMAÇÃO.
 *
 * Um Formando (papel Trainee) está PERMANENTEMENTE em modo de treino:
 * MockModeService::isMockModeEnabled() é literalmente hasRole('Trainee'). Os
 * ecrãs de crédito abrem-lhe (checkAccess() deixa o Trainee passar de
 * propósito, para ele ver a aplicação) e os dados que manipula vivem em
 * sessão. ensureNotMockMode() é o que impede que um pedido dele chegue à base
 * de dados REAL — apagar um titular, mandar os documentos de um cliente aos
 * bancos, descarregar os PDFs de um processo verdadeiro.
 *
 * Tinha 23 chamadas na aplicação e ZERO testes até 30/08.
 *
 * O que se fixa aqui:
 *  - um Formando é RECUSADO em escritas/leituras reais guardadas;
 *  - um utilizador normal NÃO é afetado (senão o "teste" passaria com a
 *    aplicação inteira partida);
 *  - a FORMA da recusa. O ensureNotMockMode() lança uma \Exception NUA
 *    (MockModeService.php:97), que sai como 500 — já mordeu antes e a #205
 *    corrigiu-o num endpoint devolvendo um 404 com mensagem. Assertamos o que
 *    o utilizador RECEBE, não só que "algo rebentou", para que qualquer
 *    mudança nessa forma (500 → 404/403 com mensagem PT) seja deliberada e
 *    apareça neste ficheiro.
 */
class MockModeFailSafeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Trainee', 'CreditManager', 'CEO', 'Consultant'] as $roleName) {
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

    private function makeCreditProposal(): Proposal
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

        return Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $this->makeUser('Consultant')->id,
            'stage'              => 'Novo',
            'priority'           => 'media',
        ]);
    }

    // -- a premissa: o Formando está SEMPRE em modo de treino ---------------

    public function test_a_trainee_is_permanently_in_mock_mode_and_others_never_are(): void
    {
        $this->actingAs($this->makeUser('Trainee'));
        $this->assertTrue(MockModeService::isMockModeEnabled());

        $this->actingAs($this->makeUser('CreditManager'));
        $this->assertFalse(MockModeService::isMockModeEnabled());

        // Fail-safe: nem sequer o flag de sessão põe um não-Formando em treino.
        session(['mock_mode_enabled' => true]);
        $this->assertFalse(MockModeService::isMockModeEnabled());
    }

    // -- a FORMA da recusa -------------------------------------------------

    /**
     * O contrato de serviço, isolado do HTTP: lança, e lança com a mensagem
     * que a aplicação regista. É a base de tudo o que se segue.
     */
    public function test_ensure_not_mock_mode_throws_for_a_trainee_and_passes_for_everyone_else(): void
    {
        $this->actingAs($this->makeUser('CreditManager'));
        MockModeService::ensureNotMockMode(); // não lança
        $this->addToAssertionCount(1);

        $this->actingAs($this->makeUser('Trainee'));
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Mock mode is enabled - database operations are not allowed');
        MockModeService::ensureNotMockMode();
    }

    /**
     * O que o Formando RECEBE hoje: uma \Exception nua não é uma
     * HttpException, por isso o handler devolve 500 — o mesmo sintoma que a
     * #205 teve de corrigir à mão num endpoint. NÃO é a forma desejável (o
     * ideal seria 403/404 com mensagem PT), mas é a forma REAL, e é isso que
     * um teste tem de dizer. Se alguém melhorar a recusa, este teste falha e
     * obriga a atualizar a expectativa de propósito.
     */
    public function test_the_refusal_surfaces_as_a_server_error_not_as_a_polite_403(): void
    {
        $proposal = $this->makeCreditProposal();

        $response = $this->actingAs($this->makeUser('Trainee'))
            ->postJson(route('process.add-holder', $proposal->id), []);

        $response->assertStatus(500);
        // Confirma que o 500 é ESTE fail-safe e não outro rebentamento qualquer.
        $this->assertInstanceOf(\Exception::class, $response->exception);
        $this->assertSame(
            'Mock mode is enabled - database operations are not allowed',
            $response->exception->getMessage()
        );
    }

    // -- os pontos de passagem escolhidos ----------------------------------
    //
    // Das 23 chamadas, a maioria está dentro do `else` de um
    // `if (isMockModeEnabled())` — defesa em profundidade que um Formando
    // nunca alcança. Escolhemos as que um Formando ATINGE mesmo, porque estão
    // logo a seguir a checkAccess() (que o deixa entrar), e uma de outro
    // controlador, para que o teste não fique preso ao
    // ProcessManagementController:
    //
    //   1. process.add-holder            — escrita: cria um titular real
    //   2. process.remove-holder         — escrita destrutiva: apaga um titular
    //   3. process.send-documents-to-banks — sai da aplicação: email real aos bancos
    //   4. process.docs.download-selected — exfiltração: PDFs reais do cliente
    //   5. api/commissions/{id}/receipt  — OUTRO controlador
    //                                      (CommissionReceiptController::upload)

    public static function guardedProcessEndpoints(): array
    {
        return [
            'adicionar titular (escrita)'      => ['postJson', 'process.add-holder'],
            'enviar aos bancos (email real)'   => ['postJson', 'process.send-documents-to-banks'],
            'descarregar documentos (leitura)' => ['getJson', 'process.docs.download-selected'],
        ];
    }

    #[DataProvider('guardedProcessEndpoints')]
    public function test_a_trainee_is_refused_on_guarded_process_endpoints(string $verb, string $route): void
    {
        Mail::fake();
        Storage::fake('private');

        $proposal = $this->makeCreditProposal();

        $this->actingAs($this->makeUser('Trainee'))
            ->{$verb}(route($route, $proposal->id))
            ->assertStatus(500);

        // Nada saiu da aplicação por causa deste pedido.
        Mail::assertNothingSent();
    }

    /**
     * O mesmo pedido, feito por quem NÃO está em modo de treino, NÃO é parado
     * pelo fail-safe. Sem isto, um "teste" de recusa passaria com a aplicação
     * inteira em 500 — exatamente a falsa confiança que queremos evitar.
     */
    public function test_a_non_trainee_is_not_stopped_by_the_fail_safe(): void
    {
        $proposal = $this->makeCreditProposal();

        $response = $this->actingAs($this->makeUser('CreditManager'))
            ->postJson(route('process.add-holder', $proposal->id), []);

        // Passa o fail-safe e chega à validação do pedido (payload vazio → 422
        // com erros de validação). O que importa é que NÃO é o 500 do modo de
        // treino.
        $response->assertStatus(422);
        $this->assertNotSame(
            'Mock mode is enabled - database operations are not allowed',
            $response->exception?->getMessage()
        );
    }

    /** Escrita destrutiva: apagar um titular de um processo real. */
    public function test_a_trainee_cannot_remove_an_account_holder(): void
    {
        $proposal = $this->makeCreditProposal();

        $this->actingAs($this->makeUser('Trainee'))
            ->deleteJson(route('process.remove-holder', ['proposalId' => $proposal->id, 'holderId' => 1]))
            ->assertStatus(500);
    }

    /**
     * Leitura do estado de um processo REAL (o polling do ecrã de detalhe).
     *
     * LF-1583: um separador antigo com um processo real aberto continua a
     * sondar depois de o browser entrar como Formando. Isto é rotina, não um
     * incidente: 404 como o detalhe, sem o CRITICAL nem o 500 do fail-safe.
     */
    public function test_a_trainee_polling_the_live_state_of_a_real_process_gets_a_404_not_a_500(): void
    {
        $proposal = $this->makeCreditProposal();
        Log::spy();

        $response = $this->actingAs($this->makeUser('Trainee'))
            ->getJson(route('process.detail.state', $proposal->id))
            ->assertNotFound();

        // Não revela nada do processo e não acorda o alerta.
        $response->assertJsonMissingPath('revision');
        $response->assertJsonMissingPath('stage');
        Log::shouldNotHaveReceived('error');

        // Contraprova de que o 404 vem do modo de treino e não do próprio
        // endpoint: um id de processo MOCK é servido normalmente ao Formando.
        $this->actingAs($this->makeUser('Trainee'))
            ->getJson(route('process.detail.state', 'mock_process_1'))
            ->assertOk()
            ->assertJson(['revision' => 'mock']);
    }

    /** Outro controlador: anexar um recibo a uma comissão REAL. */
    public function test_a_trainee_cannot_attach_a_receipt_to_a_real_commission(): void
    {
        Storage::fake('private');
        Storage::fake('public');

        $status = CommissionStatus::where('slug', 'pending-receipt')->first();
        if (! $status) {
            $status = new CommissionStatus();
            $status->forceFill(['slug' => 'pending-receipt', 'name' => 'Pendente de Recibo'])->save();
        }

        $trainee = $this->makeUser('Trainee');

        $commission = Commission::create([
            'month'                => 1,
            'year'                 => 2026,
            'user_id'              => $trainee->id,
            'commission_status_id' => $status->id,
            'gross_commission'     => 100,
            'net_amount'           => 90,
        ]);

        $this->actingAs($trainee)
            ->postJson('/api/commissions/' . $commission->id . '/receipt', [
                'file' => UploadedFile::fake()->create('recibo.pdf', 10, 'application/pdf'),
            ])
            ->assertStatus(500);

        // Nada foi guardado: nem ficheiro, nem recibo na comissão real.
        $this->assertSame([], Storage::disk('private')->allFiles());
        $this->assertSame(0, \App\Models\CommissionReceipt::where('commission_id', $commission->id)->count());
    }
    /**
     * Apagar um documento REAL do painel do processo (processos/documents/{id}).
     * O Formando só tem documentos de exercício (mock_doc_…); um id real era
     * apanhado pelo fail-safe e saía como 500. Passou a ser 404, como o
     * documento de exercício que não é dele — e o documento fica.
     */
    public function test_a_trainee_deleting_a_real_process_document_gets_a_404_not_a_500(): void
    {
        Storage::fake('private');
        $proposal = $this->makeCreditProposal();
        $doc = new \App\Models\Document();
        $doc->forceFill(['name' => 'Recibo.pdf', 'path' => 'proposals/' . $proposal->id . '/recibo.pdf', 'size' => 10, 'proposal_id' => $proposal->id])->save();

        $this->actingAs($this->makeUser('Trainee'))
            ->deleteJson(route('process.delete-document', ['documentId' => $doc->id]))
            ->assertNotFound();
        $this->assertDatabaseHas('documents', ['id' => $doc->id]);

        // Âncora: a mesma rota apaga-o a quem pode (a Gestão de Crédito).
        $this->actingAs($this->makeUser('CreditManager'))
            ->deleteJson(route('process.delete-document', ['documentId' => $doc->id]))
            ->assertSuccessful();
        $this->assertDatabaseMissing('documents', ['id' => $doc->id]);
    }

    /**
     * Abrir o detalhe de um processo REAL (/processos/detalhe/{id}). Um
     * Formando só tem processos de exercício (mock_process_…); um id real era
     * apanhado pelo fail-safe e saía como 500. Passou a ser 404, como o
     * processo de exercício que não é dele (e como o apagar de documentos).
     */
    public function test_a_trainee_opening_a_real_process_detail_gets_a_404_not_a_500(): void
    {
        // A página de detalhe resolve nomes de cargos: precisa do conjunto real.
        $this->seed(\Database\Seeders\RolesSeeder::class);
        $proposal = $this->makeCreditProposal();

        $this->actingAs($this->makeUser('Trainee'))
            ->get("/processos/detalhe/{$proposal->id}")
            ->assertNotFound();

        // Âncora: a mesma página abre a quem a pode ver.
        $this->actingAs($this->makeUser('CreditManager'))
            ->get("/processos/detalhe/{$proposal->id}")
            ->assertOk();
    }
}

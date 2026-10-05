<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\Mida\MidaToolRegistry;
use App\Services\ProcessClientEmailService;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100446 — os documentos NÃO-identidade de um processo de crédito
 * (recibos de vencimento, IRS, extratos, mapa do BdP, documentos do imóvel,
 * respostas do cliente por email) decidem-se por CARGO e relação ao processo,
 * nunca pelo is_interno («Interno (pagamento de salário)»). Decisão do André
 * de 05/10/2026, a extensão da decisão 3 da LF-100415 (#473).
 *
 * O coração é a matriz: cada cenário (cargo × relação × is_interno) contra as
 * oito portas por onde um destes documentos se lê, se anexa ou se mexe:
 *
 *   L  lista no detalhe do processo (permissions.canViewDocuments)
 *   D  /documentos/{id}/descarregar (DocumentsController)
 *   Z  ZIP «descarregar selecionados»
 *   B  anexar ao envio aos bancos (process.send-documents-to-banks)
 *   E  anexar ao email ao cliente (ProcessClientEmailService::attachableDocuments
 *      pela porta do compositor, process.client-email.state)
 *   U  carregar (process.upload-document)
 *   X  apagar (process.delete-document)
 *   M  a ferramenta da Mida get_process_documents_status
 *
 * Cada cenário corre com is_interno a 0 E a 1 e as duas respostas têm de ser
 * iguais (a caixa não decide); e a resposta tem de ser a esperada.
 */
class ProcessDocumentRoleMatrixTest extends TestCase
{
    use RefreshDatabase;

    private const OPS = ['L', 'D', 'Z', 'B', 'E', 'U', 'X', 'M'];

    /**
     * O esperado, cenário a cenário (1 = permitido). Ver a tabela no PR.
     * A equipa de crédito (CEO, Super Gestora, a GC atribuída) faz tudo;
     * o Diretor Financeiro e a Coordenadora Administrativa veem nos processos
     * que abrem (como no CC, IdentityDocumentAccess::TRANSVERSAL_ROLES) mas
     * não carregam, não apagam, não escrevem ao cliente nem aos bancos; o
     * Diretor de Operações e o SuperAdmin só pela porta genérica (o atalho
     * $isAdmin do DocumentsController, triado na LF-100446 como esperado);
     * a rede comercial não vê a documentação do crédito (o Consultor só
     * submete no seu, LF-253); os restantes, nada.
     */
    private const EXPECTED = [
        'CEO'                           => 'LDZBEUXM',
        'CreditManager'                 => 'LDZBEUXM',
        'GC atribuída'                  => 'LDZBEUXM',
        'GC de outro processo'          => '--------',
        'TeamDirector do criador'       => '--------',
        'JuniorDistrictDirector do criador' => '--------',
        'Coordinator do criador'        => '--------',
        'Consultor criador'             => '-----U--',
        'Consultor sem relação'         => '--------',
        'RealEstateAgent (rede externa)' => '--------',
        '3D Designer'                   => '--------',
        'MarketingDirector'             => '--------',
        'FinancialDirector'             => 'LDZ----M',
        'OperationsDirector'            => '-D------',
        'AdministrativeCoordinator responsável' => 'LDZ----M',
        'SuperAdmin'                    => '-D------',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        Storage::fake('public');
        Mail::fake();

        $this->seed(RolesSeeder::class);
        Role::findOrCreate('3D Designer', 'web');
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'seguros']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function user(string $role, bool $interno, ?User $supervisor = null): User
    {
        $user = User::factory()->create([
            'is_interno'           => $interno,
            'can_access_insurance' => true,
            'supervisor_id'        => $supervisor?->id,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function creditProposal(User $creator, ?User $gc = null, ?User $assigned = null): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente de Validação', 'business_sector_id' => 2])->save();
        }

        $proposal = new Proposal();
        $proposal->forceFill([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $creator->id,
            'credit_manager_id'  => $gc?->id,
            'assigned_id'        => $assigned?->id,
            'priority'           => 'media',
            'stage'              => 'Documentos requisitados',
            'number'             => 'GC-' . uniqid(),
        ])->save();

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'Titular Crédito',
            'email'               => 'titular@teste.pt',
            'phone_number'        => '910000001',
            'first_holder'        => true,
        ])->save();

        return $proposal->fresh();
    }

    /** Um recibo de vencimento carregado no processo — não é documento de identidade. */
    private function payslip(Proposal $proposal): Document
    {
        $path = 'documents/recibo_' . uniqid() . '.pdf';
        Storage::disk('private')->put($path, 'conteudo-recibo');

        $doc = new Document();
        $doc->forceFill([
            'name'          => 'Recibo de vencimento.pdf',
            'path'          => $path,
            'size'          => 15,
            'proposal_id'   => $proposal->id,
            'document_type' => 'other',
            'is_sensitive'  => true,
            'review_status' => 'pending',
        ])->save();

        return $doc->fresh();
    }

    /**
     * Monta o cenário: [utilizador, processo].
     */
    private function scenario(string $name, bool $interno): array
    {
        $consultant = fn (?User $sup = null) => $this->user('Consultant', false, $sup);

        switch ($name) {
            case '3D Designer':
                return [$this->user('3D Designer', $interno), $this->creditProposal($consultant())];
            case 'CEO':
            case 'CreditManager':
            case 'RealEstateAgent (rede externa)':
            case 'MarketingDirector':
            case 'FinancialDirector':
            case 'OperationsDirector':
            case 'SuperAdmin':
                $role = explode(' ', $name)[0];
                return [$this->user($role, $interno), $this->creditProposal($consultant())];
            case 'GC atribuída':
                $gc = $this->user('CreditTeamManager', $interno);
                return [$gc, $this->creditProposal($consultant(), $gc)];
            case 'GC de outro processo':
                $gc = $this->user('CreditTeamManager', $interno);
                return [$gc, $this->creditProposal($consultant(), $this->user('CreditTeamManager', true))];
            case 'TeamDirector do criador':
            case 'JuniorDistrictDirector do criador':
            case 'Coordinator do criador':
                $boss = $this->user(explode(' ', $name)[0], $interno);
                return [$boss, $this->creditProposal($consultant($boss))];
            case 'Consultor criador':
                $me = $this->user('Consultant', $interno);
                return [$me, $this->creditProposal($me)];
            case 'Consultor sem relação':
                return [$this->user('Consultant', $interno), $this->creditProposal($consultant())];
            case 'AdministrativeCoordinator responsável':
                $ac = $this->user('AdministrativeCoordinator', $interno);
                return [$ac, $this->creditProposal($consultant(), null, $ac)];
        }

        throw new \LogicException($name);
    }

    private static function allowed(int $status): bool
    {
        return $status < 400 || $status === 422;
    }

    /** As oito respostas, como 'LDZBEUXM' com '-' onde é recusado. */
    private function row(User $user, Proposal $proposal): string
    {
        $doc = $this->payslip($proposal);
        $out = array_fill_keys(self::OPS, false);

        // L — o detalhe do processo.
        $res = $this->actingAs($user)->get(route('process.detail', ['processId' => $proposal->id]));
        if ($res->getStatusCode() === 200) {
            $res->assertInertia(function ($page) use (&$out) {
                $out['L'] = (bool) ($page->toArray()['props']['permissions']['canViewDocuments'] ?? false);
            });
        }

        // D — a porta genérica.
        $out['D'] = $this->actingAs($user)->get(route('documents.download', $doc->id))->getStatusCode() === 200;

        // Z — o ZIP.
        $out['Z'] = $this->actingAs($user)
            ->get(route('process.docs.download-selected', ['proposalId' => $proposal->id, 'ids' => (string) $doc->id]))
            ->getStatusCode() === 200;

        // B — o envio aos bancos com o documento anexado: só conta a recusa
        // de acesso (403/404); uma recusa de validação/negócio passou a porta.
        $status = $this->actingAs($user)->post(route('process.send-documents-to-banks', $proposal->id), [
            'note'         => 'Segue a documentação.',
            'recipients'   => [['bank_name' => 'CGD', 'email' => 'gestor@cgd.example']],
            'document_ids' => [$doc->id],
        ])->getStatusCode();
        $out['B'] = !in_array($status, [403, 404], true);

        // E — os documentos que o compositor do email ao cliente oferece.
        $res = $this->actingAs($user)->getJson(route('process.client-email.state', $proposal->id));
        $out['E'] = $res->getStatusCode() === 200
            && collect($res->json('documents'))->pluck('id')->contains($doc->id);

        // U — carregar.
        $status = $this->actingAs($user)->post(route('process.upload-document', $proposal->id), [
            'file'          => UploadedFile::fake()->create('IRS.pdf', 20, 'application/pdf'),
            'document_type' => 'other',
        ])->getStatusCode();
        $out['U'] = !in_array($status, [403, 404], true);

        // X — apagar.
        $status = $this->actingAs($user)->delete(route('process.delete-document', $doc->id))->getStatusCode();
        $out['X'] = !in_array($status, [403, 404], true);

        // M — a Mida (ferramenta de revisão documental).
        Auth::setUser($user);
        $result = app(MidaToolRegistry::class)->execute('get_process_documents_status', ['process_id' => $proposal->id], $user);
        $out['M'] = (bool) $result['ok'];

        return implode('', array_map(fn ($op) => $out[$op] ? $op : '-', self::OPS));
    }

    public function test_role_matrix_for_non_identity_documents_ignores_is_interno(): void
    {
        $actual = [];
        foreach (array_keys(self::EXPECTED) as $name) {
            foreach ([false, true] as $interno) {
                [$user, $proposal] = $this->scenario($name, $interno);
                $actual[$name][$interno ? 1 : 0] = $this->row($user, $proposal);
            }
        }

        $table = collect($actual)->map(fn ($r, $name) => sprintf('%-40s interno=0 %s  interno=1 %s', $name, $r[0], $r[1]))->implode("\n");
        if ($out = getenv('LF100446_MATRIX_OUT')) {
            file_put_contents($out, $table . "\n");
        }

        $problems = [];
        foreach (self::EXPECTED as $name => $expected) {
            foreach ([0, 1] as $interno) {
                if ($actual[$name][$interno] !== $expected) {
                    $problems[] = sprintf('%s (interno=%d): esperado %s, obtido %s', $name, $interno, $expected, $actual[$name][$interno]);
                }
            }
        }

        $this->assertSame([], $problems, "Matriz:\n" . $table);
    }

    /**
     * A Gestora de Crédito atribuída e a Super Gestora mantêm as oito
     * operações — a condição do André de 05/10 — e não dependem da caixa.
     */
    public function test_assigned_gc_and_credit_manager_keep_every_operation(): void
    {
        foreach (['GC atribuída', 'CreditManager'] as $name) {
            [$user, $proposal] = $this->scenario($name, false);
            $this->assertSame('LDZBEUXM', $this->row($user, $proposal), $name);
        }
    }
}

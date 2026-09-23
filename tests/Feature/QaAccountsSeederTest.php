<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Funding;
use App\Models\InsuranceType;
use App\Models\PaymentSplitting;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\QaAccountsSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100274 — o seeder de QA.
 *
 * Três coisas que só um teste consegue provar antes de a coisa ir para dev:
 * que a guarda recusa correr onde não deve, que correr duas vezes não duplica
 * nada, e que a password escrita por hash directo AUTENTICA MESMO — que é a
 * armadilha desta tarefa (o modelo User descarta silenciosamente uma escrita
 * de password fora das rotas de reposição).
 */
class QaAccountsSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'NationalCoordinator', 'Consultant', 'TeamDirector',
            'JuniorDistrictDirector', 'AdministrativeCoordinator',
        ] as $role) {
            Role::findOrCreate($role, 'web');
        }

        // Vários destes modelos de referência têm `$fillable` restrito (o `id`
        // não está lá), por isso a sementeira mínima corre sem guarda.
        Model::unguarded(fn () => $this->seedReferenceData());
    }

    private function seedReferenceData(): void
    {
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);

        PolicyStatus::firstOrCreate(['id' => 1], ['name' => 'Ativa', 'slug' => 'active']);
        PolicyStatus::firstOrCreate(['id' => 2], ['name' => 'Cancelada', 'slug' => 'cancelled']);

        InsuranceType::firstOrCreate(['id' => 2], [
            'business_sector_id' => 1,
            'name' => 'Seguro de Vida Habitação',
            'slug' => 'home-life',
            'rv_code' => 'QA-HL',
        ]);

        PaymentSplitting::firstOrCreate(['id' => 1], ['name' => 'Mensal', 'order' => 1]);

        foreach ([
            [1, 'Aprovada', 'insurance-approved', 1],
            [2, 'Pendente de Validação', 'insurance-pending-validation', 1],
            [5, 'Pendente de Elementos', 'insurance-pending-elements', 1],
            [7, 'Recusada', 'insurance-refused', 1],
            [8, 'Pendente de Validação', 'funding-pending-validation', 2],
        ] as [$id, $name, $slug, $sector]) {
            ProposalStatus::firstOrCreate(['id' => $id], [
                'name' => $name,
                'slug' => $slug,
                'business_sector_id' => $sector,
            ]);
        }
    }

    public function test_recusa_correr_em_producao(): void
    {
        app()['env'] = 'production';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/APP_ENV=production/');

        (new QaAccountsSeeder())->run();
    }

    public function test_recusa_um_ambiente_desconhecido(): void
    {
        app()['env'] = 'homologacao';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/não está em/u');

        (new QaAccountsSeeder())->run();
    }

    public function test_recusa_quando_o_app_url_aponta_para_producao(): void
    {
        // O APP_ENV de dev é literalmente `staging`, por isso a guarda tem de
        // saber olhar para o domínio e não só para o ambiente.
        config(['app.url' => 'https://lfimovida.pt']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/aponta para produção/u');

        (new QaAccountsSeeder())->run();
    }

    public function test_cria_as_contas_com_papeis_e_hierarquia(): void
    {
        (new QaAccountsSeeder())->run();

        $this->assertSame(9, User::where('email', 'like', 'qa+%@invalid.example')->count());

        $de = $this->qa('teamdirector');
        $ddj = $this->qa('juniordistrictdirector');

        $this->assertTrue($de->hasRole('TeamDirector'));
        $this->assertTrue($ddj->hasRole('JuniorDistrictDirector'));
        $this->assertTrue($this->qa('nationalcoordinator')->hasRole('NationalCoordinator'));
        $this->assertTrue($this->qa('administrativecoordinator')->hasRole('AdministrativeCoordinator'));

        // O separador Equipa do #342 precisa de gente: reportes directos E um
        // nível a mais, senão «Com a equipa» e «Individual» dão o mesmo número
        // e o interruptor nem aparece.
        $this->assertSame(3, $de->subordinates()->count());
        $this->assertSame(2, $ddj->subordinates()->count());
        $this->assertSame($ddj->id, $de->supervisor_id);
        $this->assertSame($this->qa('consultor1')->id, $this->qa('consultor3')->supervisor_id);

        // Toda a gente é identificável a olho nu.
        foreach (User::where('email', 'like', 'qa+%@invalid.example')->get() as $user) {
            $this->assertStringStartsWith('[QA] ', $user->name);
        }
    }

    public function test_a_password_autentica_mesmo(): void
    {
        (new QaAccountsSeeder())->run();

        foreach (User::where('email', 'like', 'qa+%@invalid.example')->get() as $user) {
            $this->assertTrue(
                Auth::attempt(['email' => $user->email, 'password' => 'QaLf2026!seed']),
                "login falhou para {$user->email}"
            );
            Auth::logout();
        }
    }

    public function test_repoe_a_password_de_uma_conta_pre_existente(): void
    {
        // O caso que interessa: a conta já existe com outra password (foi o que
        // aconteceu em dev, onde as cinco contas foram criadas à mão). O
        // `$user->password = …` normal seria descartado em silêncio.
        $existing = User::forceCreate([
            'name' => 'Conta antiga',
            'email' => 'qa+consultant@invalid.example',
            'password' => Hash::make('outra-coisa-qualquer'),
        ]);

        (new QaAccountsSeeder())->run();

        $existing->refresh();
        $this->assertTrue(Hash::check('QaLf2026!seed', $existing->password));
        $this->assertSame('[QA] Consultor Base', $existing->name);
        $this->assertSame(1, User::where('email', $existing->email)->count());
    }

    public function test_e_idempotente(): void
    {
        (new QaAccountsSeeder())->run();

        $before = $this->census();

        (new QaAccountsSeeder())->run();

        $this->assertSame($before, $this->census());
    }

    public function test_poe_producao_no_mes_corrente(): void
    {
        (new QaAccountsSeeder())->run();

        $start = now()->startOfMonth()->toDateString();
        $end = now()->endOfMonth()->toDateString();
        $consultant = $this->qa('consultant');

        // «Ativas»: policies.start_date no mês, estado activo, sem cancel_date.
        $this->assertSame(2, Policy::where('user_id', $consultant->id)
            ->where('policy_status_id', 1)
            ->whereNull('cancel_date')
            ->whereBetween('start_date', [$start, $end])
            ->count());

        // «Canceladas»: filtra por cancel_date, não por start_date — a apólice
        // cancelada começou há meses de propósito.
        $this->assertSame(1, Policy::where('user_id', $consultant->id)
            ->whereNotNull('cancel_date')
            ->whereBetween('cancel_date', [$start, $end])
            ->count());
        $this->assertSame(0, Policy::where('user_id', $consultant->id)
            ->whereNotNull('cancel_date')
            ->whereBetween('start_date', [$start, $end])
            ->count());

        // «Pendentes» soma seis estados diferentes; tem de haver mais do que um.
        $pending = Proposal::where('creator_id', $consultant->id)
            ->where('business_sector_id', 1)
            ->whereIn('proposal_status_id', ProposalStatus::insurancePendingIds())
            ->whereBetween('created_at', [$start . ' 00:00:00', $end . ' 23:59:59'])
            ->get();

        $this->assertCount(2, $pending);
        $this->assertCount(2, $pending->pluck('proposal_status_id')->unique());

        // E a lista do «Mais >>» (Team.jsx:489, que vai sem status_id) tem de
        // trazer mais do que o cartão, senão o desacordo não se vê.
        $this->assertSame(4, Proposal::where('creator_id', $consultant->id)
            ->where('business_sector_id', 1)
            ->whereBetween('created_at', [$start . ' 00:00:00', $end . ' 23:59:59'])
            ->count());

        // Crédito: uma escritura registada («Efetuadas») e um processo
        // escriturado SEM linha em fundings («Por registar»).
        $this->assertSame(1, Funding::where('user_id', $consultant->id)
            ->whereBetween('deed_date', [$start, $end])
            ->count());

        $deededWithoutFunding = Proposal::where('business_sector_id', 2)
            ->where('assigned_id', $consultant->id)
            ->where('stage', 'Escriturado')
            ->whereNotIn('id', Funding::whereNotNull('proposal_id')->pluck('proposal_id'))
            ->count();

        $this->assertSame(1, $deededWithoutFunding);
    }

    public function test_nao_gasta_numeros_da_sequencia_real_de_processos(): void
    {
        // Proposal::booted() numera qualquer processo de crédito que nasça sem
        // número, a partir de uma sequência global e contínua. Deixá-lo gerar
        // gastaria números reais em linhas de teste.
        (new QaAccountsSeeder())->run();

        $this->assertSame(0, Proposal::where('business_sector_id', 2)
            ->where('number', 'not like', 'QA-%')
            ->count());

        $this->assertSame('5001', Proposal::generateNumber());
    }

    private function qa(string $key): User
    {
        return User::where('email', "qa+{$key}@invalid.example")->firstOrFail();
    }

    /** @return array<string, int> */
    private function census(): array
    {
        return [
            'users' => User::count(),
            'policies' => Policy::count(),
            'proposals' => Proposal::count(),
            'fundings' => Funding::count(),
            'insurance_proposals' => \App\Models\InsuranceProposal::count(),
            'policyholders' => \App\Models\Policyholder::count(),
            'roles' => \Illuminate\Support\Facades\DB::table('model_has_roles')->count(),
        ];
    }
}

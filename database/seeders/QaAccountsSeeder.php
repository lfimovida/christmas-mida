<?php

namespace Database\Seeders;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Funding;
use App\Models\FundingProposal;
use App\Models\InsuranceProposal;
use App\Models\InsuranceType;
use App\Models\PaymentSplitting;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\Policyholder;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use RuntimeException;

/**
 * Contas de QA (uma por papel) MAIS o mínimo de negócio que as torna
 * verificáveis — LF-100274.
 *
 * ## Porquê existe
 *
 * Dev corre um dump de produção e não tinha uma única conta sintética: quem
 * precisasse de confirmar o comportamento de um papel ou não o fazia, ou
 * entrava com a conta de uma pessoa real. Isso já aconteceu (21/09/2026).
 *
 * A validação ao vidro de cinco PRs de dashboards (#338-#342) expôs a segunda
 * metade do problema: contas vazias não chegam. As dashboards contam SEMPRE o
 * mês corrente por omissão (DashboardController::applyDateRange), e em dev a
 * produção de 2026 para em Agosto — todos os cartões do mês liam 0 e ninguém
 * conseguia distinguir «correcto e vazio» de «query partida». As contas de
 * director também não tinham ninguém abaixo, por isso o separador Equipa — o
 * objectivo inteiro do #342 — renderizava contra nada.
 *
 * Este seeder trata das duas coisas: as contas, e o mínimo de produção NO MÊS
 * CORRENTE de que elas precisam para que cada cartão possa ser conferido
 * contra a sua própria lista.
 *
 * ## Regras que este seeder respeita
 *
 * - **Só insere.** Nenhuma linha que não seja do QA é lida para escrita. Os
 *   únicos UPDATEs que faz são sobre linhas cujo email é `qa+…@invalid.example`
 *   (ou cujo `number` começa por `QA-`), e só para as repor no estado desejado.
 * - **Idempotente.** Correr duas vezes dá o mesmo resultado: as chaves são
 *   determinísticas (email para utilizadores, `number` para apólices, propostas
 *   e escrituras) e a password só é reescrita quando deixa de conferir.
 * - **Não envia email.** Nenhum dos modelos tocados tem observer, notificação
 *   ou evento de criação (verificado: não existe `app/Observers/`, não existe
 *   `EventServiceProvider`, o único listener auto-descoberto é
 *   `LogProposalEmail` e esse reage a `NotificationSent`). Mesmo assim o
 *   seeder põe `Mail::fake()` e `Notification::fake()` à cabeça: em dev o
 *   `MAIL_MAILER` é SMTP a sério e a garantia não pode depender de eu ter
 *   lido bem o código.
 * - **Visível a olho nu.** Toda a gente e todas as linhas que este seeder cria
 *   carregam o prefixo `[QA]` no nome e `QA-` no número. Ver
 *   `docs/qa-seeder.md` para a discussão de porque é isto e não um filtro por
 *   domínio de email.
 *
 * ## O que NÃO semeia, e porquê
 *
 * Comissões, salários e recibos (`commissions`, `commission_policies`,
 * `salary_payments`, `policy_payments`). A dashboard da Direcção Financeira lê
 * esses agregados à escala da empresa, sem filtro por utilizador — semear lá
 * dentro não punha números numa conta de QA, punha-os nos totais que a L&F usa
 * para conferir corridas de comissões reais. É exactamente o que a LF-100274
 * pede para não acontecer.
 */
class QaAccountsSeeder extends Seeder
{
    /** Prefixo do nome de tudo o que este seeder cria. */
    private const NAME_PREFIX = '[QA] ';

    /** Prefixo do `number` de apólices, propostas e escrituras sintéticas. */
    private const NUMBER_PREFIX = 'QA-';

    /** Domínio reservado por RFC 2606: não entrega, aconteça o que acontecer. */
    private const EMAIL_DOMAIN = '@invalid.example';

    /**
     * Password única de todas as contas de QA.
     *
     * Escrita SEMPRE por hash directo via query builder — ver
     * {@see self::setPassword()}. O modelo `User` bloqueia a substituição de um
     * hash por outro fora das rotas `password.store` / `password.update`
     * (User::boot + App\Casts\PasswordCast), por isso o
     * `$user->password = …` óbvio não faz absolutamente nada e não se queixa.
     */
    private const PASSWORD = 'QaLf2026!seed';

    /** Ambientes onde este seeder pode correr. `production` nunca, obviamente. */
    private const ALLOWED_ENVIRONMENTS = ['local', 'dev', 'development', 'testing', 'staging'];

    /**
     * Hosts que são produção mesmo que o APP_ENV diga outra coisa.
     *
     * O APP_ENV de dev é literalmente `staging`, por isso o allowlist acima não
     * chega para separar dev de prod: se alguém puser `staging` na caixa de
     * produção, a única coisa que ainda distingue as duas é o domínio.
     */
    private const PRODUCTION_HOSTS = ['lfimovida.pt', 'www.lfimovida.pt'];

    /**
     * Uma conta por papel. A ordem importa: um supervisor tem de existir antes
     * de alguém apontar para ele.
     *
     * A estrutura é deliberadamente rasa e pequena — 349 dos 377 consultores
     * reais não têm supervisor nenhum, portanto a hierarquia em produção é
     * esparsa por natureza e copiar o que lá está não daria equipa nenhuma.
     * O que está aqui é o mínimo que exercita o separador Equipa:
     *
     *   DDJ ── DE ── Consultor base
     *    │      ├─── Consultor 1 ── Consultor 3   (nível 2: «Com a equipa» > «Individual»)
     *    │      └─── Consultor 2
     *    └──────────  Consultor 4                  (reporte directo do DDJ)
     *
     * O DE vê 3 reportes directos e 4 pessoas em sub-árvore; o DDJ vê 2 directos
     * e 6 em sub-árvore. Sem o nível 2 as duas contagens seriam iguais e o
     * interruptor «Com a equipa» nem sequer apareceria (team.scope_available).
     */
    private const USERS = [
        ['key' => 'nationalcoordinator',       'name' => 'Coordenador Nacional',      'role' => 'NationalCoordinator',       'supervisor' => null,               'produces' => false],
        ['key' => 'juniordistrictdirector',    'name' => 'Director Distrito Júnior',  'role' => 'JuniorDistrictDirector',    'supervisor' => null,               'produces' => true],
        ['key' => 'teamdirector',              'name' => 'Director de Equipa',        'role' => 'TeamDirector',              'supervisor' => 'juniordistrictdirector', 'produces' => true],
        ['key' => 'consultant',                'name' => 'Consultor Base',            'role' => 'Consultant',                'supervisor' => 'teamdirector',     'produces' => true],
        ['key' => 'administrativecoordinator', 'name' => 'Coordenadora Administrativa','role' => 'AdministrativeCoordinator','supervisor' => null,               'produces' => false],
        ['key' => 'consultor1',                'name' => 'Consultor 1',               'role' => 'Consultant',                'supervisor' => 'teamdirector',     'produces' => true],
        ['key' => 'consultor2',                'name' => 'Consultor 2',               'role' => 'Consultant',                'supervisor' => 'teamdirector',     'produces' => true],
        ['key' => 'consultor3',                'name' => 'Consultor 3',               'role' => 'Consultant',                'supervisor' => 'consultor1',       'produces' => true],
        ['key' => 'consultor4',                'name' => 'Consultor 4',               'role' => 'Consultant',                'supervisor' => 'juniordistrictdirector', 'produces' => true],
    ];

    /** Quem, além dos consultores, também leva processos de crédito. */
    private const CREDIT_PRODUCERS = ['consultant', 'consultor1', 'teamdirector'];

    /** Resolvidos por slug/nome em {@see self::seedProduction()}, nunca por id à mão. */
    private int $insuranceTypeId;
    private int $paymentSplittingId;

    /**
     * Linhas criadas por {@see self::ensureFundingDetails()} nesta corrida.
     *
     * @var array<string, int>
     */
    private array $detailCounts = ['fichas' => 0, 'titulares' => 0, 'rgpd assinados' => 0];

    public function run(): void
    {
        $this->assertSafeEnvironment();

        // Cinto e suspensórios: em dev o MAIL_MAILER é SMTP real.
        Mail::fake();
        Notification::fake();

        $users = $this->seedUsers();
        $counts = $this->seedProduction($users);

        $this->command?->info('Contas de QA: ' . count($users) . ' (password: ' . self::PASSWORD . ')');
        foreach ($counts as $label => $n) {
            $this->command?->info(sprintf('  %-22s %d', $label, $n));
        }
    }

    /**
     * Recusa correr em qualquer sítio que não seja uma máquina de
     * desenvolvimento ou de testes. Três perguntas, não uma:
     * `environment('production')`, o allowlist de APP_ENV, e o host — porque o
     * dev da L&F corre com `APP_ENV=staging` e o APP_ENV sozinho não separa
     * dev de prod.
     */
    private function assertSafeEnvironment(): void
    {
        $env = app()->environment();

        if (app()->environment('production')) {
            throw new RuntimeException('QaAccountsSeeder: recusado — APP_ENV=production.');
        }

        if (! in_array($env, self::ALLOWED_ENVIRONMENTS, true)) {
            throw new RuntimeException(
                "QaAccountsSeeder: recusado — APP_ENV='{$env}' não está em ["
                . implode(', ', self::ALLOWED_ENVIRONMENTS) . '].'
            );
        }

        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        if ($host !== null && in_array(strtolower($host), self::PRODUCTION_HOSTS, true)) {
            throw new RuntimeException("QaAccountsSeeder: recusado — APP_URL aponta para produção ({$host}).");
        }
    }

    /**
     * @return array<string, User> indexado pela `key` de self::USERS
     */
    private function seedUsers(): array
    {
        $users = [];

        foreach (self::USERS as $spec) {
            $email = 'qa+' . $spec['key'] . self::EMAIL_DOMAIN;
            $name = self::NAME_PREFIX . $spec['name'];

            $user = User::firstOrCreate(
                ['email' => $email],
                [
                    'name' => $name,
                    // Hash já feito: para uma linha NOVA o PasswordCast deixa
                    // passar (não há hash original para comparar). Para uma
                    // linha existente não deixa — daí o setPassword() abaixo.
                    'password' => Hash::make(self::PASSWORD),
                    'register_date' => '2025-01-01',
                    'is_interno' => false,
                    'can_access_insurance' => true,
                ]
            );

            // Repõe o nome (e nada mais) caso alguém lhe tenha mexido à mão.
            // Só toca em linhas `qa+…@invalid.example`.
            if ($user->name !== $name) {
                DB::table('users')->where('id', $user->id)->update([
                    'name' => $name,
                    'updated_at' => now(),
                ]);
                $user->refresh();
            }

            $this->setPassword($user);

            $role = Role::where('name', $spec['role'])->first();
            if ($role && ! $user->hasRole($role->name)) {
                $user->assignRole($role);
            }

            $users[$spec['key']] = $user;
        }

        // Segunda passagem: agora que toda a gente existe, ligar a hierarquia.
        foreach (self::USERS as $spec) {
            if ($spec['supervisor'] === null) {
                continue;
            }

            $user = $users[$spec['key']];
            $supervisorId = $users[$spec['supervisor']]->id;

            if ((int) $user->supervisor_id !== (int) $supervisorId) {
                DB::table('users')->where('id', $user->id)->update([
                    'supervisor_id' => $supervisorId,
                    'updated_at' => now(),
                ]);
                $user->refresh();
            }
        }

        return $users;
    }

    /**
     * Escreve a password por hash directo, saltando o modelo por completo.
     *
     * `$user->password = 'x'; $user->save()` não funciona em contas que já têm
     * password: `User::boot()` e `App\Casts\PasswordCast` repõem o hash
     * original a não ser que a rota em curso seja `password.store` ou
     * `password.update`, e não dizem nada a ninguém. Já custou tempo antes
     * (memória `lf-password-change-guard`).
     *
     * Só reescreve quando a password actual não confere, para que duas
     * corridas seguidas deixem a linha byte a byte igual — um hash bcrypt novo
     * tem sal novo e mudaria a linha a cada corrida.
     */
    private function setPassword(User $user): void
    {
        if ($user->password && Hash::check(self::PASSWORD, $user->password)) {
            return;
        }

        DB::table('users')->where('id', $user->id)->update([
            'password' => Hash::make(self::PASSWORD),
            'updated_at' => now(),
        ]);

        $user->refresh();
    }

    /**
     * Produção no MÊS CORRENTE para as contas que vendem.
     *
     * As datas são relativas a `now()`, não literais: um seeder com datas
     * fixas é exactamente o que tornou o `TestDataSeeder2025` inútil (está
     * preso a 2025-11-28, e por isso os cartões dele lêem zero hoje).
     *
     * Cada coluna de data aqui é a que o cartão correspondente filtra — ver
     * DashboardController: `policies.start_date` para «Ativas»,
     * `policies.cancel_date` para «Canceladas», `proposals.created_at` para
     * «Pendentes»/«Recusadas», `fundings.deed_date` para «Efetuadas» e
     * `proposals.escriturado_at` para «Por registar».
     *
     * @param array<string, User> $users
     * @return array<string, int>
     */
    private function seedProduction(array $users): array
    {
        $month = CarbonImmutable::now()->startOfMonth();

        $activeStatusId = PolicyStatus::where('slug', 'active')->value('id');
        $cancelledStatusId = PolicyStatus::where('slug', 'cancelled')->value('id');
        $insuranceSectorId = BusinessSector::where('slug', 'insurances')->value('id');
        $fundingSectorId = BusinessSector::where('slug', 'fundings')->value('id');

        if (! $activeStatusId || ! $insuranceSectorId || ! $fundingSectorId) {
            throw new RuntimeException('QaAccountsSeeder: faltam dados de referência (estados/sectores). Corre os seeders base primeiro.');
        }

        // Resolvidos por slug/nome: um id à mão seria uma bomba-relógio numa
        // base que não é a de dev.
        $this->insuranceTypeId = (int) (InsuranceType::where('slug', 'home-life')->value('id')
            ?? InsuranceType::min('id'));
        $this->paymentSplittingId = (int) (PaymentSplitting::where('name', 'Mensal')->value('id')
            ?? PaymentSplitting::min('id'));

        if (! $this->insuranceTypeId || ! $this->paymentSplittingId) {
            throw new RuntimeException('QaAccountsSeeder: faltam tipos de seguro ou fraccionamentos. Corre os seeders base primeiro.');
        }

        $approvedId = ProposalStatus::where('slug', 'insurance-approved')->value('id');
        $refusedId = ProposalStatus::where('slug', 'insurance-refused')->value('id');
        $pendingValidationId = ProposalStatus::where('slug', 'insurance-pending-validation')->value('id');
        $pendingElementsId = ProposalStatus::where('slug', 'insurance-pending-elements')->value('id');

        $counts = [
            'apólices' => 0,
            'propostas seguros' => 0,
            'processos crédito' => 0,
            'escrituras' => 0,
        ];
        $this->detailCounts = ['fichas' => 0, 'titulares' => 0, 'rgpd assinados' => 0];

        foreach (self::USERS as $spec) {
            if (! $spec['produces']) {
                continue;
            }

            $user = $users[$spec['key']];

            // ── Apólices ───────────────────────────────────────────────────
            // Duas activas no mês (cartão «Ativas», gráfico e barra de API) e
            // uma cancelada no mês mas iniciada há meses (cartão «Canceladas»,
            // que filtra por cancel_date, não por start_date).
            $counts['apólices'] += $this->upsertPolicy($user, 1, [
                'start_date' => $month->addDays(3)->toDateString(),
                'cancel_date' => null,
                'policy_status_id' => $activeStatusId,
                'base_api' => 480.00,
                'complementary_api' => 60.00,
            ]);

            $counts['apólices'] += $this->upsertPolicy($user, 2, [
                'start_date' => $month->addDays(10)->toDateString(),
                'cancel_date' => null,
                'policy_status_id' => $activeStatusId,
                'base_api' => 320.50,
                'complementary_api' => 0.00,
            ]);

            $counts['apólices'] += $this->upsertPolicy($user, 3, [
                'start_date' => $month->subMonths(4)->addDays(5)->toDateString(),
                'cancel_date' => $month->addDays(14)->toDateString(),
                'policy_status_id' => $cancelledStatusId ?: $activeStatusId,
                'base_api' => 210.00,
                'complementary_api' => 0.00,
            ]);

            // ── Propostas de seguros ───────────────────────────────────────
            // Duas pendentes em estados DIFERENTES: «Pendente» não é um estado
            // mas seis (ProposalStatus::insurancePendingIds()), e um cartão que
            // some vários estados só se distingue de um que some um quando há
            // mais do que um na base.
            //
            // A recusada e a aprovada existem para que o «Mais >>» do cartão
            // «Pendentes» tenha alguma coisa a MAIS para mostrar: em
            // Team.jsx:489 o link vai sem `status_id`, por isso a lista traz
            // todas as propostas do período. Com 2 pendentes em 4 propostas o
            // desacordo entre o cartão e a lista lê-se; com uma linha só,
            // lia-se «cartão 0, lista 1» e podia ser qualquer coisa.
            $insuranceRows = [
                [1, $pendingValidationId, 'Pendente de Validação'],
                [2, $pendingElementsId, 'Pendente de Elementos'],
                [3, $refusedId, 'Recusada'],
                [4, $approvedId, 'Aprovada'],
            ];

            foreach ($insuranceRows as [$n, $statusId, $label]) {
                if (! $statusId) {
                    continue;
                }

                $counts['propostas seguros'] += $this->upsertInsuranceProposal(
                    $user,
                    $n,
                    $insuranceSectorId,
                    $statusId,
                    $month->addDays($n * 2),
                    $label
                );
            }

            // ── Processos de crédito ───────────────────────────────────────
            if (in_array($spec['key'], self::CREDIT_PRODUCERS, true)) {
                // «Escrituras Agendadas»
                $counts['processos crédito'] += $this->upsertCreditProposal($user, 1, $fundingSectorId, [
                    'stage' => 'Escrituras Agendada',
                    'created_at' => $month->addDays(2),
                ]);

                // «Escriturado» COM escritura registada → conta em «Efetuadas».
                $deeded = $this->creditProposal($user, 2, $fundingSectorId, [
                    'stage' => 'Escriturado',
                    'created_at' => $month->addDays(4),
                    'escriturado_at' => $month->addDays(8),
                ]);
                $counts['processos crédito'] += $deeded[1];
                $counts['escrituras'] += $this->upsertFunding($user, 1, $deeded[0], $month->addDays(8));

                // «Escriturado» SEM escritura registada → conta em
                // «Por registar», que é precisamente a ausência de uma linha
                // em `fundings` (deededAwaitingRegistration()).
                $counts['processos crédito'] += $this->upsertCreditProposal($user, 3, $fundingSectorId, [
                    'stage' => 'Escriturado',
                    'created_at' => $month->addDays(5),
                    'escriturado_at' => $month->addDays(9),
                ]);

                // Em curso → conta em «Pendentes» do crédito.
                $counts['processos crédito'] += $this->upsertCreditProposal($user, 4, $fundingSectorId, [
                    'stage' => 'Novo',
                    'created_at' => $month->addDays(6),
                ]);
            }
        }

        return $counts + $this->detailCounts;
    }

    /**
     * @param array<string, mixed> $attributes
     * @return int 1 se criou, 0 se já lá estava
     */
    private function upsertPolicy(User $user, int $n, array $attributes): int
    {
        $number = self::NUMBER_PREFIX . 'AP-' . $user->id . '-' . $n;

        if (Policy::where('number', $number)->exists()) {
            return 0;
        }

        Policy::create(array_merge([
            'number' => $number,
            'taxpayer_number' => $this->fakeTaxpayerNumber($user->id, $n),
            'holder_name' => self::NAME_PREFIX . 'Tomador ' . $user->id . '-' . $n,
            'insurance_type_id' => $this->insuranceTypeId,
            'payment_splitting_id' => $this->paymentSplittingId,
            'user_id' => $user->id,
        ], $attributes));

        return 1;
    }

    private function upsertInsuranceProposal(
        User $user,
        int $n,
        int $sectorId,
        int $statusId,
        CarbonImmutable $createdAt,
        string $label
    ): int {
        $number = self::NUMBER_PREFIX . 'S-' . $user->id . '-' . $n;

        if (Proposal::where('number', $number)->exists()) {
            return 0;
        }

        // `number` numa proposta de seguro é uma marca, não um dado de negócio:
        // nenhuma das 95 propostas de seguro reais tem número. É de propósito —
        // é o que torna a linha identificável e é a chave de idempotência.
        $proposal = Proposal::create([
            'number' => $number,
            'business_sector_id' => $sectorId,
            'proposal_status_id' => $statusId,
            'creator_id' => $user->id,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        // A lista de propostas faz eager-load de insuranceProposal.policyHolder.
        // Sem estas duas linhas a proposta conta na mesma, mas a linha da lista
        // aparece sem nome — e o «Mais >>» do cartão deixa de ser conferível.
        $insuranceProposal = InsuranceProposal::create([
            'proposal_id' => $proposal->id,
            'insurance_type_id' => $this->insuranceTypeId,
            'payment_splitting_id' => $this->paymentSplittingId,
            'iban' => 'PT50000000000000000000000',
            'policyholder_first_insured' => true,
            'start_date' => $createdAt->toDateString(),
            'notes' => 'Linha sintética criada por QaAccountsSeeder (LF-100274) — ' . $label,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        // forceCreate e não create: Policyholder tem `$fillable` com três
        // colunas só, por isso um create() normal deixaria cair o nome, o
        // email e o resto em silêncio e rebentaria no NOT NULL do `name`.
        Policyholder::forceCreate([
            'name' => self::NAME_PREFIX . 'Tomador ' . $user->id . '-' . $n,
            'taxpayer_number' => $this->fakeTaxpayerNumber($user->id, $n + 50),
            'email' => 'qa+tomador' . $user->id . '-' . $n . self::EMAIL_DOMAIN,
            'phone_number' => '900000000',
            'address' => 'Rua de Testes ' . $n,
            'zip_code' => '1000-000',
            'insurance_proposal_id' => $insuranceProposal->id,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);

        return 1;
    }

    /**
     * @param array<string, mixed> $attributes
     * @return array{0: Proposal, 1: int}
     */
    private function creditProposal(User $user, int $n, int $sectorId, array $attributes): array
    {
        $number = self::NUMBER_PREFIX . 'C-' . $user->id . '-' . $n;

        $existing = Proposal::where('number', $number)->first();
        if ($existing) {
            // Também para os que já existem: os 12 processos QA-C-* criados
            // antes da LF-100332 nasceram sem ficha, e é a segunda corrida
            // deste seeder que lha dá.
            $this->ensureFundingDetails($user, $n, $existing);

            return [$existing, 0];
        }

        // O `number` é dado à mão de propósito. Proposal::booted() gera um
        // número da sequência GLOBAL e contínua sempre que um processo de
        // crédito nasce sem ele — deixar gerar gastaria números reais
        // (5001, 5002, …) em linhas de teste. O prefixo «QA-» também não
        // interfere com o cálculo do próximo número: o CAST … AS UNSIGNED de
        // generateNumber() lê-o como 0.
        $proposal = Proposal::create(array_merge([
            'number' => $number,
            'business_sector_id' => $sectorId,
            'proposal_status_id' => ProposalStatus::where('slug', 'funding-pending-validation')->value('id'),
            'creator_id' => $user->id,
            'assigned_id' => $user->id,
            'process_notes' => 'Processo sintético criado por QaAccountsSeeder (LF-100274).',
        ], $attributes, [
            'updated_at' => $attributes['created_at'] ?? now(),
        ]));

        $this->ensureFundingDetails($user, $n, $proposal);

        return [$proposal, 1];
    }

    /**
     * Ficha de financiamento + 1.º titular sintético + (depois do RGPD) o
     * consentimento assinado — LF-100332.
     *
     * Sem a ficha, o detalhe de cada processo QA abria com a faixa laranja
     * «Processo sem ficha de financiamento» (LF-100125): ruído num processo que
     * existe precisamente para ser olhado. Um processo criado pela plataforma
     * nasce sempre com as duas coisas (FundingProposalEmissionController).
     *
     * Coerência com a etapa:
     * - numa etapa da fase de RGPD (Proposal::RGPD_PENDING_STAGES — aqui só
     *   «Novo») NÃO se cria consentimento. Um consentimento pendente com
     *   `sent_at` entraria nos lembretes diários e na recusa automática aos 7
     *   dias (SendCreditProcessReminders, CheckExpiredRgpdConsents), que
     *   escrevem no processo e disparam emails. O detalhe mostra então «Sem
     *   pedido de RGPD», que é o estado verdadeiro de um «Novo» por enviar;
     * - depois dela («Escrituras Agendada», «Escriturado») o titular tem de ter
     *   RGPD assinado — a gate de RGPD não deixa passar sem ele. Um
     *   consentimento assinado não é lido por nenhum dos crons.
     *
     * Idempotente: a ficha é chave por `proposal_id`, o titular por
     * (ficha, 1.º titular) e o consentimento por (processo, titular).
     */
    private function ensureFundingDetails(User $user, int $n, Proposal $proposal): void
    {
        $createdAt = $proposal->created_at ?? now();

        $details = FundingProposal::where('proposal_id', $proposal->id)->first();
        if (! $details) {
            // Valores coerentes com a escritura de 125 000 € de upsertFunding():
            // capital do empréstimo = capital pedido − entrada.
            $details = FundingProposal::create([
                'proposal_id' => $proposal->id,
                'requested_capital' => 160000,
                'down_payment' => 35000,
                'loan_capital' => 125000,
                'acquisition_value' => 160000,
                'acquisition_value_submitted' => 160000,
                // Um dos valores de FINANCING_TYPES / Rule::in de
                // updateFundingDetails: o cartão da ficha reenvia o tipo guardado
                // em cada gravação, e um valor fora da lista tornava a ficha
                // inteira impossível de gravar. É também a chave do conjunto de
                // documentos pedidos (FundingRequiredDocument::forType).
                'financing_type' => 'Nova Aquisição',
                'notes' => 'Ficha sintética criada por QaAccountsSeeder (LF-100332).',
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
            $this->detailCounts['fichas']++;
        }

        $holder = AccountHolder::where('funding_proposal_id', $details->id)
            ->where('first_holder', true)
            ->first();
        if (! $holder) {
            // forceFill: AccountHolder não declara `$fillable` nem `$guarded`.
            $holder = new AccountHolder();
            $holder->forceFill([
                'funding_proposal_id' => $details->id,
                'name' => self::NAME_PREFIX . 'Titular ' . $user->id . '-' . $n,
                'email' => 'qa+titular' . $user->id . '-' . $n . self::EMAIL_DOMAIN,
                'phone_number' => '900000000',
                'nif' => $this->fakeTaxpayerNumber($user->id, $n + 70),
                'birth_date' => '1985-06-15',
                'first_holder' => true,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ])->save();
            $this->detailCounts['titulares']++;
        }

        if (in_array($proposal->stage, Proposal::RGPD_PENDING_STAGES, true)) {
            return;
        }

        $hasConsent = ProposalRgpdConsent::where('proposal_id', $proposal->id)
            ->where('account_holder_id', $holder->id)
            ->exists();
        if (! $hasConsent) {
            ProposalRgpdConsent::create([
                'proposal_id' => $proposal->id,
                'account_holder_id' => $holder->id,
                'consultant_id' => $proposal->creator_id,
                'client_email' => $holder->email,
                'client_name' => $holder->name,
                'client_nif' => $holder->nif,
                'client_phone' => $holder->phone_number,
                'sent_at' => $createdAt,
                'signed_at' => $createdAt->copy()->addHour(),
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
            $this->detailCounts['rgpd assinados']++;
        }
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function upsertCreditProposal(User $user, int $n, int $sectorId, array $attributes): int
    {
        return $this->creditProposal($user, $n, $sectorId, $attributes)[1];
    }

    private function upsertFunding(User $user, int $n, Proposal $proposal, CarbonImmutable $deedDate): int
    {
        $number = self::NUMBER_PREFIX . 'F-' . $user->id . '-' . $n;

        if (Funding::where('number', $number)->exists()) {
            return 0;
        }

        Funding::create([
            'number' => $number,
            'deed_date' => $deedDate->toDateString(),
            'deed_amount' => 125000.00,
            'commission_month' => $deedDate->month,
            'commission_year' => $deedDate->year,
            'user_id' => $user->id,
            'proposal_id' => $proposal->id,
        ]);

        return 1;
    }

    /**
     * NIF sintético na gama 99xxxxxxx, que o algoritmo de validação português
     * nunca atribui a pessoas singulares nem a empresas — não pode colidir com
     * um contribuinte real que esteja no dump.
     */
    private function fakeTaxpayerNumber(int $userId, int $n): string
    {
        return '99' . str_pad((string) ($userId * 100 + $n), 7, '0', STR_PAD_LEFT);
    }
}

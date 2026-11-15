<?php

namespace Database\Seeders;

use App\Models\AcademyCandidate;
use App\Models\AcademyClass;
use App\Models\AcademyClassEnrollment;
use App\Models\AcademyTrainee;
use App\Models\AccountHolder;
use App\Models\Document;
use App\Models\BusinessSector;
use App\Models\Funding;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\InsuranceProposal;
use App\Models\InsuranceType;
use App\Models\Lead;
use App\Models\PaymentSplitting;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\Policyholder;
use App\Models\ProposalBankManager;
use App\Models\ScheduledBankSend;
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
use Illuminate\Support\Facades\Storage;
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
 * ## Dados de validação (LF-100611)
 *
 * Além da produção do mês, a validação em dev precisava de quatro coisas que o
 * dump não tem de forma fiável (ver {@see self::seedValidationFixtures()}):
 * uma turma com um formando de teste, uma lead cujo processo está em
 * «Recusado RGPD», um documento sem ficheiro e um processo de crédito com
 * documentos pendentes (para «Aprovar Seleção» com seleção mista). Pertencem
 * ao `Consultor 2`, que não leva processos de crédito da produção do mês, e
 * nascem com datas fora do mês corrente: não mexem nos cartões das dashboards.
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

    /** LF-100662: internal note on the bank-communication test processes. */
    private const BANK_EMAIL_WARNING = 'Processo de teste: não limpar nem repor («definido neste processo ✕») o email do banco. O contacto e os CC deste processo são de teste; ao repor, o processo passa a usar o contacto real do banco.';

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
        // LF-100611: o formando da turma de teste. Não vende; o registo da Academia vem em seedTrainee().
        ['key' => 'formando',                  'name' => 'Formando',                  'role' => 'Trainee',                   'supervisor' => null,               'produces' => false],
    ];

    /** Quem, além dos consultores, também leva processos de crédito. */
    private const CREDIT_PRODUCERS = ['consultant', 'consultor1', 'teamdirector'];

    /**
     * LF-100611 — the four documents of the QA-CD process: [n, review_status,
     * has a file]. Shared by ensureDocuments() and resetDocsScenario().
     */
    private const DOCUMENT_SPECS = [
        [1, 'pending', true],
        [2, 'pending', true],
        [3, 'approved', true],
        [4, 'pending', false],
    ];

    private const DOCUMENT_CONTENTS = 'Ficheiro sintético criado por QaAccountsSeeder (LF-100611).';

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
        $counts = $this->seedProduction($users) + $this->seedValidationFixtures($users) + $this->detailCounts;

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

        // detailCounts is added in run(), after seedValidationFixtures(): the
        // QA-CR/QA-CD processes create holders and consents too (LF-100611).
        return $counts;
    }

    /**
     * LF-100611 — o que a validação em dev precisa e o dump não garante.
     *
     * Tudo pertence ao `Consultor 2` (sem processos de crédito na produção do
     * mês) e, nos processos, a datas de há dois meses: nenhum cartão de
     * dashboard muda. Nada aqui envia email, WhatsApp nem aviso ao banco —
     * ver os cuidados em cada passo.
     *
     * Dates: the two processes AND the lead carry the date of two months ago,
     * so no "this month" card counts them. Only the Academy rows (trainee,
     * class, enrolment) are dated today — the Academy dashboard showing one
     * more class and trainee was accepted on the card.
     *
     * The documents process is reset on every run (resetDocsScenario): a
     * validator who approves or returns its documents on dev uses the
     * scenario up, and the next run puts it back.
     *
     * @param array<string, User> $users
     * @return array<string, int>
     */
    private function seedValidationFixtures(array $users): array
    {
        $fundingSectorId = BusinessSector::where('slug', 'fundings')->value('id');
        if (! $fundingSectorId) {
            throw new RuntimeException('QaAccountsSeeder: falta o sector de financiamentos. Corre os seeders base primeiro.');
        }

        $owner = $users['consultor2'];
        $old = CarbonImmutable::now()->startOfMonth()->subMonths(2)->addDays(5);

        $counts = $this->seedTrainee($users['formando']);

        // Lead cujo processo está em «Recusado RGPD». O estado vive no
        // PROCESSO (proposals.stage), não na lead: a lead aponta para ele por
        // leads.proposal_id (Lead::anyProcessRgpdLocked). Sem consentimento
        // (ensureFundingDetails), para não entrar nos lembretes nem na recusa
        // automática.
        [$refused, $createdRefused] = $this->creditProposal($owner, 1, $fundingSectorId, [
            'stage' => 'Recusado RGPD',
            // O estado que uma recusa real escreve (CheckExpiredRgpdConsents).
            'proposal_status_id' => ProposalStatus::where('slug', 'funding-rgpd-rejected')->value('id')
                ?? ProposalStatus::where('slug', 'funding-pending-validation')->value('id'),
            'created_at' => $old,
        ], 'CR');
        $counts['processos recusado rgpd'] = $createdRefused;
        // Anchored on the process's own created_at, not on $old: $old moves
        // every month, and the lead must not be rewritten on each run.
        $counts['leads recusado rgpd'] = $this->ensureRefusedLead(
            $owner,
            $refused,
            CarbonImmutable::parse($refused->created_at)
        );

        // Processo em validação documental, com documentos de todos os feitios.
        [$docs, $createdDocs] = $this->creditProposal($owner, 1, $fundingSectorId, [
            'stage' => 'Documentos em validação',
            'created_at' => $old,
            // Sem docs_request_sent_at / docs_request_token de propósito: são
            // o que os crons de lembrete (SendCreditProcessReminders) e de
            // expiração da janela (CheckExpiredDocsRequests) exigem.
            'docs_submitted_at' => $old->addDays(1),
        ], 'CD');
        $counts['processos documentos'] = $createdDocs;
        // Same anchor as the lead: the process's own date, stable across runs.
        $submittedAt = CarbonImmutable::parse($docs->created_at)->addDays(1);
        $counts['documentos'] = $this->ensureDocuments($docs, $submittedAt);
        $counts['documentos repostos'] = $this->resetDocsScenario($docs, $submittedAt);

        // LF-100662: processo com envio agendado aos bancos e emails em CC.
        $counts += $this->seedScheduledBankSend($owner, $fundingSectorId);

        return $counts;
    }

    /**
     * LF-100662 — dois processos de teste para a comunicação com os bancos:
     *
     *  1. «TESTE – envio agendado e CC» (QA-CS-…): etapa «Documentos Aprovados»,
     *     um envio aos bancos agendado (scheduled_bank_sends, pendente, daqui a
     *     30 dias, num dia útil, às 10:00 de Lisboa — longe, para o testador o ver no
     *     painel) e dois emails em CC (proposal_bank_managers.cc_emails, LF-1100).
     *  2. «TESTE – lembretes aos bancos» (QA-CT-…): etapa «Simulação banco», já
     *     com um primeiro envio COM documentos (linha documents_sent_to_bank com
     *     has_documents, banks_first_sent_at) e os lembretes automáticos ligados
     *     com frequência — o estado LF-1098 do cartão de comunicação com bancos.
     *
     * Banco: um banco REAL do cadastro (o primeiro, por nome; o segundo para o
     * processo 2) — a grelha só lista bancos de bank_contacts. Mas o contacto
     * que conta é o do PROCESSO (proposal_bank_managers, ganha ao cadastro em
     * BankContactLayers), com email e CC @invalid.example. O cadastro nunca é
     * escrito. Sem bancos no cadastro não se semeia nada (nunca se inventa um).
     *
     * Email: nunca para um endereço real. O envio agendado, o lembrete e os CC
     * resolvem todos para @invalid.example. Em DEV, MAIL_OVERRIDE_RECIPIENT
     * redirige o SMTP para testes.site, com o cabeçalho CC. Quando a hora chega,
     * `banks:send-scheduled` envia uma mensagem de texto sem documentos e
     * `banks:send-daily-reminders` o lembrete (cópias internas só se as Definições
     * de Email as pedirem).
     *
     * Idempotente e respeitador de edições: os campos do gestor e do CC só se
     * escrevem quando a linha é nova; um envio pendente não se toca, e só se
     * repõe (daqui a 30 dias) se já saiu, falhou ou a hora passou. O
     * processo 2 só ganha o histórico/lembretes quando é criado.
     *
     * @return array<string, int>
     */
    /**
     * Só os testes querem a guarda do email mesmo no ambiente `testing`
     * (noutros, a guarda aplica-se sempre).
     */
    public bool $enforceMailGuard = false;

    /**
     * LF-100662: podem os envios/lembretes destes processos ficar armados sem
     * risco de chegar a um banco real? Um testador que limpe ou «reponha» o
     * email do banco no processo puxa o endereço REAL do cadastro (dump de
     * produção). Só é seguro se MAIL_OVERRIDE_RECIPIENT (config
     * `mail.override.recipient`, o que AppServiceProvider lê) redirige tudo, ou
     * se o mailer por omissão não entrega (log/array).
     */
    private function mailIsSafe(): bool
    {
        if (app()->environment('testing') && ! $this->enforceMailGuard) {
            return true;
        }

        return ! empty(config('mail.override.recipient'))
            || in_array(config('mail.default'), ['log', 'array'], true);
    }

    private function seedScheduledBankSend(User $owner, int $fundingSectorId): array
    {
        $banks = \App\Models\BankContact::orderBy('bank_name')->orderBy('id')->limit(2)->get();
        if ($banks->isEmpty()) {
            $this->command?->warn('Sem bancos no cadastro: processos de envio agendado/lembretes não semeados.');

            return [];
        }
        $bank1 = $banks->first();
        $bank2 = $banks->get(1) ?? $bank1;
        $recipient = 'qa+banco-teste' . self::EMAIL_DOMAIN;
        $cc = ['qa+cc1' . self::EMAIL_DOMAIN, 'qa+cc2' . self::EMAIL_DOMAIN];
        $old = CarbonImmutable::now()->startOfMonth()->subMonths(2)->addDays(7);
        $safe = $this->mailIsSafe();
        if (! $safe) {
            $this->command?->warn('Sem MAIL_OVERRIDE_RECIPIENT (nem mailer log/array): processos de envio agendado/lembretes semeados SEM envio pendente e SEM lembretes armados.');
        }

        // ── 1. Envio agendado + CC ─────────────────────────────────────────
        [$process, $created] = $this->creditProposal($owner, 1, $fundingSectorId, [
            'stage' => 'Documentos Aprovados',
            'created_at' => $old,
            'process_notes' => 'TESTE – envio agendado e CC. Processo sintético criado por QaAccountsSeeder (LF-100662). Não limpar nem repor o email do banco neste processo de teste.',
        ], 'CS');

        $ccCreated = $this->ensureProcessBankManager($process, $bank1, $recipient, $cc);
        $this->ensureTestWarningNote($process, $owner);

        $when =CarbonImmutable::now('Europe/Lisbon')->addDays(30)->setTime(10, 0);
        while ($when->isWeekend()) {
            $when = $when->addDay();
        }

        $send = ScheduledBankSend::where('proposal_id', $process->id)->orderBy('id')->first();
        $sendCreated = $send === null;
        $send ??= new ScheduledBankSend(['proposal_id' => $process->id]);
        if ($safe && ($sendCreated || $send->status !== 'pending' || $send->scheduled_at->isPast())) {
            $send->fill([
                'note' => 'TESTE – envio agendado e CC (LF-100662). Mensagem sintética, sem documentos.',
                'subject' => 'TESTE – envio agendado e CC',
                'recipients' => [[
                    'bank_name' => $bank1->bank_name,
                    'email' => $recipient,
                    'bank_contact_id' => $bank1->id,
                ]],
                'document_ids' => [],
                'attachments' => null,
                'scheduled_at' => $when,
                'status' => 'pending',
                'sent_at' => null,
                'error' => null,
                'created_by' => $owner->id,
            ])->save();
        }

        // ── 2. Depois do primeiro envio: lembretes ligados (LF-1098) ───────
        [$reminders, $remindersCreated] = $this->creditProposal($owner, 1, $fundingSectorId, [
            'stage' => 'Simulação banco',
            'created_at' => $old,
            'process_notes' => 'TESTE – lembretes aos bancos. Processo sintético criado por QaAccountsSeeder (LF-100662). Não limpar nem repor o email do banco neste processo de teste.',
        ], 'CT');

        $this->ensureProcessBankManager($reminders, $bank2, $recipient, $cc);
        $this->ensureTestWarningNote($reminders, $owner);

        if ($remindersCreated) {
            // O que um primeiro envio real escreve (dispatchBankDocuments):
            // a linha do histórico com has_documents e a âncora do processo.
            // Enviado há 3 dias: a regra «a partir do dia seguinte» já está cumprida.
            $firstSent = CarbonImmutable::now('Europe/Lisbon')->subDays(3)->setTime(9, 0);
            \App\Models\ProposalEmailLog::create([
                'proposal_id' => $reminders->id,
                'email_type_key' => 'documents_sent_to_bank',
                'recipient_email' => $recipient,
                'recipient_name' => $bank2->bank_name,
                'bank_contact_id' => $bank2->id,
                'subject' => \App\Services\BankEmailCorrelation::subject($reminders, 'Documentação do processo'),
                'context' => [
                    'bank_name' => $bank2->bank_name,
                    'cc' => $cc,
                    'body_preview' => 'Mensagem sintética do QaAccountsSeeder (LF-100662).',
                    'has_documents' => true,
                    'document_labels' => [[
                        'category' => self::NAME_PREFIX . 'Documento de teste',
                        'type' => self::NAME_PREFIX . 'Documento de teste',
                        'holder' => null,
                        'name' => 'qa-documento-de-teste.pdf',
                    ]],
                    'document_categories' => [self::NAME_PREFIX . 'Documento de teste'],
                    'attachment_names' => [],
                ],
                'sent_at' => $firstSent,
                'created_at' => $firstSent,
                'updated_at' => $firstSent,
            ]);
            // Armar a cadência carimba o último dia com HOJE (setBanksReminder):
            // o primeiro lembrete sai a partir de amanhã, de 2 em 2 dias úteis.
            $reminders->forceFill([
                'banks_first_sent_at' => $firstSent,
                'banks_auto_reminders_enabled' => $safe,
                'banks_daily_reminder_time' => $safe ? '09:00' : null,
                'banks_reminder_interval_business_days' => 2,
                'banks_daily_reminder_last_sent_on' => \App\Http\Controllers\ProcessManagementController::lisbonToday(),
            ])->save();
        }

        return [
            'processos envio agendado' => $created,
            'envios agendados' => $sendCreated ? 1 : 0,
            'cc por banco' => $ccCreated ? 1 : 0,
            'processos lembretes' => $remindersCreated,
        ];
    }

    /**
     * A linha do processo para o banco (a camada que ganha ao cadastro). Só se
     * escreve quando é nova: o que um testador editar na grelha sobrevive.
     *
     * @param list<string> $cc
     */
    private function ensureProcessBankManager(Proposal $process, \App\Models\BankContact $bank, string $email, array $cc): bool
    {
        $manager = ProposalBankManager::firstOrNew(['proposal_id' => $process->id, 'bank_name' => $bank->bank_name]);
        // A blank email on an existing row is what «definido neste processo ✕»
        // (reset) leaves behind: the process then resolves the bank's REAL
        // registry contact (production dump). Restore the synthetic contact in
        // that case; any address the tester typed is kept as before.
        if ($manager->exists && trim((string) $manager->email) !== '') {
            return false;
        }
        $manager->gestor_nome = self::NAME_PREFIX . 'Gestor Teste';
        $manager->email = $email;
        if (! $manager->exists || empty($manager->cc_emails)) {
            $manager->cc_emails = $cc;
        }
        $manager->save();

        return true;
    }

    /**
     * The warning testers must see: an internal note in «Notas e histórico».
     * `proposals.process_notes` (the legacy column) is shown on no screen.
     * Idempotent by text, so a re-seed never duplicates it.
     */
    private function ensureTestWarningNote(Proposal $process, User $owner): void
    {
        \App\Models\ProcessNote::firstOrCreate(
            ['proposal_id' => $process->id, 'note' => self::BANK_EMAIL_WARNING],
            ['user_id' => $owner->id, 'assigned_to' => null]
        );
    }

    /**
     * Turma de teste + formando: utilizador (papel Trainee, vindo de
     * seedUsers) + candidato + registo de formando + turma + inscrição — o
     * mínimo para o formando abrir «A Minha Formação»
     * (AcademyTraineeModulesController::show lê o AcademyTrainee do utilizador
     * e o cargo do candidato para escolher o currículo).
     *
     * A turma já não tem módulo (academy_classes.module_id foi removido): o
     * currículo do formando vem dos módulos activos do dump, pelo cargo do
     * candidato («Consultor»). O seeder não cria módulos — um módulo QA activo
     * apareceria no currículo de formandos reais.
     *
     * @return array<string, int>
     */
    private function seedTrainee(User $user): array
    {
        $created = ['candidatos' => 0, 'formandos' => 0, 'turmas' => 0, 'inscrições' => 0];

        $candidate = AcademyCandidate::where('email', $user->email)->first();
        if (! $candidate) {
            $candidate = AcademyCandidate::create([
                'nome_completo' => $user->name,
                'email' => $user->email,
                'contacto' => '900000000',
                'cargo_pretendido' => 'Consultor',
                'status' => 'in_training',
            ]);
            $created['candidatos']++;
        }

        $trainee = AcademyTrainee::where('user_id', $user->id)->first();
        if (! $trainee) {
            $trainee = AcademyTrainee::create([
                'candidate_id' => $candidate->id,
                'user_id' => $user->id,
                'registration_date' => now()->toDateString(),
                'training_start_date' => now()->toDateString(),
                'status' => 'in_training',
            ]);
            $created['formandos']++;
        }

        $className = self::NAME_PREFIX . 'Turma de Formação';
        $class = AcademyClass::where('nome', $className)->first();
        if (! $class) {
            $class = AcademyClass::create([
                'nome' => $className,
                'tipo' => 'consultor',
                'formador_id' => null,
                'start_date' => now()->toDateString(),
                'end_date' => now()->addMonths(2)->toDateString(),
                'status' => 'in_progress',
            ]);
            $created['turmas']++;
        }

        if (! AcademyClassEnrollment::where('class_id', $class->id)->where('trainee_id', $trainee->id)->exists()) {
            AcademyClassEnrollment::create([
                'class_id' => $class->id,
                'trainee_id' => $trainee->id,
                'enrollment_date' => now()->toDateString(),
                'status' => 'enrolled',
            ]);
            $created['inscrições']++;
        }

        return $created;
    }

    /** @return int 1 se criou a lead, 0 se já lá estava */
    private function ensureRefusedLead(User $owner, Proposal $process, CarbonImmutable $at): int
    {
        // Chave: o email. Sem telefone de propósito — o hook de criação da
        // lead liga-a a uma pessoa (LeadPerson) por email OU telefone, e um
        // telefone sintético podia casar com uma pessoa real do dump e
        // escrever-lhe contactos.
        $email = 'qa+lead-recusado-rgpd' . self::EMAIL_DOMAIN;

        $existing = Lead::where('email', $email)->first();
        if ($existing) {
            // A lead created before this fix was dated the day the seeder ran
            // and counted in the Leads report's "Este mês". Move it back once;
            // a lead already outside the current month is left untouched.
            if ($existing->created_at && $existing->created_at->gte(now()->startOfMonth())) {
                DB::table('leads')->where('id', $existing->id)->update([
                    'created_at' => $at,
                    'updated_at' => $at,
                ]);
            }

            return 0;
        }

        $lead = new Lead();
        // forceFill: created_at is not in Lead::$fillable. The lead takes the
        // process's date (two months ago) so no "this month" counter sees it.
        $lead->forceFill([
            'created_at' => $at,
            'updated_at' => $at,
        ])->fill([
            'source' => 'pessoal',
            'name' => self::NAME_PREFIX . 'Lead Recusado RGPD',
            'email' => $email,
            'interest' => 'financiamento',
            'status' => 'novo',
            'pool_state' => 'none',
            'owner_id' => $owner->id,
            'assigned_consultant_id' => $owner->id,
            'created_by_id' => $owner->id,
            'proposal_id' => $process->id,
            'notes' => 'Lead sintética criada por QaAccountsSeeder (LF-100611).',
        ]);
        $lead->save();

        return 1;
    }

    /**
     * Documentos do processo «Documentos em validação»:
     *  1. por validar, com ficheiro;
     *  2. por validar, com ficheiro;
     *  3. já aprovado, com ficheiro — a seleção mista de «Aprovar Seleção»
     *     (o botão passa a «Aprovar N» e só apanha os por validar);
     *  4. por validar SEM FICHEIRO: a linha existe e tem `path`, mas o ficheiro
     *     não está em nenhum disco (DocumentStorageService::diskFor devolve
     *     null), pelo que descarregá-lo dá 404 «não está disponível».
     *
     * Os ficheiros são pequenos .txt escritos no disco privado, só se ainda
     * não existirem. Chave de idempotência: (processo, nome do documento).
     * Cada documento ocupa um pedido (slot) da lista do tipo de financiamento
     * da ficha; sem pedidos configurados (base vazia) não semeia documentos.
     *
     * Não enviam nada: o email ao cliente só sai em finalizeDocsValidation e
     * nenhuma destas linhas passa por lá.
     */
    private function ensureDocuments(Proposal $process, CarbonImmutable $at): int
    {
        $slots = FundingRequiredDocument::forType('Nova Aquisição')
            ->where(fn ($q) => $q->whereNull('kind')->orWhereNotIn('kind', [
                FundingRequiredDocument::KIND_CC,
                FundingRequiredDocument::KIND_PROPERTY,
                FundingRequiredDocument::KIND_EXTRA,
            ]))
            ->get();

        if ($slots->isEmpty()) {
            $this->command?->warn('QaAccountsSeeder: sem pedidos de documentos para «Nova Aquisição»; documentos QA não criados.');

            return 0;
        }

        $details = FundingProposal::where('proposal_id', $process->id)->first();
        $holderId = $details
            ? AccountHolder::where('funding_proposal_id', $details->id)->where('first_holder', true)->value('id')
            : null;

        $created = 0;
        foreach (self::DOCUMENT_SPECS as [$n, $review, $hasFile]) {
            $name = $this->documentName($n, $hasFile);

            if (Document::where('proposal_id', $process->id)->where('name', $name)->exists()) {
                continue;
            }

            $path = $this->documentPath($process, $n);
            if ($hasFile) {
                $this->ensureDocumentFile($path);
            }

            Document::create([
                'name' => $name,
                'path' => $path,
                'size' => $hasFile ? strlen(self::DOCUMENT_CONTENTS) : 0,
                'url' => null,
                'proposal_id' => $process->id,
                'account_holder_id' => $holderId,
                'funding_required_document_id' => $slots[($n - 1) % $slots->count()]->id,
                // Enviado pelo cliente (created_by nulo): entra no ciclo de
                // validação; um ficheiro da staff conta como aprovado à partida.
                'created_by' => null,
                'submitted_at' => $at,
                'review_status' => $review,
                'reviewed_at' => $review === 'approved' ? $at : null,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
            $created++;
        }

        return $created;
    }

    /**
     * Puts the documents scenario back after a validator used it on dev.
     *
     * Approving the selection, finalising the validation or returning the
     * documents to the client (FundingDocumentRequestService::applyApproval /
     * reject) moves the QA-CD process forward and stamps its documents; an
     * insert-only seeder would then leave the "Aprovar Seleção" mixed
     * selection gone until the next dump refresh. This restores:
     *  - the process: stage «Documentos em validação», docs_submitted_at, and
     *    every other docs-cycle column empty — including
     *    docs_request_sent_at, which «Devolver ao cliente» sets and which
     *    would let docs:check-expired cancel the process after 30 days;
     *  - each of the four [QA] documents: its review fields, and the file of
     *    documents 1–3 if it went missing from the disk.
     *
     * Only the QA-CD process and its own [QA] documents are touched; extra
     * files a validator uploaded stay. Nothing is written when the scenario
     * is intact, so a second run leaves every row as it was.
     *
     * @return int how many rows (process + documents) were put back
     */
    private function resetDocsScenario(Proposal $process, CarbonImmutable $submittedAt): int
    {
        if (! str_starts_with((string) $process->number, self::NUMBER_PREFIX)) {
            return 0; // never touch a process this seeder did not create
        }

        $restored = 0;

        $initial = [
            'stage' => 'Documentos em validação',
            'docs_submitted_at' => $submittedAt,
            'docs_approved_at' => null,
            'docs_request_sent_at' => null,
            'docs_request_token' => null,
            'docs_last_rejection_at' => null,
            'docs_last_rejection_note' => null,
            'docs_last_rejection_by_user_id' => null,
            'docs_stage_before_invalidation' => null,
        ];
        $process->refresh();
        if ($this->differs($process, $initial)) {
            // Saved through the model so the saving hook recomputes
            // pending_side from the stage, as a real transition would.
            $process->forceFill($initial)->save();
            $restored++;
        }

        foreach (self::DOCUMENT_SPECS as [$n, $review, $hasFile]) {
            $document = Document::where('proposal_id', $process->id)
                ->where('name', $this->documentName($n, $hasFile))
                ->first();
            if (! $document) {
                continue; // ensureDocuments() creates it (or there are no slots)
            }

            if ($hasFile) {
                $this->ensureDocumentFile($document->path);
            }

            $initialReview = [
                'review_status' => $review,
                'reviewed_at' => $review === 'approved' ? $submittedAt : null,
                'reviewed_by' => null,
                'review_note' => null,
            ];
            if ($this->differs($document, $initialReview)) {
                $document->forceFill($initialReview)->save();
                $restored++;
            }
        }

        return $restored;
    }

    /**
     * True when any of $expected differs from the model's stored value.
     * Dates are compared to the second, as the database stores them.
     *
     * @param array<string, mixed> $expected
     */
    private function differs(\Illuminate\Database\Eloquent\Model $model, array $expected): bool
    {
        foreach ($expected as $column => $value) {
            $current = $model->getAttribute($column);

            if ($value instanceof \DateTimeInterface || $current instanceof \DateTimeInterface) {
                $a = $value ? CarbonImmutable::parse($value)->format('Y-m-d H:i:s') : null;
                $b = $current ? CarbonImmutable::parse($current)->format('Y-m-d H:i:s') : null;
                if ($a !== $b) {
                    return true;
                }
                continue;
            }

            if ($current != $value) {
                return true;
            }
        }

        return false;
    }

    private function documentName(int $n, bool $hasFile): string
    {
        return self::NAME_PREFIX . 'Documento ' . $n . ($hasFile ? '' : ' (sem ficheiro)');
    }

    private function documentPath(Proposal $process, int $n): string
    {
        return 'qa/' . $process->number . '/documento-' . $n . '.txt';
    }

    private function ensureDocumentFile(string $path): void
    {
        $disk = Storage::disk(\App\Services\DocumentStorageService::DISK);
        if (! $disk->exists($path) && ! $disk->put($path, self::DOCUMENT_CONTENTS)) {
            throw new RuntimeException("QaAccountsSeeder: não foi possível escrever {$path} no disco privado.");
        }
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
    private function creditProposal(User $user, int $n, int $sectorId, array $attributes, string $series = 'C'): array
    {
        $number = self::NUMBER_PREFIX . $series . '-' . $user->id . '-' . $n;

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

        // «Recusado RGPD» (LF-100611): o consentimento nunca foi dado, por isso
        // um assinado seria falso — e um pendente entraria nos crons.
        if (in_array($proposal->stage, Proposal::RGPD_PENDING_STAGES, true)
            || in_array($proposal->stage, Proposal::WRITE_LOCKED_STAGES, true)) {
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

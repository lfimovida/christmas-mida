<?php

namespace Tests\Feature;

use App\Models\AcademyClass;
use App\Models\AcademyClassEnrollment;
use App\Models\AcademyTrainee;
use App\Models\AccountHolder;
use App\Models\Document;
use App\Models\BusinessSector;
use App\Models\Funding;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\Lead;
use App\Models\InsuranceType;
use App\Models\PaymentSplitting;
use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use Database\Seeders\QaAccountsSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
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
            'JuniorDistrictDirector', 'AdministrativeCoordinator', 'Trainee',
        ] as $role) {
            Role::findOrCreate($role, 'web');
        }

        // Vários destes modelos de referência têm `$fillable` restrito (o `id`
        // não está lá), por isso a sementeira mínima corre sem guarda.
        Model::unguarded(fn () => $this->seedReferenceData());
        Storage::fake('private');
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

        // Pedidos de documentos (vêm de uma migração em produção/dev).
        foreach ([1 => 'Recibos de vencimento', 2 => 'IRS', 3 => 'Extratos bancários'] as $order => $title) {
            FundingRequiredDocument::create([
                'financing_type' => 'Nova Aquisição',
                'order' => $order,
                'title' => $title,
                'is_required' => true,
                'is_per_holder' => true,
            ]);
        }

        PaymentSplitting::firstOrCreate(['id' => 1], ['name' => 'Mensal', 'order' => 1]);

        foreach ([
            [1, 'Aprovada', 'insurance-approved', 1],
            [2, 'Pendente de Validação', 'insurance-pending-validation', 1],
            [5, 'Pendente de Elementos', 'insurance-pending-elements', 1],
            [7, 'Recusada', 'insurance-refused', 1],
            [8, 'Pendente de Validação', 'funding-pending-validation', 2],
            [9, 'Recusado RGPD', 'funding-rgpd-rejected', 2],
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

        $this->assertSame(10, User::where('email', 'like', 'qa+%@invalid.example')->count());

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

    /**
     * LF-100611 — turma com formando: o mesmo registo que
     * AcademyTraineeModulesController::show lê, e a página abre mesmo.
     */
    public function test_cria_a_turma_com_o_formando_de_teste(): void
    {
        (new QaAccountsSeeder())->run();

        $user = $this->qa('formando');
        $this->assertTrue($user->hasRole('Trainee'));

        $trainee = AcademyTrainee::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('in_training', $trainee->status);
        $this->assertSame('Consultor', $trainee->candidate->cargo_pretendido);

        $class = AcademyClass::where('nome', '[QA] Turma de Formação')->firstOrFail();
        $this->assertSame(1, AcademyClassEnrollment::where('class_id', $class->id)->where('trainee_id', $trainee->id)->count());

        $this->withoutVite()->actingAs($user)->get(route('academy.trainee.formacao'))->assertOk();
    }

    public function test_cria_a_lead_com_processo_recusado_rgpd(): void
    {
        (new QaAccountsSeeder())->run();

        $lead = Lead::where('email', 'qa+lead-recusado-rgpd@invalid.example')->firstOrFail();
        $this->assertStringStartsWith('[QA] ', $lead->name);

        $process = Proposal::findOrFail($lead->proposal_id);
        $this->assertSame('Recusado RGPD', $process->stage);
        $this->assertSame('funding-rgpd-rejected', ProposalStatus::find($process->proposal_status_id)->slug);
        $this->assertStringStartsWith('QA-', $process->number);
        $this->assertTrue(Lead::anyProcessRgpdLocked([$process->id]));
        $this->assertSame(0, ProposalRgpdConsent::where('proposal_id', $process->id)->count());
    }

    public function test_cria_o_processo_com_documentos_pendentes_e_um_sem_ficheiro(): void
    {
        (new QaAccountsSeeder())->run();

        $process = Proposal::where('number', 'like', 'QA-CD-%')->firstOrFail();
        $this->assertSame('Documentos em validação', $process->stage);
        $this->assertNull($process->docs_request_sent_at, 'um pedido enviado entraria nos crons de lembrete');

        $docs = Document::where('proposal_id', $process->id)->get();
        $this->assertCount(4, $docs);
        $this->assertSame(3, $docs->where('review_status', 'pending')->count());
        $this->assertSame(1, $docs->where('review_status', 'approved')->count());
        foreach ($docs as $doc) {
            $this->assertStringStartsWith('[QA] ', $doc->name);
            $this->assertNotNull($doc->submitted_at);
            $this->assertNull($doc->created_by);
        }

        // Os outros três têm ficheiro; o quarto tem a linha mas o disco não.
        $withoutFile = $docs->filter(fn ($d) => \App\Services\DocumentStorageService::diskFor($d->path) === null);
        $this->assertCount(1, $withoutFile);
        $this->assertSame('pending', $withoutFile->first()->review_status);
    }

    public function test_aprovar_selecao_aceita_a_selecao_mista(): void
    {
        (new QaAccountsSeeder())->run();

        Role::findOrCreate('CEO', 'web');
        $ceo = User::factory()->create(['email' => 'ceo.qa-docs@invalid.example']);
        $ceo->assignRole('CEO');

        $process = Proposal::where('number', 'like', 'QA-CD-%')->firstOrFail();
        $ids = Document::where('proposal_id', $process->id)->pluck('id')->all();

        $this->actingAs($ceo)
            ->post(route('process.docs.approve-selected', ['proposalId' => $process->id]), ['document_ids' => $ids])
            ->assertSessionHasNoErrors();

        $this->assertSame(0, Document::where('proposal_id', $process->id)->where('review_status', 'pending')->count());
    }

    /**
     * LF-100611 review (A1): a validator who approves or returns the QA
     * documents on dev uses the scenario up; the next run must put it back,
     * and a run over an intact scenario must not write anything.
     */
    public function test_repoe_o_cenario_de_documentos_depois_de_usado(): void
    {
        (new QaAccountsSeeder())->run();

        Role::findOrCreate('CEO', 'web');
        $ceo = User::factory()->create(['email' => 'ceo.qa-reset@invalid.example']);
        $ceo->assignRole('CEO');

        $process = Proposal::where('number', 'like', 'QA-CD-%')->firstOrFail();
        $docs = Document::where('proposal_id', $process->id)->get();
        $approvedBefore = $docs->firstWhere('review_status', 'approved');

        // Use the scenario the way a validator would: approve the selection…
        $this->actingAs($ceo)
            ->post(route('process.docs.approve-selected', ['proposalId' => $process->id]), ['document_ids' => $docs->pluck('id')->all()])
            ->assertSessionHasNoErrors();
        $this->assertSame(0, Document::where('proposal_id', $process->id)->where('review_status', 'pending')->count());

        // …and return the documents to the client (the columns reject() writes).
        $process->forceFill([
            'stage' => 'Documentos requisitados',
            'docs_submitted_at' => null,
            'docs_request_sent_at' => now(),
            'docs_last_rejection_at' => now(),
            'docs_last_rejection_note' => 'Teste de devolução',
            'docs_last_rejection_by_user_id' => $ceo->id,
        ])->save();
        Storage::disk(\App\Services\DocumentStorageService::DISK)->delete($docs->first()->path);

        (new QaAccountsSeeder())->run();

        $process->refresh();
        $this->assertSame('Documentos em validação', $process->stage);
        $this->assertNotNull($process->docs_submitted_at);
        $this->assertNull($process->docs_request_sent_at, 'docs:check-expired cancelaria o processo QA');
        $this->assertNull($process->docs_last_rejection_at);
        $this->assertNull($process->docs_approved_at);

        $after = Document::where('proposal_id', $process->id)->get();
        $this->assertCount(4, $after);
        $this->assertSame(3, $after->where('review_status', 'pending')->count());
        $this->assertSame(1, $after->where('review_status', 'approved')->count());
        $this->assertSame($approvedBefore->id, $after->firstWhere('review_status', 'approved')->id);
        $this->assertSame(0, $after->whereNotNull('reviewed_by')->count());
        $this->assertTrue(Storage::disk(\App\Services\DocumentStorageService::DISK)->exists($docs->first()->path), 'o ficheiro apagado volta a ser escrito');

        // Intact scenario: a later run writes nothing.
        $stamps = fn () => [
            Proposal::whereKey($process->id)->value('updated_at'),
            Document::where('proposal_id', $process->id)->orderBy('id')->pluck('updated_at')->all(),
        ];
        $before = $stamps();
        $this->travel(2)->days();
        (new QaAccountsSeeder())->run();
        $this->assertEquals($before, $stamps());
    }

    /**
     * LF-100611 review (A3): the QA lead must not count in the Leads report's
     * «Este mês» — it takes the process's date, two months back. A lead left
     * by the first version (dated the day the seeder ran) is moved back.
     */
    public function test_a_lead_fica_fora_do_mes_corrente(): void
    {
        (new QaAccountsSeeder())->run();

        $lead = Lead::where('email', 'qa+lead-recusado-rgpd@invalid.example')->firstOrFail();
        $this->assertTrue($lead->created_at->lt(now()->startOfMonth()), 'a lead QA contaria em «Este mês»');
        $this->assertSame(
            Proposal::findOrFail($lead->proposal_id)->created_at->toDateTimeString(),
            $lead->created_at->toDateTimeString()
        );

        // The row the first version left on dev, dated today.
        \Illuminate\Support\Facades\DB::table('leads')->where('id', $lead->id)->update(['created_at' => now(), 'updated_at' => now()]);
        (new QaAccountsSeeder())->run();
        $this->assertTrue($lead->fresh()->created_at->lt(now()->startOfMonth()));
    }

    /**
     * LF-100611 review (A2): the summary printed by the seeder counts the
     * funding records, holders and consents of the QA-CR/QA-CD processes too.
     */
    public function test_a_saida_conta_as_fichas_dos_processos_de_validacao(): void
    {
        $this->artisan('db:seed', ['--class' => QaAccountsSeeder::class, '--force' => true])
            // 12 from the monthly production + QA-CR + QA-CD + QA-CS + QA-CT (LF-100662; the migration seeds banks).
            ->expectsOutputToContain(sprintf('  %-22s %d', 'fichas', 16))
            ->assertSuccessful();

        $this->assertSame(16, FundingProposal::count());
    }

    public function test_nao_envia_nada_ao_semear_os_dados_de_validacao(): void
    {
        // MailFake::raw() não regista nada, por isso um Mail::raw solto ficava
        // verde: escuta-se também o evento real de envio.
        $sent = 0;
        \Illuminate\Support\Facades\Event::listen(
            [\Illuminate\Mail\Events\MessageSending::class, \Illuminate\Mail\Events\MessageSent::class],
            function () use (&$sent) { $sent++; }
        );
        \Illuminate\Support\Facades\Mail::fake();
        \Illuminate\Support\Facades\Notification::fake();

        (new QaAccountsSeeder())->run();

        \Illuminate\Support\Facades\Mail::assertNothingSent();
        \Illuminate\Support\Facades\Notification::assertNothingSent();
        $this->assertSame(0, $sent, 'o seeder disparou um evento de envio de email');

        // O seeder faz Mail::fake() à cabeça, que engole um Mail::raw sem rasto
        // (nem evento, nem registo): só a fonte o mostra. Fora a própria linha
        // do fake, nenhum envio pode lá estar.
        $source = file_get_contents(base_path('database/seeders/QaAccountsSeeder.php'));
        $source = preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $source);
        $this->assertDoesNotMatchRegularExpression(
            '/Mail::(raw|send|to|html|plain|queue|later|bcc|cc)\b|->notify(Now)?\(|Notification::(send|route)|Whatsapp|WhatsApp/i',
            $source,
            'o seeder contém uma chamada de envio'
        );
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

    /**
     * LF-100332 — cada processo de crédito QA nasce com ficha de financiamento
     * e 1.º titular, lidos pela MESMA relação que o detalhe usa
     * (Proposal::proposalDetails), e o RGPD bate certo com a etapa: assinado
     * depois da fase de RGPD, inexistente dentro dela.
     */
    public function test_cada_processo_de_credito_qa_tem_ficha_titular_e_rgpd_coerente_com_a_etapa(): void
    {
        (new QaAccountsSeeder())->run();

        $processes = Proposal::where('business_sector_id', 2)->where('number', 'like', 'QA-C-%')->get();
        $this->assertNotEmpty($processes);

        $stages = [];
        foreach ($processes as $process) {
            $process->loadProposalDetails();
            $details = $process->proposalDetails;
            $this->assertInstanceOf(FundingProposal::class, $details, "{$process->number} sem ficha");

            $holders = $details->accountHolders()->get();
            $this->assertCount(1, $holders, "{$process->number}: um titular");
            $holder = $holders->first();
            $this->assertTrue((bool) $holder->first_holder);
            $this->assertStringStartsWith('[QA] ', $holder->name);
            $this->assertStringEndsWith('@invalid.example', $holder->email);

            if (in_array($process->stage, Proposal::RGPD_PENDING_STAGES, true)) {
                // Dentro da fase de RGPD: nenhum consentimento — um pendente
                // entraria nos lembretes e na recusa automática.
                $this->assertSame([$holder->name], $process->pendingRgpdHolderNames(), $process->number);
                $this->assertSame(0, ProposalRgpdConsent::where('proposal_id', $process->id)->count());
            } else {
                // Depois dela: a própria gate de RGPD dá o titular como assinado.
                $this->assertSame([], $process->pendingRgpdHolderNames(), $process->number);
            }

            $stages[$process->stage] = true;
        }

        // As três formas que o seeder semeia estão todas cobertas acima.
        $this->assertEqualsCanonicalizing(['Novo', 'Escrituras Agendada', 'Escriturado'], array_keys($stages));
    }

    /**
     * O caso de dev: os 12 processos QA-C-* criados antes da LF-100332 não têm
     * ficha. Correr o seeder outra vez tem de lha dar, sem duplicar o processo.
     */
    public function test_uma_nova_corrida_da_ficha_aos_processos_qa_que_nasceram_sem_ela(): void
    {
        (new QaAccountsSeeder())->run();

        $ids = Proposal::where('number', 'like', 'QA-C-%')->pluck('id');
        ProposalRgpdConsent::whereIn('proposal_id', $ids)->delete();
        FundingProposal::whereIn('proposal_id', $ids)->delete();
        $this->assertSame(0, FundingProposal::whereIn('proposal_id', $ids)->count(), 'precondição: sem fichas');

        (new QaAccountsSeeder())->run();

        $this->assertSame($ids->count(), Proposal::where('number', 'like', 'QA-C-%')->count());
        foreach (Proposal::whereIn('id', $ids)->get() as $process) {
            $process->loadProposalDetails();
            $this->assertSame(1, $process->proposalDetails?->accountHolders()->count(), $process->number);
        }
    }

    /**
     * Revisão do #396 — dev é um dump de PRODUÇÃO. O seeder só pode dar ficha,
     * titular e RGPD aos processos QA-C-*; um processo real sem ficha (as
     * linhas antigas que o #284 passou a abrir com a faixa laranja) e uma
     * ficha real sem titular têm de ficar exactamente como estavam, mesmo
     * depois de duas corridas. As etapas reais escolhidas são as duas formas
     * que o seeder trata de maneira diferente («Escriturado» leva RGPD
     * assinado, «Novo» não), para que um seeder que perdesse o filtro QA
     * escrevesse nas duas.
     */
    public function test_nao_da_ficha_titular_nem_rgpd_a_processos_reais(): void
    {
        $real = User::factory()->create(['email' => 'consultor.real@example.test']);
        $sectorId = BusinessSector::where('slug', 'fundings')->value('id');

        $withoutDetails = Proposal::create([
            'number' => 'LFS.09.901',
            'business_sector_id' => $sectorId,
            'proposal_status_id' => 8,
            'creator_id' => $real->id,
            'stage' => 'Escriturado',
        ]);
        $withEmptyDetails = Proposal::create([
            'number' => 'LFS.09.902',
            'business_sector_id' => $sectorId,
            'proposal_status_id' => 8,
            'creator_id' => $real->id,
            'stage' => 'Novo',
        ]);
        $realDetails = FundingProposal::create([
            'proposal_id' => $withEmptyDetails->id,
            'financing_type' => 'Transferência',
            'requested_capital' => 90000,
            'down_payment' => 0,
            'loan_capital' => 90000,
        ]);

        (new QaAccountsSeeder())->run();
        (new QaAccountsSeeder())->run();

        // Âncora: o seeder correu e deu ficha e titular aos seus processos.
        $qaIds = Proposal::where('number', 'like', 'QA-C-%')->pluck('id');
        $this->assertNotEmpty($qaIds);
        $this->assertSame($qaIds->count(), FundingProposal::whereIn('proposal_id', $qaIds)->count());

        $this->assertSame(0, FundingProposal::where('proposal_id', $withoutDetails->id)->count(), 'processo real ganhou ficha');
        $this->assertSame(1, FundingProposal::where('proposal_id', $withEmptyDetails->id)->count());
        $this->assertSame(0, AccountHolder::where('funding_proposal_id', $realDetails->id)->count(), 'ficha real ganhou titular');
        $this->assertSame(0, ProposalRgpdConsent::whereIn('proposal_id', [$withoutDetails->id, $withEmptyDetails->id])->count(), 'processo real ganhou RGPD');
        $this->assertSame('Transferência', $realDetails->fresh()->financing_type);
        $this->assertSame(['Escriturado', 'Novo'], [$withoutDetails->fresh()->stage, $withEmptyDetails->fresh()->stage]);
    }

    /**
     * Revisão do #396 — o cartão da ficha reenvia o tipo de financiamento
     * guardado em CADA gravação (updateFundingDetails, Rule::in). Um tipo que
     * o seeder escrevesse fora dessa lista tornava a ficha QA inteira
     * impossível de gravar — notas, valores, tudo. Prova-se pelo próprio
     * endpoint, como o cartão o chama, e não comparando com uma lista copiada.
     */
    public function test_a_ficha_qa_grava_pelo_cartao_com_o_tipo_que_o_seeder_escreveu(): void
    {
        (new QaAccountsSeeder())->run();

        Role::findOrCreate('CEO', 'web');
        $ceo = User::factory()->create(['email' => 'ceo.qa-review@invalid.example']);
        $ceo->assignRole('CEO');

        $process = Proposal::where('number', 'like', 'QA-C-%')->where('stage', 'Novo')->firstOrFail();
        $process->loadProposalDetails();
        $details = $process->proposalDetails;

        $response = $this->actingAs($ceo)->patchJson(route('process.update-funding-details', ['id' => $process->id]), [
            'financing_type' => $details->financing_type,
            'notes' => 'Nota gravada pelo cartão (revisão #396).',
            'down_payment' => $details->down_payment,
            'loan_capital' => $details->loan_capital,
            'acquisition_value' => $details->acquisition_value,
        ]);

        $response->assertJsonMissingValidationErrors('financing_type');
        $response->assertOk();
        $this->assertSame('Nota gravada pelo cartão (revisão #396).', $details->fresh()->notes);
    }

    /** LF-100662 — envio agendado + CC visíveis na grelha, e o estado «depois do primeiro envio». */
    public function test_cria_processos_com_envio_agendado_cc_e_lembretes_idempotente(): void
    {
        \App\Models\BankContact::create(['bank_name' => 'Banco A Real', 'email' => 'real-a@banco-real.example']);
        \App\Models\BankContact::create(['bank_name' => 'Banco B Real', 'email' => 'real-b@banco-real.example']);

        (new QaAccountsSeeder())->run();
        (new QaAccountsSeeder())->run();

        $process = Proposal::where('number', 'like', 'QA-CS-%')->get();
        $this->assertCount(1, $process);
        $process = $process->first();
        $this->assertStringContainsString('TESTE – envio agendado e CC', $process->process_notes);
        $this->assertNull($process->outgoingSendRefusal());

        $sends = \App\Models\ScheduledBankSend::where('proposal_id', $process->id)->get();
        $this->assertCount(1, $sends);
        $send = $sends->first();
        $lisbon = $send->scheduled_at->copy()->setTimezone('Europe/Lisbon');
        $this->assertSame('pending', $send->status);
        $this->assertEqualsWithDelta(30, now()->diffInDays($send->scheduled_at), 3);
        $this->assertFalse($lisbon->isWeekend());
        $this->assertSame(10, $lisbon->hour);
        $this->assertSame('Banco A Real', $send->recipients[0]['bank_name']);
        $this->assertSame('qa+banco-teste@invalid.example', $send->recipients[0]['email']);

        // O CC é visível: o banco está na lista da grelha e o contacto/CC resolvidos são os do processo.
        $controller = app(\App\Http\Controllers\ProcessManagementController::class);
        $m = new \ReflectionMethod($controller, 'bankContactsFor');
        $m->setAccessible(true);
        $listed = $m->invoke($controller, $process)->firstWhere('bank_name', 'Banco A Real');
        $this->assertNotNull($listed);
        $this->assertSame('qa+banco-teste@invalid.example', \App\Support\BankContactLayers::forProposal($process)->resolve($listed)['email']);
        $rows = \App\Models\ProposalBankManager::where('proposal_id', $process->id)->get();
        $this->assertCount(1, $rows);
        $this->assertSame('Banco A Real', $rows->first()->bank_name);
        $this->assertSame(['qa+cc1@invalid.example', 'qa+cc2@invalid.example'], $rows->first()->cc_emails);
        $this->assertSame(
            ['qa+cc1@invalid.example', 'qa+cc2@invalid.example'],
            \App\Support\BankProcessCc::for($process->id, ['Banco A Real'], $send->recipients[0]['email'], $send->recipients[0]['bank_contact_id'])
        );

        // Processo 2: depois do primeiro envio, com lembretes ligados.
        $rem = Proposal::where('number', 'like', 'QA-CT-%')->get();
        $this->assertCount(1, $rem);
        $rem = $rem->first();
        $this->assertStringContainsString('TESTE – lembretes aos bancos', $rem->process_notes);
        $this->assertNotNull($rem->banks_first_sent_at);
        $this->assertTrue((bool) $rem->banks_auto_reminders_enabled);
        $this->assertSame('09:00', $rem->banks_daily_reminder_time);
        $this->assertSame(2, (int) $rem->banks_reminder_interval_business_days);
        $logs = \App\Models\ProposalEmailLog::where('proposal_id', $rem->id)->get();
        $this->assertCount(1, $logs);
        $this->assertSame('documents_sent_to_bank', $logs->first()->email_type_key);
        $this->assertTrue($logs->first()->context['has_documents']);
        $this->assertStringEndsWith('@invalid.example', $logs->first()->recipient_email);
        $next = \App\Console\Commands\SendDailyBankReminders::nextReminderDateFor($rem->fresh());
        $this->assertNotNull($next);
        $this->assertFalse($next->isWeekend());
        $this->assertTrue($next->isFuture());

        // Uma edição do testador sobrevive a nova corrida.
        $rows->first()->update(['cc_emails' => ['editado@invalid.example'], 'gestor_nome' => 'Editado']);
        (new QaAccountsSeeder())->run();
        $this->assertSame(['editado@invalid.example'], $rows->first()->fresh()->cc_emails);
        $this->assertSame('Editado', $rows->first()->fresh()->gestor_nome);

        // Um envio pendente não se mexe; um que já saiu repõe-se sem duplicar.
        $send->update(['scheduled_at' => now()->addDays(5)->startOfMinute()]);
        $pendingAt = $send->fresh()->scheduled_at;
        (new QaAccountsSeeder())->run();
        $this->assertEquals($pendingAt, $send->fresh()->scheduled_at);
        $send->update(['status' => 'sent', 'scheduled_at' => now()->subDay()]);
        (new QaAccountsSeeder())->run();
        $this->assertSame(1, \App\Models\ScheduledBankSend::where('proposal_id', $process->id)->count());
        $this->assertSame('pending', $send->fresh()->status);
        $this->assertTrue($send->fresh()->scheduled_at->isFuture());
        $this->assertSame(1, \App\Models\ProposalEmailLog::where('proposal_id', $rem->id)->count());
    }

    /** LF-100662: the warning is a visible note, and a re-seed undoes a «repor» of the bank email. */
    public function test_aviso_visivel_e_novo_seed_repoe_o_contacto_depois_de_repor(): void
    {
        \App\Models\BankContact::create(['bank_name' => 'Banco A Real', 'email' => 'real-a@banco-real.example']);
        \App\Models\BankContact::create(['bank_name' => 'Banco B Real', 'email' => 'real-b@banco-real.example']);

        (new QaAccountsSeeder())->run();
        (new QaAccountsSeeder())->run();

        foreach (['QA-CS-%', 'QA-CT-%'] as $series) {
            $p = Proposal::where('number', 'like', $series)->firstOrFail();
            $notes = \App\Models\ProcessNote::where('proposal_id', $p->id)->get();
            $this->assertCount(1, $notes, "{$series}: one warning note, not duplicated by a re-seed");
            $this->assertStringContainsString('não limpar nem repor', $notes->first()->note);
            $this->assertNull($notes->first()->assigned_to, 'internal note');
        }

        // «definido neste processo ✕» on the email: name and email blank, CC kept (measured in the app).
        $cs = Proposal::where('number', 'like', 'QA-CS-%')->firstOrFail();
        $row = \App\Models\ProposalBankManager::where('proposal_id', $cs->id)->firstOrFail();
        $row->update(['gestor_nome' => null, 'email' => null]);
        $this->assertSame('real-a@banco-real.example', \App\Support\BankContactLayers::forProposal($cs)->resolve(\App\Models\BankContact::where('bank_name', 'Banco A Real')->first())['email']);

        (new QaAccountsSeeder())->run();
        $row->refresh();
        $this->assertSame('qa+banco-teste@invalid.example', $row->email);
        $this->assertSame('[QA] Gestor Teste', $row->gestor_nome);
        $this->assertSame(['qa+cc1@invalid.example', 'qa+cc2@invalid.example'], $row->cc_emails);

        // An address the tester typed is still kept.
        $row->update(['email' => 'escrito@invalid.example']);
        (new QaAccountsSeeder())->run();
        $this->assertSame('escrito@invalid.example', $row->fresh()->email);
    }

    /** LF-100662 — sem override de email (fora de `testing`) nada fica armado; com override, tudo. */
    public function test_guarda_do_email_so_arma_com_override_ou_mailer_inofensivo(): void
    {
        \App\Models\BankContact::create(['bank_name' => 'Banco A Real', 'email' => 'real-a@banco-real.example']);

        config(['mail.override.recipient' => null, 'mail.default' => 'smtp']);
        $seeder = new QaAccountsSeeder();
        $seeder->enforceMailGuard = true;
        $seeder->run();

        $cs = Proposal::where('number', 'like', 'QA-CS-%')->firstOrFail();
        $ct = Proposal::where('number', 'like', 'QA-CT-%')->firstOrFail();
        $this->assertSame(0, \App\Models\ScheduledBankSend::where('proposal_id', $cs->id)->count());
        $this->assertFalse((bool) $ct->banks_auto_reminders_enabled);
        $this->assertNull($ct->banks_daily_reminder_time);
        $this->assertSame(1, \App\Models\ProposalBankManager::where('proposal_id', $cs->id)->count(), 'o CC é semeado na mesma');
        $this->assertStringContainsString('Não limpar nem repor o email do banco', $cs->process_notes);
        $this->assertStringContainsString('Não limpar nem repor o email do banco', $ct->process_notes);

        config(['mail.override.recipient' => 'testes@testes.example']);
        $seeder->run();
        $this->assertSame(1, \App\Models\ScheduledBankSend::where('proposal_id', $cs->id)->where('status', 'pending')->count());

        // Processo novo com override ligado: lembretes armados.
        \App\Models\ProposalEmailLog::where('proposal_id', $ct->id)->delete();
        \Illuminate\Support\Facades\DB::table("proposals")->where("id", $ct->id)->delete();
        $seeder->run();
        $ct = Proposal::where('number', 'like', 'QA-CT-%')->firstOrFail();
        $this->assertTrue((bool) $ct->banks_auto_reminders_enabled);
        $this->assertSame('09:00', $ct->banks_daily_reminder_time);
        $log = \App\Models\ProposalEmailLog::where('proposal_id', $ct->id)->firstOrFail();
        $this->assertStringContainsString('Documentação do processo', $log->subject);
        $this->assertNotEmpty($log->context['document_labels']);

        // Mailer que não entrega também serve.
        config(['mail.override.recipient' => null, 'mail.default' => 'log']);
        $this->assertTrue((fn () => $this->mailIsSafe())->call($seeder));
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
            'funding_proposals' => FundingProposal::count(),
            'account_holders' => AccountHolder::count(),
            'rgpd_consents' => ProposalRgpdConsent::count(),
            'leads' => Lead::count(),
            'documents' => Document::count(),
            'academy_trainees' => AcademyTrainee::count(),
            'academy_classes' => AcademyClass::count(),
            'academy_enrollments' => AcademyClassEnrollment::count(),
            'academy_candidates' => \App\Models\AcademyCandidate::count(),
            'academy_modules' => \App\Models\AcademyModule::count(),
            'lead_people' => \App\Models\LeadPerson::count(),
        ];
    }
}

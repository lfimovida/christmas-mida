<?php

namespace Tests\Feature;

use App\Mail\ProcessNoteAlertMail;
use App\Models\BusinessSector;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Notifications\ProcessNoteSiteAlertNotification;
use Database\Seeders\FundingRequiredDocumentsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Package M — finalizações do processo de crédito.
 *
 * LF-332: uma nota gerada no processo tem de acender o sino do consultor
 *         responsável (independentemente dos canais escolhidos) e o email tem
 *         de usar a preposição contraída correta ("pela Gestora de Crédito").
 * LF-253: o Consultor NÃO vê os documentos do processo (403 no download) mas
 *         continua a poder SUBMETÊ-los (upload permitido).
 * LF-119: o passo da documentação do imóvel ("Escritura do imóvel") é opcional
 *         (não bloqueia a submissão) e o email de pedido de documentos é
 *         reenviável.
 */
class CreditProcessFinishersPackageMTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Os assets não são compilados no ambiente de teste; sem isto qualquer
        // página/erro renderizada via Blade rebenta com "Vite manifest not found".
        $this->withoutVite();

        // O detalhe do processo resolve a estrutura hierárquica (GC/supervisor),
        // que consulta vários papéis — todos têm de existir para a página render.
        $roles = [
            'CEO', 'CreditManager', 'CreditTeamManager', 'Consultant', 'TeamDirector',
            'JuniorDistrictDirector', 'Coordinator', 'NationalCoordinator',
            'NorthCoordinator', 'SouthCoordinator', 'AdministrativeCoordinator',
            'OperationsDirector', 'FinancialDirector', 'SuperAdmin', 'AcademyDirector',
        ];
        foreach ($roles as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function makeUser(string $role, array $attrs = []): User
    {
        $user = User::factory()->create($attrs);
        $user->assignRole($role);
        return $user;
    }

    private function makeCreditProposal(User $creator, array $overrides = []): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        return Proposal::create(array_merge([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $creator->id,
            'stage'              => 'Novo',
            'priority'           => 'media',
        ], $overrides));
    }

    // ---------------------------------------------------------------- LF-332

    /**
     * O sino (alerta in-app) do consultor responsável acende SEMPRE que outra
     * pessoa cria uma nota no processo — mesmo sem o canal "Site" marcado. Este
     * era o defeito: a notificação só disparava se o autor tivesse escolhido o
     * canal "Site" + destinatário "consultor" no compositor.
     */
    public function test_note_lights_responsible_consultant_bell_without_site_channel(): void
    {
        Notification::fake();

        $consultant = $this->makeUser('Consultant');
        $gc = $this->makeUser('CreditManager');
        $proposal = $this->makeCreditProposal($consultant); // criado pelo consultor

        // A GC cria uma nota escolhendo APENAS o canal Email (sem "site").
        $this->actingAs($gc)->post("/processos/{$proposal->id}/notes", [
            'note'              => 'Nota de teste da GC.',
            'assigned_to'       => 'consultor',
            'delivery_channels' => ['email'],
        ])->assertSessionHasNoErrors();

        // O consultor responsável recebe o alerta in-app na mesma.
        Notification::assertSentTo($consultant, ProcessNoteSiteAlertNotification::class);
    }

    /**
     * E acende mesmo quando o autor não escolhe nenhum canal nem destinatário —
     * o sino do dono do processo é a notificação natural in-app.
     */
    public function test_note_bell_fires_even_with_no_channels_selected(): void
    {
        Notification::fake();

        $consultant = $this->makeUser('Consultant');
        $ceo = $this->makeUser('CEO');
        $proposal = $this->makeCreditProposal($consultant);

        $this->actingAs($ceo)->post("/processos/{$proposal->id}/notes", [
            'note' => 'Nota sem canais.',
        ])->assertSessionHasNoErrors();

        Notification::assertSentTo($consultant, ProcessNoteSiteAlertNotification::class);
    }

    /**
     * O autor não recebe o seu próprio sino.
     */
    public function test_note_author_does_not_get_own_bell(): void
    {
        Notification::fake();

        $consultant = $this->makeUser('Consultant');
        $proposal = $this->makeCreditProposal($consultant);

        // O próprio consultor escreve a nota → o interlocutor interno resolve
        // para a GC; como não há GC atribuída, recai no criador (ele próprio),
        // que é excluído por ser o autor.
        $this->actingAs($consultant)->post("/processos/{$proposal->id}/notes", [
            'note' => 'Nota do próprio consultor.',
        ])->assertSessionHasNoErrors();

        Notification::assertNotSentTo($consultant, ProcessNoteSiteAlertNotification::class);
    }

    /**
     * O email da nota usa a preposição contraída correta em pt-PT: "pela" para a
     * Gestora de Crédito, "pelo" para o Consultor — nunca o "por Gestora de
     * Crédito" gramaticalmente errado.
     */
    public function test_note_email_uses_correct_contracted_preposition(): void
    {
        Mail::fake();
        // O envio do alerta por email respeita as Definições de Email: é preciso
        // o tipo "process_note_added" activo e ligado.
        (new \Database\Seeders\EmailNotificationTypesSeeder())->run();

        $consultant = $this->makeUser('Consultant');
        $gc = $this->makeUser('CreditManager');
        $proposal = $this->makeCreditProposal($consultant, ['number' => 'LFS.09.001']);

        $this->actingAs($gc)->post("/processos/{$proposal->id}/notes", [
            'note'              => 'Nota da GC para o consultor.',
            'assigned_to'       => 'consultor',
            'delivery_channels' => ['email'],
        ])->assertSessionHasNoErrors();

        Mail::assertSent(ProcessNoteAlertMail::class, function (ProcessNoteAlertMail $mail) use ($consultant) {
            return $mail->hasTo($consultant->email)
                && $mail->authorLabel === 'Gestora de Crédito'
                && $mail->authorPreposition === 'pela';
        });
    }

    // ---------------------------------------------------------------- LF-253

    /**
     * O Consultor NÃO pode ver/descarregar os documentos do processo — nem no
     * seu próprio processo. O download responde 403.
     */
    public function test_consultant_cannot_view_process_documents(): void
    {
        $consultant = $this->makeUser('Consultant');
        $proposal = $this->makeCreditProposal($consultant);

        $this->actingAs($consultant)
            ->get("/processos/{$proposal->id}/docs/download-selected?ids=1")
            ->assertStatus(403);
    }

    /**
     * A Gestora de Crédito continua a ver os documentos — o mesmo endpoint passa
     * do gate de visualização (aqui falha só por falta de documentos, 404, e
     * NÃO por autorização, 403).
     */
    public function test_credit_manager_can_view_process_documents(): void
    {
        $consultant = $this->makeUser('Consultant');
        $gc = $this->makeUser('CreditManager');
        $proposal = $this->makeCreditProposal($consultant);

        $this->actingAs($gc)
            ->get("/processos/{$proposal->id}/docs/download-selected?ids=999999")
            ->assertStatus(404); // passou a autorização; falha por documento inexistente
    }

    /**
     * ...mas o Consultor CONTINUA a poder SUBMETER (upload) documentos no seu
     * processo.
     */
    public function test_consultant_can_still_submit_documents(): void
    {
        Storage::fake('public');

        $consultant = $this->makeUser('Consultant');
        $proposal = $this->makeCreditProposal($consultant);

        $response = $this->actingAs($consultant)->post(
            "/processos/{$proposal->id}/documents",
            ['file' => UploadedFile::fake()->image('comprovativo.png')]
        );

        $response->assertOk();
        $this->assertDatabaseHas('documents', [
            'proposal_id' => $proposal->id,
            'created_by'  => $consultant->id,
        ]);
    }

    // ---------------------------------------------------------------- LF-119

    /**
     * A documentação do imóvel ("Escritura do imóvel") é OPCIONAL: fica
     * registada mas com is_required=false, por isso não entra na lista de
     * documentos obrigatórios que bloqueiam a submissão do cliente.
     */
    public function test_property_documentation_step_is_optional(): void
    {
        (new FundingRequiredDocumentsSeeder())->run();

        $escritura = FundingRequiredDocument::where('financing_type', 'Transferência')
            ->where('title', 'Escritura do imóvel')
            ->first();

        $this->assertNotNull($escritura, 'A linha "Escritura do imóvel" deve existir para Transferência.');
        $this->assertFalse((bool) $escritura->is_required, 'A documentação do imóvel deve ser opcional.');

        // E não aparece entre os documentos OBRIGATÓRIOS do tipo (o gate de
        // submissão só conta is_required=true), logo o passo é saltável.
        $requiredTitles = FundingRequiredDocument::where('financing_type', 'Transferência')
            ->where('is_required', true)
            ->pluck('title')
            ->all();

        $this->assertNotContains('Escritura do imóvel', $requiredTitles);
    }

    /**
     * O email de pedido de documentos (que inclui a documentação do imóvel)
     * continua automático mas é REENVIÁVEL — o endpoint de reenvio existe e está
     * protegido: não reenvia se o cliente já submeteu.
     */
    public function test_docs_request_email_is_resendable_and_guarded(): void
    {
        $consultant = $this->makeUser('Consultant');
        $gc = $this->makeUser('CreditManager');
        $proposal = $this->makeCreditProposal($consultant, [
            'stage'             => 'Documentos em validação',
            'docs_submitted_at' => now(),
        ]);

        // O endpoint de reenvio existe e responde; com a documentação já
        // submetida, recusa reenviar com o erro específico do guard.
        $this->actingAs($gc)
            ->from("/processos/{$proposal->id}")
            ->post("/processos/{$proposal->id}/docs-request/resend")
            ->assertSessionHasErrors('docs_resend');
    }

    // ---------------------------------------------------------------- LF-249

    /**
     * A secção exclusiva "Documento Importante" da emissão carrega para a
     * sessão da proposta (slot único).
     */
    public function test_important_document_upload_stores_in_emission_session(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');

        $user = $this->makeUser('Consultant');

        $this->actingAs($user)
            ->withSession(['proposal' => ['steps' => []]])
            ->post(route('proposal.upload-important-doc'), [
                'file' => UploadedFile::fake()->create('escritura.pdf', 120, 'application/pdf'),
            ])
            ->assertSessionHasNoErrors();

        $session = session('proposal');
        $this->assertArrayHasKey('important_document', $session);
        $this->assertSame('escritura.pdf', $session['important_document']['original_name']);
        $this->assertNotEmpty($session['important_document']['temp_path']);
    }

    /**
     * Na submissão, o documento importante da sessão é persistido como Document
     * do processo (document_type='important').
     */
    public function test_important_document_is_persisted_privately_and_visible_on_detail(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Storage::fake('private');
        \Illuminate\Support\Facades\Storage::fake('public');

        $consultant = $this->makeUser('Consultant');
        $this->actingAs($consultant);

        $proposal = $this->makeCreditProposal($consultant);

        // O ficheiro temporário deixado pelo passo de upload da emissão, pelo
        // próprio endpoint: só um temporário da pasta desta sessão é gravado
        // (LF-100554).
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->withSession(['proposal' => ['steps' => []]])
            ->post(route('proposal.upload-important-doc'), [
                'file' => UploadedFile::fake()->create('Documento Importante.pdf', 14, 'application/pdf'),
            ])
            ->assertSessionHasNoErrors();
        $session = session('proposal');
        $tempPath = $session['important_document']['temp_path'];
        \Illuminate\Support\Facades\Storage::disk('local')->assertExists($tempPath);

        \App\Http\Controllers\CCDocumentController::persistImportantDocumentFromSession($proposal, $session);

        $doc = \App\Models\Document::where('proposal_id', $proposal->id)
            ->where('document_type', 'important')
            ->first();
        $this->assertNotNull($doc);
        $this->assertSame('Documento Importante.pdf', $doc->name);
        // Guardado CIFRADO no disco PRIVADO — nunca no público (não fica acessível
        // por URL sem autenticação).
        $this->assertTrue((bool) $doc->encrypted);
        $this->assertNull($doc->url);
        \Illuminate\Support\Facades\Storage::disk('private')->assertExists($doc->path);
        \Illuminate\Support\Facades\Storage::disk('public')->assertMissing($doc->path);
        // O ficheiro temporário é limpo após persistir.
        \Illuminate\Support\Facades\Storage::disk('local')->assertMissing($tempPath);
    }

    /**
     * O documento importante é SUPERFICIADO no detalhe do processo para quem pode
     * ver documentos (prop importantDocuments) — não fica invisível.
     */
    public function test_important_document_surfaces_on_detail_for_viewer(): void
    {
        $consultant = $this->makeUser('Consultant');
        $gc = $this->makeUser('CreditManager');
        $proposal = $this->makeCreditProposal($consultant, ['number' => 'LFS.09.700']);
        // O detalhe do processo lê proposalDetails->accountHolders — dá-lhe um
        // FundingProposal mínimo para a página renderizar.
        \App\Models\FundingProposal::create(['proposal_id' => $proposal->id, 'requested_capital' => 1000]);

        \App\Models\Document::create([
            'name'          => 'Escritura importante.pdf',
            'path'          => "proposals/{$proposal->id}/important/x.pdf",
            'proposal_id'   => $proposal->id,
            'document_type' => 'important',
            'encrypted'     => true,
        ]);

        $this->actingAs($gc)
            ->get("/processos/detalhe/{$proposal->id}")
            ->assertInertia(fn ($page) => $page
                ->has('importantDocuments', 1)
                ->where('importantDocuments.0.name', 'Escritura importante.pdf'));
    }

    // ------------------------------------------------ LF-332 (revisão adversária)

    /**
     * BLOQUEADOR: o alerta segue para o consultor RESPONSÁVEL (assigned_id),
     * mesmo quando ele NÃO é o criador. Caso real: a GC cria o registo interno e
     * atribui-o a um consultor → o criador é a própria GC (autora) → o guarda do
     * auto-sino suprimia tudo e o consultor ficava sem sino. Resolver por
     * assignee corrige-o.
     */
    public function test_note_notifies_assigned_consultant_even_when_gc_is_the_creator(): void
    {
        Notification::fake();
        Mail::fake();
        (new \Database\Seeders\EmailNotificationTypesSeeder())->run();

        $gc = $this->makeUser('CreditManager');       // criador E autor
        $assignee = $this->makeUser('Consultant');     // responsável atribuído
        $proposal = $this->makeCreditProposal($gc, [
            'assigned_id' => $assignee->id,
            'number'      => 'LFS.03.015',
        ]);

        $this->actingAs($gc)->post("/processos/{$proposal->id}/notes", [
            'note'              => 'Nota da GC no registo interno.',
            'assigned_to'       => 'consultor',
            'delivery_channels' => ['email', 'site'],
        ])->assertSessionHasNoErrors();

        // Sino + email vão para o RESPONSÁVEL (assignee), não para o criador/autor.
        Notification::assertSentTo($assignee, ProcessNoteSiteAlertNotification::class);
        Notification::assertNotSentTo($gc, ProcessNoteSiteAlertNotification::class);
        Mail::assertSent(ProcessNoteAlertMail::class, fn (ProcessNoteAlertMail $m) => $m->hasTo($assignee->email));
    }

    /**
     * BLOQUEADOR (2ª variante): criador ≠ autor ≠ responsável — TeamDirector cria,
     * consultor é o responsável, GC escreve. O sino vai ao consultor (assignee),
     * não ao criador (director).
     */
    public function test_note_targets_assignee_not_creator(): void
    {
        Notification::fake();

        $creator = $this->makeUser('TeamDirector');
        $assignee = $this->makeUser('Consultant');
        $gc = $this->makeUser('CreditManager');
        $proposal = $this->makeCreditProposal($creator, [
            'assigned_id' => $assignee->id,
            'number'      => 'LFS.02.004',
        ]);

        $this->actingAs($gc)->post("/processos/{$proposal->id}/notes", [
            'note' => 'Nota.',
        ])->assertSessionHasNoErrors();

        Notification::assertSentTo($assignee, ProcessNoteSiteAlertNotification::class);
        Notification::assertNotSentTo($creator, ProcessNoteSiteAlertNotification::class);
    }

    // ------------------------------------------------ LF-253 (revisão adversária)

    /**
     * BLOQUEADOR: o upload de identificação por um consultor externo devolve 403
     * (acesso vedado), não um 500 mascarado — o catch deixa passar a HttpException.
     */
    public function test_consultant_identity_upload_returns_403_not_500(): void
    {
        \Illuminate\Support\Facades\Storage::fake('private');

        $consultant = $this->makeUser('Consultant', ['is_interno' => false]);
        $proposal = $this->makeCreditProposal($consultant);

        $this->actingAs($consultant)->post("/processos/{$proposal->id}/cc-documents", [
            'file'          => UploadedFile::fake()->create('id.pdf', 50, 'application/pdf'),
            'titular_type'  => 'account_holder',
            'titular_id'    => 1,
            'document_type' => 'passport',
        ])->assertStatus(403);
    }

    /**
     * MÉDIO: o holder_id tem de pertencer a ESTE processo — um titular de outro
     * processo é recusado (404), não aceite.
     */
    public function test_upload_rejects_holder_from_another_proposal(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');

        $consultant = $this->makeUser('Consultant');
        $proposal = $this->makeCreditProposal($consultant);

        // Titular pertencente a OUTRO processo.
        $otherProposal = $this->makeCreditProposal($consultant);
        $otherFunding = \App\Models\FundingProposal::create([
            'proposal_id'       => $otherProposal->id,
            'requested_capital' => 1000,
        ]);
        $foreignHolder = \App\Models\AccountHolder::forceCreate([
            'name'                => 'Alheio',
            'birth_date'          => '1990-01-01',
            'email'               => 'alheio@test.local',
            'phone_number'        => '910000000',
            'funding_proposal_id' => $otherFunding->id,
            'first_holder'        => true,
        ]);

        $this->actingAs($consultant)->post("/processos/{$proposal->id}/documents", [
            'file'      => UploadedFile::fake()->image('x.png'),
            'holder_id' => $foreignHolder->id,
        ])->assertStatus(404);
    }
}

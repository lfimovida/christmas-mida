<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BankFine;
use App\Models\BankSendDraft;
use App\Models\BusinessSector;
use App\Models\FineExtraction;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\ScheduledBankSend;
use App\Models\User;
use App\Services\Fine\FineExtractionService;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\Concerns\SeedsAForeignTenant;
use Tests\TestCase;

/**
 * The RGPD withdrawal has to reach the FINEs (LF-100183) and the Gestora de
 * Crédito's draft note to the banks (LF-100186).
 *
 * A FINE carries the client's name, NIF, loan amount, term and rates. It lives
 * in `bank_fines`, outside `documents`, with the PDF on the private disk, and
 * `fine_extractions` holds the model's reading of the very same numbers. The
 * purge walked `documents` and the bank-attachment directory, so both survived
 * a withdrawal — file and row — on a process the platform reported as erased.
 *
 * `bank_send_drafts.note` is free text the GC writes about the client; a draft
 * abandoned on a withdrawn process kept it.
 */
class RgpdFinePurgeTest extends TestCase
{
    use RefreshDatabase;
    use SeedsAForeignTenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesSeeder::class);
        foreach (['CEO', 'CreditManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);

        Storage::fake('private');
        Storage::fake('public');
    }

    public function test_withdrawal_deletes_every_fine_file_and_purges_the_rows(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        $fine = $this->plantSubmittedFine($proposal);
        $extraction = $this->plantAnalysedFine($proposal);

        // Uma cópia legada no disco público: as linhas anteriores ao LF-100074
        // ainda podem apontar para lá em instalações onde o
        // fines:move-to-private não correu.
        Storage::disk('public')->put($fine->path, '%PDF-1.4 FINE Joana Martins NIF 245678913');

        $result = RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));
        $this->assertSame(RgpdConsentWithdrawalService::RESULT_OK, $result);

        // Os bytes desaparecem dos dois discos — a FINE submetida e a que a GC
        // só analisou, ambas na mesma pasta do processo.
        Storage::disk('private')->assertMissing($fine->path);
        Storage::disk('public')->assertMissing($fine->path);
        Storage::disk('private')->assertMissing($extraction->stored_path);
        $this->assertFalse(
            Storage::disk('private')->exists('fines/' . $proposal->id),
            'a pasta das FINEs do processo não pode sobreviver ao expurgo',
        );

        // A linha fica, como um documento: marcada, sem o nome do ficheiro e
        // sem ponteiro para bytes que já não existem.
        $fine->refresh();
        $this->assertNotNull($fine->purged_at, 'a FINE tem de ficar marcada como expurgada');
        $this->assertNull($fine->path);
        $this->assertNull($fine->size);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $fine->original_name);
        $this->assertStringNotContainsString('Joana', (string) $fine->original_name);

        // O que sobrevive é o processo, não a pessoa: que banco, que cenário,
        // quando — a mesma linha que anonymiseEmailLogs() traça.
        $this->assertSame('BPI', $fine->bank_name);
        $this->assertSame('variavel_6m', $fine->scenario_type);
        $this->assertNotNull($fine->created_at);

        // A extração é o mesmo dado uma segunda vez: nome, NIF, montante e
        // taxas lidos do PDF. Nada disso pode ficar.
        $extraction->refresh();
        $this->assertNotNull($extraction->purged_at);
        $this->assertNull($extraction->stored_path);
        $this->assertNull($extraction->extracted);
        $this->assertNull($extraction->mapped);
        $this->assertNull($extraction->scenarios);
        $this->assertNull($extraction->raw_response);
        $this->assertNull($extraction->confidence);
        $this->assertNull($extraction->error_message);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $extraction->original_filename);

        // Uma leitura crua da linha, para o caso de alguma coluna nova voltar a
        // trazer o cliente sem ninguém dar por isso.
        $raw = json_encode((array) \Illuminate\Support\Facades\DB::table('fine_extractions')->find($extraction->id));
        $this->assertStringNotContainsString('Joana', $raw);
        $this->assertStringNotContainsString('245678913', $raw);
        $this->assertStringNotContainsString('187500', $raw);

        // E o banco continua lá: a extração diz de que banco era a FINE.
        $this->assertSame('BPI', $extraction->bank_name);

        // A linha fica para a auditoria, mas sai da lista de trabalho: o
        // detalhe do processo não pode continuar a mostrar a FINE (com um link
        // para bytes que já não existem) depois do expurgo.
        $staff = User::factory()->create();
        $staff->assignRole('CEO');
        $this->actingAs($staff)
            ->get("/processos/detalhe/{$proposal->id}")
            ->assertInertia(fn ($page) => $page->where('bankFines', []));
    }

    public function test_withdrawal_deletes_the_gcs_draft_note_to_the_banks(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();

        BankSendDraft::create([
            'proposal_id'  => $proposal->id,
            'note'         => 'Boa tarde, a Joana Martins (NIF 245678913) está em processo de divórcio '
                . 'e o vencimento mudou; seguem os recibos atualizados.',
            'recipients'   => [['bank_name' => 'BPI', 'email' => 'gestor@bpi-teste.pt']],
            'document_ids' => [1, 2],
            'updated_by'   => $proposal->creator_id,
        ]);

        $result = RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));
        $this->assertSame(RgpdConsentWithdrawalService::RESULT_OK, $result);

        // Um rascunho é algo que nunca aconteceu: não tem valor de auditoria,
        // e o registo do que FOI enviado vive noutras tabelas (essas ficam).
        $this->assertSame(
            0,
            BankSendDraft::where('proposal_id', $proposal->id)->count(),
            'o rascunho da nota aos bancos não pode sobreviver à retirada de consentimento',
        );
    }

    /**
     * LF-1712 — as entradas de agenda do processo (o título é escrito pela
     * equipa e pode nomear o cliente) saem com a retirada; as de outros
     * registos ficam.
     */
    public function test_withdrawal_deletes_the_agenda_entries_of_the_process_only(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        $owner = $proposal->creator_id;
        $base = ['owner_user_id' => $owner, 'type' => 'reuniao', 'starts_at' => now(), 'source' => 'manual', 'status' => 'confirmada'];
        \App\Models\AgendaEntry::create($base + ['title' => 'Reunião com a Joana Martins', 'subject_type' => 'processo', 'subject_id' => $proposal->id]);
        $otherProcess = \App\Models\AgendaEntry::create($base + ['title' => 'Outro processo', 'subject_type' => 'processo', 'subject_id' => $proposal->id + 1000]);
        $sameIdLead = \App\Models\AgendaEntry::create($base + ['title' => 'Lead com o mesmo id', 'subject_type' => 'lead', 'subject_id' => $proposal->id]);

        $result = RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));
        $this->assertSame(RgpdConsentWithdrawalService::RESULT_OK, $result);

        $this->assertEqualsCanonicalizing(
            [$otherProcess->id, $sameIdLead->id],
            \App\Models\AgendaEntry::pluck('id')->all(),
            'as entradas de agenda do processo não podem sobreviver à retirada de consentimento',
        );
    }

    /**
     * LF-1712 (t44 a2 on #1540) — a lead que originou o processo é anonimizada
     * na retirada; as entradas de agenda dessa lead (o título pode nomear a
     * pessoa) saem também. As de uma lead de outro processo ficam.
     */
    public function test_withdrawal_deletes_the_agenda_entries_of_the_originating_lead(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        [$neighbour] = $this->makeConsentedProcess();
        $lead = \App\Models\Lead::create(['source' => 'simulador_credito', 'name' => 'Joana Martins', 'email' => 'joana@teste.pt', 'interest' => 'financiamento', 'proposal_id' => $proposal->id]);
        $other = \App\Models\Lead::create(['source' => 'simulador_credito', 'name' => 'Rui Costa', 'email' => 'rui@teste.pt', 'interest' => 'financiamento', 'proposal_id' => $neighbour->id]);
        $base = ['owner_user_id' => $proposal->creator_id, 'type' => 'chamada', 'starts_at' => now(), 'source' => 'manual', 'status' => 'confirmada'];
        \App\Models\AgendaEntry::create($base + ['title' => 'Ligar à Joana Martins', 'subject_type' => 'lead', 'subject_id' => $lead->id]);
        $kept = \App\Models\AgendaEntry::create($base + ['title' => 'Ligar ao Rui Costa', 'subject_type' => 'lead', 'subject_id' => $other->id]);

        $result = RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));
        $this->assertSame(RgpdConsentWithdrawalService::RESULT_OK, $result);

        $this->assertSame([$kept->id], \App\Models\AgendaEntry::pluck('id')->all(),
            'as entradas de agenda da lead que originou o processo não podem sobreviver à retirada');
    }

    /**
     * `scheduled_bank_sends.attachments` guarda [{path, name, mime}] dos
     * ficheiros anexados — o `name` é o nome do ficheiro do cliente e o `path`
     * aponta para bytes que o purgeBankEmailAttachments() já apagou. A linha
     * pendente já era limpa; a que foi enviada mantinha a lista.
     */
    public function test_withdrawal_drops_the_attachment_list_of_a_send_that_already_went_out(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();

        $sent = ScheduledBankSend::create([
            'proposal_id'  => $proposal->id,
            'note'         => 'Seguem os documentos da Joana Martins.',
            'subject'      => '[LF-9001] Joana Martins (NIF 245678913) — Documentação',
            'recipients'   => [['bank_name' => 'BPI', 'email' => 'gestor@bpi-teste.pt']],
            'document_ids' => [1],
            'attachments'  => [[
                'path' => "bank-attachments/{$proposal->id}/cc-joana-martins.pdf",
                'name' => 'CC Joana Martins.pdf',
                'mime' => 'application/pdf',
            ]],
            'scheduled_at' => now()->subHour(),
            'status'       => 'sent',
            'sent_at'      => now()->subHour(),
            'created_by'   => $proposal->creator_id,
        ]);

        RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));

        $sent->refresh();
        $this->assertNull($sent->attachments, 'os nomes dos ficheiros do cliente não podem sobreviver');
        // O esqueleto de auditoria fica: que foi enviado, quando.
        $this->assertSame('sent', $sent->status);
        $this->assertNotNull($sent->sent_at);
    }

    /**
     * O expurgo é por processo. A FINE (e o rascunho) de outra equipa, noutro
     * processo, saem intactos — sem o `where`, este teste apanha-o.
     */
    public function test_the_purge_does_not_reach_another_processs_fine_or_draft(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        // Âncora positiva: a FINE e o rascunho do PRÓPRIO processo têm de sair,
        // senão um withdraw() que regressasse cedo deixava tudo o resto verde.
        $ownFine = $this->plantSubmittedFine($proposal);
        BankSendDraft::create([
            'proposal_id' => $proposal->id,
            'note'        => 'Nota sobre a Joana Martins',
            'recipients'  => [],
        ]);

        $foreign = $this->foreignCreditProposal();
        $foreignFine = BankFine::create([
            'proposal_id'   => $foreign->id,
            'bank_name'     => 'Santander',
            'scenario_type' => 'fixa',
            'path'          => "fines/{$foreign->id}/fine-outra-equipa.pdf",
            'original_name' => self::FOREIGN_DOC_NAME,
            'size'          => 2048,
        ]);
        Storage::disk('private')->put($foreignFine->path, '%PDF-1.4 outra equipa');
        $foreignDraft = BankSendDraft::create([
            'proposal_id' => $foreign->id,
            'note'        => 'Nota da outra equipa',
            'recipients'  => [],
        ]);

        $this->assertSame(
            RgpdConsentWithdrawalService::RESULT_OK,
            RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST')),
        );
        $this->assertNotNull($ownFine->fresh()->purged_at);
        $this->assertSame(0, BankSendDraft::where('proposal_id', $proposal->id)->count());

        $foreignFine->refresh();
        $this->assertNull($foreignFine->purged_at);
        $this->assertSame(self::FOREIGN_DOC_NAME, $foreignFine->original_name);
        Storage::disk('private')->assertExists($foreignFine->path);
        $this->assertSame('Nota da outra equipa', $foreignDraft->fresh()->note);
    }

    /**
     * Idempotência. O segundo titular retira o consentimento depois do
     * primeiro: o expurgo corre uma segunda vez sobre um processo já expurgado
     * — sem rebentar, e sem voltar a carimbar um `purged_at` que já existe (o
     * carimbo tem de continuar a datar o expurgo real, como em purgeDocuments).
     */
    public function test_a_second_withdrawal_on_the_same_process_is_a_no_op(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        $fine = $this->plantSubmittedFine($proposal);
        $extraction = $this->plantAnalysedFine($proposal);

        $coHolder = new ProposalRgpdConsent();
        $coHolder->forceFill([
            'proposal_id'  => $proposal->id,
            'client_name'  => 'Rui Martins',
            'client_email' => 'rui@teste.pt',
            'client_nif'   => '245678914',
            'token'        => bin2hex(random_bytes(16)),
            'sent_at'      => now()->subDay(),
            'signed_at'    => now()->subHours(3),
        ])->save();

        RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));

        $firstStamp = $fine->fresh()->purged_at;
        $firstExtractionStamp = $extraction->fresh()->purged_at;
        $this->assertNotNull($firstStamp);

        $this->travel(1)->hours();
        // anonymiseAllConsents() apagou o NIF de TODOS os consentimentos do
        // processo, incluindo o deste titular — sem o repor, a segunda
        // retirada parava no confronto de NIF e nunca chegava ao expurgo, que
        // é justamente o que este teste quer correr uma segunda vez.
        ProposalRgpdConsent::where('id', $coHolder->id)->update(['client_nif' => '245678914', 'client_name' => 'Titular Dois']);
        $second = RgpdConsentWithdrawalService::withdraw($coHolder->fresh(), '245678914', Request::create('/', 'POST'));
        $this->assertSame(RgpdConsentWithdrawalService::RESULT_OK, $second);

        $this->assertEquals(
            $firstStamp,
            $fine->fresh()->purged_at,
            'o carimbo tem de datar o expurgo real, não a última passagem',
        );
        $this->assertEquals($firstExtractionStamp, $extraction->fresh()->purged_at);
        $this->assertNull($fine->fresh()->path);
        $this->assertSame(0, BankSendDraft::where('proposal_id', $proposal->id)->count());

        // E a mesma retirada, repetida no MESMO consentimento, para antes de
        // tocar em seja no que for.
        $this->assertSame(
            RgpdConsentWithdrawalService::RESULT_ALREADY_WITHDRAWN,
            RgpdConsentWithdrawalService::withdraw($consent->fresh(), '245678913', Request::create('/', 'POST')),
        );
    }

    /**
     * O expurgo corre dentro da transação: se um passo posterior falhar, a
     * linha da FINE e o rascunho voltam ao estado anterior em vez de ficarem
     * meio expurgados. (Os bytes já apagados não voltam — apagar ficheiros não
     * é transacional, e isso já é verdade para purgeDocuments().)
     */
    public function test_a_primary_recording_failure_does_not_start_the_fine_purge(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        $fine = $this->plantSubmittedFine($proposal);
        BankSendDraft::create([
            'proposal_id' => $proposal->id,
            'note'        => 'Rascunho com o nome da Joana Martins',
            'recipients'  => [],
        ]);

        // Sem o estado "Recusado RGPD" o último passo da transação escreve um
        // histórico com proposal_status_id NULL e rebenta.
        ProposalStatus::where('slug', 'funding-rgpd-rejected')->delete();

        $threw = false;
        try {
            RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));
        } catch (\Throwable $e) {
            $threw = true;
        }
        $this->assertTrue($threw, 'a falha do último passo tem de propagar, não ser engolida');

        $fine->refresh();
        $this->assertNull($fine->purged_at, 'a transação abortada não pode deixar a linha meio expurgada');
        $this->assertNotNull($fine->path);
        $this->assertSame(1, BankSendDraft::where('proposal_id', $proposal->id)->count());
        $this->assertNull($consent->fresh()->rejected_at);

        // No bytes are erased until the withdrawal and its recovery intent are recorded.
        Storage::disk('private')->assertExists($fine->path);
        $this->assertDatabaseMissing('rgpd_withdrawal_erasures', ['proposal_id' => $proposal->id]);

        $staff = User::factory()->create();
        $staff->assignRole('CEO');
        $this->actingAs($staff)
            ->get(route('process.fines.view', ['id' => $proposal->id, 'fineId' => $fine->id]))
            ->assertOk();
    }

    /**
     * O raio de ação do "apagar por diretoria" — a afirmação mais forte deste
     * PR e a mais arriscada. `fines/{proposal_id}` é um PREFIXO do nome da
     * pasta de outro processo (o 7 e o 79), é um SUFIXO da de um terceiro (o 7
     * e o 97), e a raiz `fines/` também tem ficheiros à solta: o
     * `fines:move-to-private` põe lá os órfãos em quarentena. Apagar por
     * diretoria não pode virar apagar por prefixo, nem levar a raiz.
     */
    public function test_the_directory_delete_takes_this_process_and_nothing_next_door(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        $fine = $this->plantSubmittedFine($proposal);
        Storage::disk('public')->put($fine->path, '%PDF-1.4 cópia legada');

        $neighbours = [
            // A pasta de um processo cujo id COMEÇA pelo id deste.
            "fines/{$proposal->id}9/fine-do-vizinho.pdf",
            // E de um cujo id TERMINA no id deste.
            "fines/9{$proposal->id}/fine-do-outro.pdf",
            // Um ficheiro na raiz de fines/, fora de qualquer processo.
            'fines/orfa-em-quarentena.pdf',
        ];
        foreach ($neighbours as $path) {
            Storage::disk('private')->put($path, '%PDF-1.4 de outro processo');
            Storage::disk('public')->put($path, '%PDF-1.4 de outro processo');
        }

        RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));

        foreach (['private', 'public'] as $disk) {
            Storage::disk($disk)->assertMissing($fine->path);
            foreach ($neighbours as $path) {
                Storage::disk($disk)->assertExists($path);
            }
        }
    }

    /**
     * Between 11/08 and 23/08 "Analisar FINE" stored the PDF under a flat
     * `fine/` folder, and submitAnalysedFine promotes that same path into
     * `bank_fines.path`. The directory delete never sees those files, and the
     * row update clears the only pointer to them — so they have to go first,
     * one by one, and only the ones this process's rows point at.
     */
    public function test_withdrawal_deletes_fines_stored_outside_the_process_directory(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();

        $analysed = $this->plantAnalysedFine($proposal);
        $legacyAnalysed = 'fine/' . bin2hex(random_bytes(8)) . '.pdf';
        Storage::disk('private')->put($legacyAnalysed, '%PDF-1.4 FINE Joana Martins NIF 245678913');
        $analysed->update(['stored_path' => $legacyAnalysed]);

        $fine = $this->plantSubmittedFine($proposal);
        $legacySubmitted = 'fine/' . bin2hex(random_bytes(8)) . '.pdf';
        Storage::disk('private')->put($legacySubmitted, '%PDF-1.4 FINE Joana Martins');
        Storage::disk('public')->put($legacySubmitted, '%PDF-1.4 FINE Joana Martins');
        $fine->update(['path' => $legacySubmitted]);

        // Another client's FINE in the same flat folder, not referenced by
        // any row of this process.
        $otherClient = 'fine/' . bin2hex(random_bytes(8)) . '.pdf';
        Storage::disk('private')->put($otherClient, '%PDF-1.4 outro cliente');

        $this->assertSame(
            RgpdConsentWithdrawalService::RESULT_OK,
            RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST')),
        );

        Storage::disk('private')->assertMissing($legacyAnalysed);
        Storage::disk('private')->assertMissing($legacySubmitted);
        Storage::disk('public')->assertMissing($legacySubmitted);
        Storage::disk('private')->assertExists($otherClient);
        $this->assertNull($analysed->fresh()->stored_path);
        $this->assertNull($fine->fresh()->path);
    }

    /**
     * `fines:move-to-private` moves public FINE files that had no row into
     * `fines-quarantine/{proposal_id}/` on the private disk. They are still
     * this client's FINEs, so the withdrawal takes them — and only this
     * process's folder, not one whose id merely starts with it.
     */
    public function test_withdrawal_deletes_this_processs_quarantined_fines_and_nothing_next_door(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();

        $quarantined = "fines-quarantine/{$proposal->id}/orfa.pdf";
        $neighbour   = "fines-quarantine/{$proposal->id}9/orfa-do-vizinho.pdf";
        Storage::disk('private')->put($quarantined, '%PDF-1.4 FINE Joana Martins');
        Storage::disk('private')->put($neighbour, '%PDF-1.4 outro processo');

        RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));

        Storage::disk('private')->assertMissing($quarantined);
        $this->assertFalse(Storage::disk('private')->exists("fines-quarantine/{$proposal->id}"));
        Storage::disk('private')->assertExists($neighbour);
    }

    /**
     * The client withdraws consent while the model is still reading a FINE the
     * GC just uploaded. The purge clears the extraction row and stamps it; the
     * analysis must not then write the client's name, NIF and rates back onto
     * a row every later purge skips.
     */
    public function test_an_analysis_that_finishes_after_the_withdrawal_writes_nothing_back(): void
    {
        config(['services.fine.enabled' => true]);
        [$proposal, $consent] = $this->makeConsentedProcess();

        $this->mock(FineExtractionService::class, function ($mock) use ($consent) {
            $mock->shouldReceive('extractFromPdf')->once()->andReturnUsing(function () use ($consent) {
                RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));

                return [
                    'extracted'    => ['client_name' => 'Joana Martins', 'client_nif' => '245678913'],
                    'confidence'   => ['client_name' => 0.99],
                    'mapped'       => ['mensalidade' => '712,45 €'],
                    'scenarios'    => [],
                    'raw_response' => '{"nome":"Joana Martins","nif":"245678913"}',
                ];
            });
        });

        $gc = User::factory()->create();
        $gc->assignRole('CreditManager');

        $this->actingAs($gc)->post(
            route('process.analyze-fine', $proposal->id),
            ['fine' => UploadedFile::fake()->create('FINE Joana Martins.pdf', 10, 'application/pdf')],
            ['Accept' => 'application/json'],
        )->assertStatus(422);

        $extraction = FineExtraction::where('proposal_id', $proposal->id)->sole();
        $this->assertNotNull($extraction->purged_at);
        $this->assertNull($extraction->extracted);
        $this->assertNull($extraction->raw_response);
        $this->assertNull($extraction->stored_path);

        $raw = json_encode((array) \Illuminate\Support\Facades\DB::table('fine_extractions')->find($extraction->id));
        $this->assertStringNotContainsString('Joana', $raw);
        $this->assertStringNotContainsString('245678913', $raw);
        $this->assertFalse(Storage::disk('private')->exists("fines/{$proposal->id}"));
    }

    /**
     * O Mapa de Simulações — e com ele a página de escolha do banco que o
     * cliente recebe por link — não pode continuar a oferecer uma FINE
     * expurgada: o ficheiro já não existe e o nome do documento é "Removido".
     *
     * Sem este teste o `whereNull('purged_at')` do SimulationMapService era
     * mutação livre: apagá-lo deixava 66 testes verdes.
     */
    public function test_the_simulation_map_stops_offering_a_purged_fine(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        $fine = $this->plantSubmittedFine($proposal);

        $scenario = ['type' => 'variavel_6m', 'banks' => [['bank_name' => 'BPI']]];

        $this->assertSame(
            ['BPI' => $fine->id],
            \App\Services\SimulationMapService::finesForScenario($proposal, $scenario),
            'antes do expurgo é esta a FINE que o cliente vê na coluna do BPI',
        );

        RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));

        $this->assertSame(
            [],
            \App\Services\SimulationMapService::finesForScenario($proposal->fresh(), $scenario),
            'uma FINE expurgada não pode continuar a ser oferecida ao cliente',
        );
    }

    /**
     * Um expurgo que FALHA a apagar os bytes não pode ser mudo.
     *
     * Os discos locais estão configurados com `throw => false`
     * (config/filesystems.php), por isso um `deleteDirectory` que falha não
     * lança — devolve `false`. Sem olhar para o valor de retorno, a linha ficava
     * carimbada com `purged_at`, a FINE saía da listagem, e o PDF com o nome, o
     * NIF e as taxas do cliente continuava no disco sem uma linha de log.
     */
    public function test_a_disk_that_refuses_to_delete_the_directory_is_logged_as_an_error(): void
    {
        [$proposal] = $this->makeConsentedProcess();
        $this->plantSubmittedFine($proposal);

        $refuses = \Mockery::mock(\Illuminate\Contracts\Filesystem\Filesystem::class)->shouldIgnoreMissing();
        $refuses->shouldReceive('deleteDirectory')->andReturn(false);
        Storage::set('private', $refuses);

        \Illuminate\Support\Facades\Log::spy();

        \App\Http\Controllers\ProcessManagementController::purgeFines($proposal);

        \Illuminate\Support\Facades\Log::shouldHaveReceived('error')
            ->withArgs(fn ($message, $context = []) => str_contains((string) $message, 'FINEs')
                && ($context['disk'] ?? null) === 'private'
                && ($context['directory'] ?? null) === "fines/{$proposal->id}"
                && ($context['proposal_id'] ?? null) === $proposal->id)
            ->once();
    }

    /**
     * Estado parcial: uma linha de FINE cujo ficheiro já desapareceu (apagado à
     * mão no disco, ou uma linha que sobreviveu a um `deleteFine` interrompido)
     * não pode partir a retirada — a pasta é apagada exista ela ou não, e a
     * linha é carimbada na mesma.
     */
    public function test_a_fine_row_whose_file_is_already_gone_still_gets_purged(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        $fine = $this->plantSubmittedFine($proposal);
        Storage::disk('private')->delete($fine->path);

        $this->assertSame(
            RgpdConsentWithdrawalService::RESULT_OK,
            RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST')),
        );

        $fine->refresh();
        $this->assertNotNull($fine->purged_at);
        $this->assertNull($fine->path);
    }

    /** Um processo sem FINEs nem rascunho não pode partir a retirada. */
    public function test_withdrawal_still_succeeds_with_no_fines_and_no_draft(): void
    {
        [, $consent] = $this->makeConsentedProcess();

        $this->assertSame(
            RgpdConsentWithdrawalService::RESULT_OK,
            RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST')),
        );
    }

    private function plantSubmittedFine(Proposal $proposal): BankFine
    {
        $path = "fines/{$proposal->id}/" . bin2hex(random_bytes(8)) . '.pdf';
        Storage::disk('private')->put($path, '%PDF-1.4 FINE Joana Martins NIF 245678913 187500 EUR');

        return BankFine::create([
            'proposal_id'   => $proposal->id,
            'bank_name'     => 'BPI',
            'scenario_type' => 'variavel_6m',
            'path'          => $path,
            'original_name' => 'FINE BPI - Joana Martins.pdf',
            'size'          => 51200,
        ]);
    }

    /**
     * Uma FINE que a GC só analisou (nunca submetida): o PDF fica na mesma
     * pasta e a extração guarda o que o modelo leu — nome, NIF, montante,
     * prazo e taxas.
     */
    private function plantAnalysedFine(Proposal $proposal): FineExtraction
    {
        $path = "fines/{$proposal->id}/" . bin2hex(random_bytes(8)) . '.pdf';
        Storage::disk('private')->put($path, '%PDF-1.4 FINE analisada');

        return FineExtraction::create([
            'proposal_id'       => $proposal->id,
            'scenario_index'    => 0,
            'bank_name'         => 'BPI',
            'original_filename' => 'FINE Joana Martins.pdf',
            'stored_path'       => $path,
            'status'            => 'completed',
            'extracted'         => [
                'client_name'   => 'Joana Martins',
                'client_nif'    => '245678913',
                'loan_amount'   => 187500,
                'term_months'   => 420,
                'spread'        => 0.9,
            ],
            'confidence'        => ['client_name' => 0.98, 'loan_amount' => 0.93],
            'mapped'            => ['mensalidade' => '712,45 €', 'duracao' => '35 anos'],
            'scenarios'         => [['type' => 'variavel_6m', 'client_name' => 'Joana Martins']],
            'raw_response'      => '{"nome":"Joana Martins","nif":"245678913","capital":187500}',
            'error_message'     => 'pdftotext falhou em FINE Joana Martins.pdf',
        ]);
    }

    /** @return array{0: Proposal, 1: ProposalRgpdConsent} */
    private function makeConsentedProcess(): array
    {
        foreach ([
            ['funding-pending-validation', 'Pendente de Validação'],
            ['funding-rgpd-rejected', 'Recusado RGPD'],
        ] as [$slug, $name]) {
            if (!ProposalStatus::where('slug', $slug)->exists()) {
                (new ProposalStatus())->forceFill([
                    'slug'               => $slug,
                    'name'               => $name,
                    'business_sector_id' => 2,
                ])->save();
            }
        }

        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();

        $creator = User::factory()->create();
        $creator->assignRole('CreditManager');

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $creator->id,
            'stage'              => 'Simulação banco',
            'priority'           => 'media',
            'number'             => '9001',
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Habitação',
            'requested_capital' => 187500,
        ]);

        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'Joana Martins',
            'email'               => 'joana@teste.pt',
            'phone_number'        => '912345678',
            'first_holder'        => true,
        ]);
        $holder->save();

        $consent = new ProposalRgpdConsent();
        $consent->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_name'       => 'Joana Martins',
            'client_email'      => 'joana@teste.pt',
            'client_nif'        => '245678913',
            'token'             => bin2hex(random_bytes(16)),
            'sent_at'           => now()->subDay(),
            'signed_at'         => now()->subHours(2),
        ])->save();

        return [$proposal->fresh(), $consent->fresh()];
    }
}

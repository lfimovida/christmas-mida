<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\Lead;
use App\Models\MidaConversation;
use App\Models\Proposal;
use App\Models\ProposalClientReport;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * O que a retirada de consentimento ainda deixava para trás depois do #291.
 *
 *  - LF-1158: o texto do relatório ao cliente (`body`, `ai_draft` e a
 *    recomendação que o acompanha), as notas do processo em
 *    `funding_proposals.notes`, e a lead que originou o processo — com a sua
 *    linha do tempo e o pedido do site imobiliário de onde veio.
 *  - LF-100199: as conversas da Mida que leram o processo (a resposta repete as
 *    notas) e, com o alargamento do inventário a colunas de texto livre, a
 *    justificação de rejeição de cada documento e a nota da última devolução
 *    da documentação ao cliente.
 */
class RgpdPurgeGapsTest extends TestCase
{
    use RefreshDatabase;

    private const NIF = '245678913';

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

    public function test_withdrawal_purges_the_client_report_text(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        [$neighbour] = $this->makeConsentedProcess('LFS.09.902');

        $report = ProposalClientReport::create([
            'proposal_id'             => $proposal->id,
            'body'                    => 'Cara Joana Martins, dada a sua situação de desemprego desde março…',
            'ai_draft'                => 'Proposta de relatório para Joana Martins (NIF 245678913): a CGD…',
            'ai_draft_generated_at'   => now()->subDay(),
            'ai_draft_model'          => 'gpt-4o',
            'ai_draft_recommendation' => ['bank' => 'CGD', 'monthly_total' => 712.45, 'rule' => 'mais_barato'],
            'status'                  => 'sent',
            'sent_at'                 => now()->subHours(3),
        ]);
        $untouched = ProposalClientReport::create([
            'proposal_id' => $neighbour->id,
            'body'        => 'Relatório de outro cliente.',
            'status'      => 'draft',
        ]);

        $this->withdraw($consent);

        $report->refresh();
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $report->body);
        $this->assertNull($report->ai_draft);
        $this->assertNull($report->ai_draft_recommendation);
        $this->assertNotNull($report->purged_at, 'o relatório tem de ficar marcado como expurgado');

        // O esqueleto de auditoria fica: que houve relatório, que foi enviado, quando.
        $this->assertSame('sent', $report->status);
        $this->assertNotNull($report->sent_at);
        $this->assertSame('gpt-4o', $report->ai_draft_model);

        $raw = json_encode((array) DB::table('proposal_client_reports')->find($report->id));
        $this->assertStringNotContainsString('Joana', $raw);
        $this->assertStringNotContainsString(self::NIF, $raw);
        $this->assertStringNotContainsString('712.45', $raw);

        $this->assertSame('Relatório de outro cliente.', $untouched->fresh()->body);
        $this->assertNull($untouched->fresh()->purged_at);
    }

    /** O 2.º titular a retirar depois do 1.º não volta a carimbar o expurgo do relatório. */
    public function test_a_second_pass_does_not_restamp_the_purged_report(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        $report = ProposalClientReport::create(['proposal_id' => $proposal->id, 'body' => 'Joana Martins', 'status' => 'draft']);

        $this->withdraw($consent);
        $stamp = $report->fresh()->purged_at;
        $this->assertNotNull($stamp);

        $this->travel(2)->days();
        $method = new \ReflectionMethod(RgpdConsentWithdrawalService::class, 'purgeClientReport');
        $method->invoke(null, $proposal->fresh());

        $this->assertTrue($stamp->equalTo($report->fresh()->purged_at));
    }

    public function test_withdrawal_replaces_the_free_text_notes_of_the_process(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        [$neighbour] = $this->makeConsentedProcess('LFS.09.902');

        $proposal->proposalDetails()->update(['notes' => 'Joana Martins: divórcio em curso, vencimento reduzido.']);
        $neighbour->proposalDetails()->update(['notes' => 'Nota de outro processo.']);

        $this->withdraw($consent);

        $this->assertSame(
            RgpdConsentWithdrawalService::PURGED_PLACEHOLDER,
            DB::table('funding_proposals')->where('proposal_id', $proposal->id)->value('notes'),
        );
        $this->assertSame(
            'Nota de outro processo.',
            DB::table('funding_proposals')->where('proposal_id', $neighbour->id)->value('notes'),
        );
    }

    /** Sem notas não se inventa um «Removido» onde nunca houve nada. */
    public function test_empty_process_notes_stay_empty(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();

        $this->withdraw($consent);

        $this->assertNull(DB::table('funding_proposals')->where('proposal_id', $proposal->id)->value('notes'));
    }

    /**
     * A lead que deu origem ao processo é a mesma pessoa que retirou o
     * consentimento: nome, email, telefone e notas saem, na lead e no pedido do
     * site imobiliário de onde ela veio. Fica o que é do funil comercial —
     * origem, estado, quem a trabalhou, quando — e a linha do tempo, sem texto.
     */
    public function test_withdrawal_anonymises_the_lead_that_originated_the_process(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        [$neighbour] = $this->makeConsentedProcess('LFS.09.902');

        $inquiryId = $this->plantRealEstateInquiry();
        $lead = Lead::create([
            'source'              => 'imobiliario',
            'name'                => 'Joana Martins',
            'email'               => 'joana@teste.pt',
            'phone'               => '+351 912 345 678',
            'phone_normalized'    => '912345678',
            'interest'            => 'financiamento',
            'status'              => 'ganho',
            'notes'               => 'Quer comprar em Tomar; separada, dois filhos.',
            'real_estate_lead_id' => $inquiryId,
            'proposal_id'         => $proposal->id,
        ]);
        $lead->logActivity('note', null, 'Ligou a Joana: está desempregada desde março.', ['source' => 'manual']);
        $lead->logActivity('converted', null, 'Convertida em proposta LFS.09.901.', ['proposal_id' => $proposal->id]);

        $other = Lead::create([
            'source'      => 'manual',
            'name'        => 'Rui Costa',
            'email'       => 'rui@teste.pt',
            'phone'       => '913000000',
            'interest'    => 'financiamento',
            'notes'       => 'Outro cliente.',
            'proposal_id' => $neighbour->id,
        ]);
        $other->logActivity('note', null, 'Nota do Rui.');

        $this->withdraw($consent);

        $lead->refresh();
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $lead->name);
        $this->assertNull($lead->email);
        $this->assertNull($lead->phone);
        $this->assertNull($lead->phone_normalized);
        $this->assertNull($lead->notes);
        $this->assertSame('imobiliario', $lead->source);
        $this->assertSame('ganho', $lead->status);
        $this->assertSame($proposal->id, $lead->proposal_id);

        $activities = DB::table('lead_activities')->where('lead_id', $lead->id)->orderBy('id')->get();
        $this->assertCount(2, $activities, 'a linha do tempo fica');
        foreach ($activities as $activity) {
            $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $activity->note);
            $this->assertStringNotContainsString('Joana', (string) $activity->meta);
        }

        $inquiry = DB::table('real_estate_leads')->find($inquiryId);
        $this->assertNull($inquiry->name);
        $this->assertNull($inquiry->email);
        $this->assertNull($inquiry->phone);
        $this->assertNull($inquiry->notes);
        $this->assertNull($inquiry->ip_address);
        $this->assertNull($inquiry->user_agent);

        $other->refresh();
        $this->assertSame('Rui Costa', $other->name);
        $this->assertSame('rui@teste.pt', $other->email);
        $this->assertSame('Nota do Rui.', DB::table('lead_activities')->where('lead_id', $other->id)->value('note'));
    }

    /**
     * Conversas da Mida ligadas ao processo (MidaChatService regista a ligação
     * quando uma ferramenta lê ou escreve o processo): a pergunta e a resposta
     * perdem o texto; o título, quando foi tirado da pergunta, também.
     */
    public function test_withdrawal_purges_the_mida_messages_linked_to_the_process(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        [$neighbour] = $this->makeConsentedProcess('LFS.09.902');
        $staff = User::factory()->create();

        $question = 'Porque é que o processo da cliente está parado?';
        $conversation = MidaConversation::create([
            'user_id' => $staff->id,
            'title'   => \Illuminate\Support\Str::limit($question, 48),
        ]);
        $asked = $conversation->messages()->create(['role' => 'user', 'content' => $question]);
        $answered = $conversation->messages()->create([
            'role'    => 'assistant',
            'content' => 'Última nota: a cliente está desempregada desde março e aguarda o subsídio.',
        ]);
        $unrelated = $conversation->messages()->create(['role' => 'user', 'content' => 'E quantos processos tenho em aberto?']);
        DB::table('mida_message_proposals')->insert([
            ['mida_message_id' => $asked->id, 'proposal_id' => $proposal->id],
            ['mida_message_id' => $answered->id, 'proposal_id' => $proposal->id],
        ]);

        $otherConversation = MidaConversation::create(['user_id' => $staff->id, 'title' => 'Outro processo']);
        $otherMessage = $otherConversation->messages()->create(['role' => 'assistant', 'content' => 'Nota do outro processo.']);
        DB::table('mida_message_proposals')->insert(['mida_message_id' => $otherMessage->id, 'proposal_id' => $neighbour->id]);

        $this->withdraw($consent);

        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $asked->fresh()->content);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $answered->fresh()->content);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $conversation->fresh()->title);
        $this->assertSame('E quantos processos tenho em aberto?', $unrelated->fresh()->content);
        $this->assertSame('Nota do outro processo.', $otherMessage->fresh()->content);
        $this->assertSame('Outro processo', $otherConversation->fresh()->title);
    }

    /**
     * As conversas anteriores a esta ligação não têm por onde ser encontradas a
     * não ser pelo texto: o número do processo, ou o nome completo de um
     * titular. Um primeiro nome sozinho não chega — apanharia outras pessoas.
     */
    public function test_withdrawal_purges_older_mida_messages_that_name_the_process_or_a_holder(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        $staff = User::factory()->create();

        // Um 2.º titular registado só com o primeiro nome: não pode virar termo
        // de pesquisa, senão apagava todas as mensagens que dizem «Joana».
        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $proposal->proposalDetails->id,
            'name'                => 'Joana',
            'email'               => 'joana2@teste.pt',
            'phone_number'        => '913333333',
            'first_holder'        => false,
        ])->save();

        $conversation = MidaConversation::create(['user_id' => $staff->id, 'title' => 'Ponto de situação LFS.09.901']);
        $byNumber = $conversation->messages()->create(['role' => 'assistant', 'content' => 'O processo LFS.09.901 tem a nota: aguarda IRS.']);
        $byName = $conversation->messages()->create(['role' => 'user', 'content' => 'o que falta à joana martins?']);
        $firstNameOnly = $conversation->messages()->create(['role' => 'user', 'content' => 'A Joana da contabilidade ligou.']);
        $otherNumber = $conversation->messages()->create(['role' => 'assistant', 'content' => 'O processo LFS.09.9010 não existe.']);

        $this->withdraw($consent);

        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $byNumber->fresh()->content);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $byName->fresh()->content);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $conversation->fresh()->title);
        $this->assertSame('A Joana da contabilidade ligou.', $firstNameOnly->fresh()->content);
        $this->assertSame('O processo LFS.09.9010 não existe.', $otherNumber->fresh()->content);
    }

    /**
     * Processos antigos com número só de dígitos: «9001» numa conversa é tanto
     * o processo como 9001 €. Sem ligação registada, esse número não serve de
     * pesquisa — só o nome completo do titular.
     */
    public function test_a_digits_only_process_number_is_not_used_to_find_older_mida_messages(): void
    {
        [, $consent] = $this->makeConsentedProcess('9001');
        $staff = User::factory()->create();

        $conversation = MidaConversation::create(['user_id' => $staff->id, 'title' => 'Comissões']);
        $amount = $conversation->messages()->create(['role' => 'assistant', 'content' => 'A comissão de agosto foi 9001 €.']);

        $this->withdraw($consent);

        $this->assertSame('A comissão de agosto foi 9001 €.', $amount->fresh()->content);
    }

    /**
     * Encontrados ao alargar o inventário a colunas de texto livre (LF-100199):
     * a justificação com que a GC rejeita cada documento («CC da Joana
     * caducado») e a nota com que devolve a documentação ao cliente ficavam
     * depois de os ficheiros serem apagados.
     */
    public function test_withdrawal_clears_the_document_review_notes_and_the_docs_rejection_note(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();

        $document = Document::create([
            'proposal_id'   => $proposal->id,
            'name'          => 'CC Joana Martins.pdf',
            'review_status' => 'rejected',
            'review_note'   => 'CC da Joana Martins caducado em 2024.',
        ]);
        DB::table('proposals')->where('id', $proposal->id)->update([
            'docs_last_rejection_at'   => now()->subDay(),
            'docs_last_rejection_note' => 'Joana, falta o IRS de 2025 e o recibo de março.',
        ]);

        $this->withdraw($consent);

        $document->refresh();
        $this->assertNull($document->review_note);
        $this->assertSame('rejected', $document->review_status, 'o facto da revisão fica; o texto sai');

        $row = DB::table('proposals')->find($proposal->id);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $row->docs_last_rejection_note);
        $this->assertNotNull($row->docs_last_rejection_at);
    }

    private function withdraw(ProposalRgpdConsent $consent): void
    {
        $this->assertSame(
            RgpdConsentWithdrawalService::RESULT_OK,
            RgpdConsentWithdrawalService::withdraw($consent, self::NIF, Request::create('/', 'POST')),
        );
    }

    private function plantRealEstateInquiry(): int
    {
        $houseId = DB::table('houses')->insertGetId([
            'listing_type'  => 'buy',
            'location'      => 'Tomar',
            'city'          => 'Tomar',
            'property_type' => 'apartamento',
            'price'         => 180000,
            'bedrooms'      => 2,
            'bathrooms'     => 1,
            'area'          => 90,
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);

        return DB::table('real_estate_leads')->insertGetId([
            'house_id'   => $houseId,
            'name'       => 'Joana Martins',
            'email'      => 'joana@teste.pt',
            'phone'      => '912345678',
            'notes'      => 'Posso visitar ao sábado? Estou a separar-me.',
            'ip_address' => '85.240.1.2',
            'user_agent' => 'Mozilla/5.0',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return array{0: Proposal, 1: ProposalRgpdConsent} */
    private function makeConsentedProcess(string $number = 'LFS.09.901'): array
    {
        foreach ([
            ['funding-pending-validation', 'Pendente de Validação'],
            ['funding-rgpd-rejected', 'Recusado RGPD'],
        ] as [$slug, $name]) {
            if (! ProposalStatus::where('slug', $slug)->exists()) {
                (new ProposalStatus())->forceFill([
                    'slug'               => $slug,
                    'name'               => $name,
                    'business_sector_id' => 2,
                ])->save();
            }
        }

        $creator = User::factory()->create();
        $creator->assignRole('CreditManager');

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => ProposalStatus::where('slug', 'funding-pending-validation')->value('id'),
            'creator_id'         => $creator->id,
            'stage'              => 'Simulação banco',
            'priority'           => 'media',
            'number'             => $number,
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Habitação',
            'requested_capital' => 187500,
        ]);

        $isMain = $number !== 'LFS.09.902';
        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => $isMain ? 'Joana Martins' : 'Rui Costa',
            'email'               => $isMain ? 'joana@teste.pt' : 'rui@teste.pt',
            'phone_number'        => '912345678',
            'first_holder'        => true,
        ]);
        $holder->save();

        $consent = new ProposalRgpdConsent();
        $consent->forceFill([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_name'       => $holder->name,
            'client_email'      => $holder->email,
            'client_nif'        => self::NIF,
            'token'             => bin2hex(random_bytes(16)),
            'sent_at'           => now()->subDay(),
            'signed_at'         => now()->subHours(2),
        ])->save();

        return [$proposal->fresh(), $consent->fresh()];
    }
}

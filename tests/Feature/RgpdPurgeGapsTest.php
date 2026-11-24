<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\Lead;
use App\Models\LeadCreditSimulation;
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

    public function test_withdrawal_erases_free_form_scenario_fingerprints_only_for_its_process(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        [$neighbour] = $this->makeConsentedProcess('LFS.09.902');
        foreach ([$proposal, $neighbour] as $process) {
            DB::table('proposals')->where('id', $process->id)->update([
                'bank_choice_scenario_fingerprint' => 'name:Joana Martins - casa',
                'bank_selected_scenario_fingerprint' => 'name:Joana Martins - obras',
            ]);
        }
        $this->withdraw($consent);
        $row = DB::table('proposals')->find($proposal->id);
        $this->assertNull($row->bank_choice_scenario_fingerprint);
        $this->assertNull($row->bank_selected_scenario_fingerprint);
        $other = DB::table('proposals')->find($neighbour->id);
        $this->assertSame('name:Joana Martins - casa', $other->bank_choice_scenario_fingerprint);
        $this->assertSame('name:Joana Martins - obras', $other->bank_selected_scenario_fingerprint);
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
     * Cada submissão do Simulador de Crédito escreve no `meta` da linha do tempo
     * as datas de nascimento e os contactos que a pessoa deu nessa submissão
     * (CreditSimulatorController::logSimulation), e o Centro de Leads mostra-os.
     * Essas chaves saem; o resto do meta (o funil) fica. Revisão do #309, 28/09.
     */
    public function test_withdrawal_strips_the_personal_keys_from_the_simulation_timeline(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        [$neighbour] = $this->makeConsentedProcess('LFS.09.902');

        $simulationMeta = fn (string $birth, string $contact) => [
            'source'             => 'simulador_credito',
            'submission'         => 2,
            'submitted_contacts' => [$contact],
            'loan_amount'        => 187500.0,
            'term_years'         => 35,
            'birth_date_1'       => $birth,
            'birth_date_2'       => '1987-02-11',
        ];

        $lead = Lead::create(['source' => 'simulador_credito', 'name' => 'Joana Martins', 'email' => 'joana@teste.pt', 'interest' => 'financiamento', 'proposal_id' => $proposal->id]);
        $lead->logActivity('simulation', null, 'Nova simulação', $simulationMeta('1985-03-14', 'joana.outra@teste.pt'));

        $other = Lead::create(['source' => 'simulador_credito', 'name' => 'Rui Costa', 'email' => 'rui@teste.pt', 'interest' => 'financiamento', 'proposal_id' => $neighbour->id]);
        $other->logActivity('simulation', null, 'Nova simulação', $simulationMeta('1979-11-02', 'rui.outro@teste.pt'));

        $this->withdraw($consent);

        $meta = json_decode(DB::table('lead_activities')->where('lead_id', $lead->id)->where('event', 'simulation')->value('meta'), true);
        // Âncora: o funil fica.
        $this->assertSame(187500, (int) $meta['loan_amount']);
        $this->assertSame(35, $meta['term_years']);
        $this->assertSame('simulador_credito', $meta['source']);
        // Lista escrita aqui, não a constante do serviço: um teste que lê a
        // constante do código afirma-se a si próprio.
        foreach (['birth_date_1', 'birth_date_2', 'submitted_contacts'] as $key) {
            $this->assertArrayNotHasKey($key, $meta);
        }

        // A lead de outro processo não é tocada.
        $otherMeta = json_decode(DB::table('lead_activities')->where('lead_id', $other->id)->where('event', 'simulation')->value('meta'), true);
        $this->assertSame('1979-11-02', $otherMeta['birth_date_1']);
        $this->assertSame(['rui.outro@teste.pt'], $otherMeta['submitted_contacts']);
    }

    /**
     * Revisão de varredura do #309 (28/09): o que ficava à volta da lead de
     * origem. Os alertas internos sobre a lead (e sobre as simulações de seguro
     * dela) guardam o nome, o email e o telefone e apontam para a Lead ou a
     * Simulation — não para o processo; as simulações ligadas guardam email,
     * telefone e NIF; o consentimento de marketing pode estar registado contra a
     * Lead. Tudo isto sai; o equivalente de outro processo fica.
     */
    public function test_withdrawal_reaches_the_notifications_simulations_and_marketing_consent_of_the_originating_lead(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        [$neighbour] = $this->makeConsentedProcess('LFS.09.902');

        $lead = Lead::create(['source' => 'simulador_credito', 'name' => 'Joana Martins', 'email' => 'joana.lead@teste.pt', 'interest' => 'financiamento', 'proposal_id' => $proposal->id]);
        $other = Lead::create(['source' => 'simulador_credito', 'name' => 'Rui Costa', 'email' => 'rui.lead@teste.pt', 'interest' => 'financiamento', 'proposal_id' => $neighbour->id]);

        $simulation = fn (Lead $l, string $email) => DB::table('simulations')->insertGetId([
            'simulation_type' => 'health', 'email' => $email, 'phone' => '912345678', 'lead_id' => $l->id,
            'form_data' => json_encode(['nif' => '245678913', 'name' => $l->name]), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $ownSimulation = $simulation($lead, 'joana.lead@teste.pt');
        $otherSimulation = $simulation($other, 'rui.lead@teste.pt');

        $notification = fn (string $type, ?string $model, ?int $modelId, array $data) => DB::table('notifications')->insertGetId([
            'id' => $uuid = (string) \Illuminate\Support\Str::uuid(), 'type' => 'App\\Notifications\\Teste',
            'notifiable_type' => User::class, 'notifiable_id' => $proposal->creator_id,
            'data' => json_encode(['type' => $type, 'data' => $data, 'related_model_type' => $model, 'related_model_id' => $modelId]),
            'created_at' => now(), 'updated_at' => now(),
        ]) ?: $uuid;
        $ids = [
            'processo'   => $notification('funding_rgpd_signed', Proposal::class, $proposal->id, ['client_name' => 'Joana Martins']),
            'payload'    => $notification('process_note_added', null, null, ['proposal_id' => $proposal->id, 'client_name' => 'Joana Martins']),
            'lead'       => $notification('new_credit_simulation_lead', (new Lead())->getMorphClass(), $lead->id, ['lead_name' => 'Joana Martins', 'lead_email' => 'joana.lead@teste.pt']),
            'simulacao'  => $notification('simulation_contact_request', (new \App\Models\Simulation())->getMorphClass(), $ownSimulation, ['email' => 'joana.lead@teste.pt']),
        ];
        $kept = [
            $notification('new_credit_simulation_lead', (new Lead())->getMorphClass(), $other->id, ['lead_name' => 'Rui Costa']),
            $notification('simulation_contact_request', (new \App\Models\Simulation())->getMorphClass(), $otherSimulation, ['email' => 'rui.lead@teste.pt']),
            $notification('funding_rgpd_signed', Proposal::class, $neighbour->id, ['client_name' => 'Rui Costa']),
        ];

        \App\Models\MarketingConsent::query()->insert([
            ['email' => 'outro.email@teste.pt', 'name' => 'Joana Martins', 'source' => 'simulador_credito', 'consent_text' => 'Aceito receber comunicações.', 'consentable_type' => (new Lead())->getMorphClass(), 'consentable_id' => $lead->id, 'created_at' => now(), 'updated_at' => now()],
            ['email' => 'rui.outro@teste.pt', 'name' => 'Rui Costa', 'source' => 'simulador_credito', 'consent_text' => 'Aceito receber comunicações.', 'consentable_type' => (new Lead())->getMorphClass(), 'consentable_id' => $other->id, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->withdraw($consent);

        // Âncora: o equivalente do outro processo fica todo.
        $this->assertSame(3, DB::table('notifications')->whereIn('id', $kept)->count());
        $this->assertTrue(DB::table('simulations')->where('id', $otherSimulation)->exists());
        $this->assertSame(1, \App\Models\MarketingConsent::where('email', 'rui.outro@teste.pt')->count());

        foreach ($ids as $shape => $id) {
            $this->assertFalse(DB::table('notifications')->where('id', $id)->exists(), "a notificação ({$shape}) sobreviveu à retirada");
        }
        $this->assertFalse(DB::table('simulations')->where('id', $ownSimulation)->exists());
        $this->assertSame(0, \App\Models\MarketingConsent::where('email', 'outro.email@teste.pt')->count());
    }

    /**
     * A memória da Mida recusa identificadores, mas não um nome solto. A que
     * cita o número do processo sai em qualquer utilizador; a que cita o nome
     * completo do titular sai nas memórias de quem teve conversas do processo;
     * a de um homónimo noutro utilizador fica.
     */
    /** LF-100637 — a simulation left off the lead by an unproven contact goes too. */
    public function test_withdrawal_reaches_the_simulations_left_off_the_originating_lead(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        $lead = Lead::create([
            'source' => 'centro_lf', 'name' => 'Cliente', 'email' => 'cliente-lf100637@invalid.example',
            'phone' => '911111112', 'interest' => 'financiamento', 'status' => 'ganho', 'proposal_id' => $proposal->id,
        ]);
        $insert = fn (array $attributes) => DB::table('simulations')->insertGetId($attributes + [
            'simulation_type' => 'health', 'is_public' => true, 'form_data' => json_encode(['nif' => '245678913']), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $unconfirmed = $insert(['email' => 'outro-lf100637@invalid.example', 'unconfirmed_lead_id' => $lead->id]);
        // Same contacts, nothing ties it to her lead.
        $untied = $insert(['email' => 'cliente-lf100637@invalid.example', 'phone' => '911111112']);

        $this->withdraw($consent);

        $this->assertNull(DB::table('simulations')->find($unconfirmed));
        $this->assertNotNull(DB::table('simulations')->find($untied));
        $this->assertNull($lead->fresh()->email);
    }

    public function test_withdrawal_deletes_the_mida_memories_about_the_process(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        $gc = User::factory()->create();
        $stranger = User::factory()->create();

        $conversation = MidaConversation::create(['user_id' => $gc->id, 'title' => 'Processo LFS.09.901']);
        $conversation->messages()->create(['role' => 'user', 'content' => 'Resume o processo LFS.09.901']);

        $now = now();
        $memory = fn (int $userId, string $key, string $value) => DB::table('mida_memories')->insertGetId([
            'user_id' => $userId, 'key' => $key, 'value' => $value, 'source' => 'stated', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $byName = $memory($gc->id, 'cliente_joana', 'A Joana Martins prefere contacto de manhã.');
        $byNumber = $memory($stranger->id, 'processo_urgente', 'O LFS.09.901 é prioritário esta semana.');
        $keptPreference = $memory($gc->id, 'tratamento', 'Trata-me por tu.');
        $namesake = $memory($stranger->id, 'formanda', 'A Joana Martins da academia começa em outubro.');

        $this->withdraw($consent);

        // Âncora: as memórias que não falam deste processo ficam.
        $this->assertSame('Trata-me por tu.', DB::table('mida_memories')->where('id', $keptPreference)->value('value'));
        $this->assertSame('A Joana Martins da academia começa em outubro.', DB::table('mida_memories')->where('id', $namesake)->value('value'));
        $this->assertFalse(DB::table('mida_memories')->where('id', $byName)->exists());
        $this->assertFalse(DB::table('mida_memories')->where('id', $byNumber)->exists());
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
        $staff->assignRole('CEO'); // The unaffected history must be read by an authorized owner.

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
        $this->assertSame('E quantos processos tenho em aberto?', $unrelated->fresh()->getRawOriginal('content'));
        $this->assertSame('Removido', $unrelated->fresh()->content, 'Retained opaque bytes remain quarantined.');
        $this->assertSame('Nota do outro processo.', $otherMessage->fresh()->content);
        $this->assertSame('Outro processo', $otherConversation->fresh()->getRawOriginal('title'));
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
        $this->assertSame('A Joana da contabilidade ligou.', $firstNameOnly->fresh()->getRawOriginal('content'));
        $this->assertSame('O processo LFS.09.9010 não existe.', $otherNumber->fresh()->getRawOriginal('content'));
        $this->assertSame('Removido', $firstNameOnly->fresh()->content);
        $this->assertSame('Removido', $otherNumber->fresh()->content);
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

        $this->assertSame('A comissão de agosto foi 9001 €.', $amount->fresh()->getRawOriginal('content'));
        $this->assertSame('Removido', $amount->fresh()->content);
    }

    /**
     * A1-M1 — a base de dados ignora acentos (collation `_ci`) e a expressão
     * regular não ignorava: o filtro em PHP deitava fora linhas que o SQL tinha
     * apanhado bem, e um nome escrito sem acentos — o caso normal numa caixa de
     * chat — sobrevivia. Idem para espaços a mais ou uma quebra de linha.
     */
    public function test_the_mida_name_match_ignores_accents_and_spacing(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess('LFS.09.903', 'João Gonçalves');
        $staff = User::factory()->create();

        $conversation = MidaConversation::create(['user_id' => $staff->id, 'title' => 'Processo LFS.09.903']);
        $accented = $conversation->messages()->create(['role' => 'user', 'content' => 'O que falta ao João Gonçalves?']);
        $plain = $conversation->messages()->create(['role' => 'user', 'content' => 'O que falta ao Joao Goncalves?']);
        $shouting = $conversation->messages()->create(['role' => 'user', 'content' => 'JOAO GONCALVES ligou hoje.']);
        $broken = $conversation->messages()->create(['role' => 'assistant', 'content' => "Falei com o João\nGonçalves esta manhã."]);

        $this->withdraw($consent, '245678913');

        foreach ([$accented, $plain, $shouting, $broken] as $message) {
            $this->assertSame(
                RgpdConsentWithdrawalService::PURGED_PLACEHOLDER,
                $message->fresh()->content,
                'o nome escrito de outra maneira é o mesmo nome',
            );
        }
    }

    /**
     * A1-M2 — o nome sozinho não pode varrer o sistema: há homónimos. Só conta
     * dentro de conversas que já sabemos serem deste processo (com ligação
     * registada ou onde o número aparece).
     */
    public function test_a_namesake_conversation_elsewhere_is_left_alone(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        $staff = User::factory()->create();

        // Conversa DESTE processo: o número aparece, por isso o nome conta aqui.
        $ours = MidaConversation::create(['user_id' => $staff->id, 'title' => 'Processo LFS.09.901']);
        $inScope = $ours->messages()->create(['role' => 'assistant', 'content' => 'No processo LFS.09.901 falta o IRS.']);
        $nameInScope = $ours->messages()->create(['role' => 'user', 'content' => 'E a Joana Martins já enviou?']);

        // Conversa da Academia sobre OUTRA Joana Martins — uma formanda.
        $theirs = MidaConversation::create(['user_id' => $staff->id, 'title' => 'Recrutamento Joana Martins']);
        $trainee = $theirs->messages()->create(['role' => 'user', 'content' => 'A Joana Martins da academia entregou o contrato?']);
        $consultant = $theirs->messages()->create(['role' => 'assistant', 'content' => 'A consultora Joana Martins tem 4 apólices este mês.']);

        $this->withdraw($consent);

        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $inScope->fresh()->content);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $nameInScope->fresh()->content);

        $this->assertSame('A Joana Martins da academia entregou o contrato?', $trainee->fresh()->getRawOriginal('content'));
        $this->assertSame('A consultora Joana Martins tem 4 apólices este mês.', $consultant->fresh()->getRawOriginal('content'));
        $this->assertSame('Recrutamento Joana Martins', $theirs->fresh()->getRawOriginal('title'), 'o título de uma conversa alheia fica na DB');
        $this->assertSame('Removido', $trainee->fresh()->content);
        $this->assertSame('Removido', $consultant->fresh()->content);
        $this->assertSame('Conversa MIDA', $theirs->fresh()->title);
    }

    /**
     * #286 (LF-1137): a PESSOA da lead vive em `lead_people` (a lead nasce
     * ligada a ela pelo Lead::booted) e a simulação que a trouxe em
     * `lead_credit_simulations`. O expurgo tem de alcançar as duas quando a
     * lead originou o processo — e só essa: a pessoa e a simulação de outra
     * lead ficam como estavam.
     */
    public function test_the_purge_reaches_the_lead_person_and_its_simulation(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        [$neighbour] = $this->makeConsentedProcess('LFS.09.902');

        $lead = Lead::create([
            'source' => Lead::SOURCE_CREDIT_SIMULATOR, 'name' => 'Joana Martins', 'email' => 'joana@teste.pt',
            'phone' => '912345678', 'interest' => 'financiamento', 'proposal_id' => $proposal->id,
        ]);
        $other = Lead::create([
            'source' => Lead::SOURCE_CREDIT_SIMULATOR, 'name' => 'Rui Costa', 'email' => 'rui@teste.pt',
            'phone' => '913000000', 'interest' => 'financiamento', 'proposal_id' => $neighbour->id,
        ]);
        $this->assertNotNull($lead->person_id, 'a lead nova nasce ligada à sua pessoa (Lead::booted)');
        $this->assertNotSame($lead->person_id, $other->person_id);

        foreach ([$lead, $other] as $l) {
            LeadCreditSimulation::create([
                'lead_id' => $l->id, 'loan_amount' => 150000, 'acquisition_value' => 200000,
                'term_years' => 35, 'financing_type' => 'aquisicao',
                'birth_date_1' => '1985-03-14', 'birth_date_2' => '1987-11-02',
            ]);
        }

        $this->withdraw($consent);

        $person = DB::table('lead_people')->find($lead->person_id);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $person->name);
        $this->assertNull($person->email);
        $this->assertNull($person->phone);
        $this->assertNull($person->phone_normalized);

        $simulation = DB::table('lead_credit_simulations')->where('lead_id', $lead->id)->first();
        $this->assertNull($simulation->birth_date_1);
        $this->assertNull($simulation->birth_date_2);
        $this->assertSame(35, (int) $simulation->term_years, 'os números do funil ficam');
        $this->assertSame('aquisicao', $simulation->financing_type);

        $untouched = DB::table('lead_people')->find($other->person_id);
        $this->assertSame('Rui Costa', $untouched->name);
        $this->assertSame('rui@teste.pt', $untouched->email);
        $this->assertNotNull($untouched->phone_normalized);
        $this->assertSame('1985-03-14', (string) DB::table('lead_credit_simulations')->where('lead_id', $other->id)->value('birth_date_1'));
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

    /**
     * A1-H1 — o link público dos documentos morre com a retirada.
     *
     * O link que está no email do cliente só era travado pelo `docs_approved_at`
     * e pelo `documentsBlockedByPendingRgpd()` — e o segundo é FALSO depois de
     * uma retirada, porque pergunta se o consentimento foi ASSINADO e um
     * consentimento retirado foi. Resultado: depois do expurgo ainda se podia
     * carregar um Cartão de Cidadão para o processo, e o `withdraw()` responde
     * `already_withdrawn` a uma segunda passagem — nada voltaria a apagá-lo.
     */
    public function test_the_public_documents_link_dies_with_the_withdrawal(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        DB::table('proposals')->where('id', $proposal->id)->update([
            'docs_request_token'         => 'tok-joana-123',
            'bank_choice_token'          => 'btok-joana-9',
            'bank_selected_confirmed_ip' => '85.240.7.9',
        ]);

        // Antes da retirada a página abre — é o controlo de que o 404 abaixo vem
        // do estado e não de um link inválido.
        $this->get(route('public.docs.show', 'tok-joana-123'))->assertOk();

        $this->withdraw($consent);

        $this->get(route('public.docs.show', 'tok-joana-123'))->assertNotFound();
        $this->post(route('public.docs.upload', 'tok-joana-123'), [
            'file' => \Illuminate\Http\UploadedFile::fake()->create('CC Joana Martins.pdf', 40, 'application/pdf'),
        ])->assertNotFound();
        $this->post(route('public.docs.submit', 'tok-joana-123'))->assertNotFound();
        $this->delete(route('public.docs.delete', 'tok-joana-123'), ['document_id' => 1])->assertNotFound();

        $this->assertSame(0, Document::where('proposal_id', $proposal->id)->whereNull('purged_at')->count());
        $this->assertSame([], Storage::disk('private')->allFiles());

        // E a chave vai com a porta: os tokens dos dois links públicos e o IP que
        // o titular deixou ao escolher o banco.
        $row = DB::table('proposals')->find($proposal->id);
        $this->assertNull($row->docs_request_token);
        $this->assertNull($row->bank_choice_token);
        $this->assertNull($row->bank_selected_confirmed_ip);
    }

    /**
     * A1-M5 — um trabalho que já estava na FILA quando o titular retirou o
     * consentimento não pode voltar a escrever o nome dele.
     *
     * Este teste corre com a fila de base de dados a sério (o que produção usa),
     * e não com a fila `sync`: é essa a diferença que interessa. O via() é
     * avaliado no DISPATCH e os canais ficam gravados dentro do job; quando o job
     * corre, só o shouldSend() é consultado. Um teste em `sync` executa tudo no
     * momento do dispatch e nunca chega a exercer esse caminho — era o caso da
     * versão anterior deste teste, cujo comentário dizia o contrário.
     */
    public function test_a_notification_queued_before_the_withdrawal_writes_nothing_when_the_job_runs(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        config(['queue.default' => 'database']);

        [$proposal, $consent] = $this->makeConsentedProcess();
        $staff = User::factory()->create();

        // Controlo: despachada e processada com o processo VIVO — a linha entra.
        $staff->notify(new \App\Notifications\FundingDocumentsSubmittedNotification(
            ['client_name' => 'Joana Martins'],
            $proposal->fresh()
        ));
        // Um job por CANAL (mail + database): é assim que o Laravel enfileira.
        $this->assertSame(2, DB::table('jobs')->count(), 'a notificação tem de ir mesmo para a fila');
        // --memory alto de propósito: o worker compara com a memória do processo
        // INTEIRO, e numa corrida da suite completa o PHPUnit já lá está com mais
        // do que os 128 MB por defeito — o worker saía com o código 12 (limite de
        // memória) sem processar nada, e o teste passava sozinho quando corria
        // isolado.
        $this->artisan('queue:work', ['--stop-when-empty' => true, '--memory' => 4096])->assertExitCode(0);
        $this->assertSame(1, $this->submittedNotifications(), 'com o processo vivo, o job escreve');

        DB::table('notifications')->delete();

        // O caso real: despachada ANTES da retirada, corrida DEPOIS.
        $staff->notify(new \App\Notifications\FundingDocumentsSubmittedNotification(
            ['client_name' => 'Joana Martins'],
            $proposal->fresh()
        ));
        $this->assertSame(2, DB::table('jobs')->count());

        $this->withdraw($consent);

        $this->artisan('queue:work', ['--stop-when-empty' => true, '--memory' => 4096])->assertExitCode(0);

        $this->assertSame(0, $this->submittedNotifications(), 'o job não pode reescrever o que o expurgo apagou');
        $this->assertSame(0, DB::table('failed_jobs')->count(), 'e não pode falhar — é uma recusa, não um erro');
    }

    /**
     * A outra metade: uma notificação despachada JÁ DEPOIS da retirada nem
     * sequer chega à fila — o via() devolve nenhum canal, por isso não há job
     * nenhum para correr. (O shouldSend() trata do que já lá estava.)
     */
    public function test_a_notification_dispatched_after_the_withdrawal_never_reaches_the_queue(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        config(['queue.default' => 'database']);

        [$proposal, $consent] = $this->makeConsentedProcess();
        $staff = User::factory()->create();

        $this->withdraw($consent);
        // A fila fica com os avisos da própria retirada; o que se mede é o que
        // entra a partir daqui.
        DB::table('jobs')->delete();

        $staff->notify(new \App\Notifications\FundingDocumentsSubmittedNotification(
            ['client_name' => 'Joana Martins'],
            $proposal->fresh()
        ));

        $this->assertSame(0, DB::table('jobs')->count(), 'não pode sequer ser enfileirada');
        $this->artisan('queue:work', ['--stop-when-empty' => true, '--memory' => 4096])->assertExitCode(0);
        $this->assertSame(0, $this->submittedNotifications());
    }

    /** As linhas de notificação deste tipo (as da própria retirada não contam). */
    private function submittedNotifications(): int
    {
        return DB::table('notifications')
            ->where('data', 'like', '%funding_documents_submitted%')
            ->count();
    }

    /** ...mas os avisos da PRÓPRIA retirada têm de sair (é o que diz ao titular que foi apagado). */
    public function test_the_withdrawal_notices_themselves_still_go_out(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        $this->withdraw($consent);

        $notification = new \App\Notifications\RgpdConsentRejectedNotification(
            ['client_name' => 'Joana Martins'],
            $proposal->fresh()
        );

        $this->assertSame(['mail'], $notification->via('cliente@teste.pt'));
    }

    private function withdraw(ProposalRgpdConsent $consent, ?string $nif = null): void
    {
        $this->assertSame(
            RgpdConsentWithdrawalService::RESULT_OK,
            RgpdConsentWithdrawalService::withdraw($consent, $nif ?? self::NIF, Request::create('/', 'POST')),
        );
    }

    private const INQUIRY_PERSONAL = ['name', 'email', 'phone', 'notes', 'ip_address', 'user_agent'];

    /**
     * LF-100644, revisão #80 — a lead do processo (A, telefone 912345678) não
     * tinha pedido ligado; o pedido de B chega, o dedupe junta-o à lead de A
     * pelo contacto e liga-o. $lead são os dados de A; $inquiry os do pedido.
     */
    private function linkedInquiryOnWithdrawnProcess(array $lead, array $inquiry): array
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        $leadA = Lead::create($lead + ['source' => 'centro_lf', 'phone' => '912345678', 'interest' => 'financiamento',
            'status' => 'ganho', 'proposal_id' => $proposal->id]);
        $inquiryId = $this->plantRealEstateInquiry($inquiry);
        $this->assertSame($leadA->id, \App\Services\LeadCaptureService::captureFromRealEstate(\App\Models\RealEstateLead::find($inquiryId))->id, 'o dedupe devia juntar o pedido à lead de A');
        $this->assertSame($inquiryId, (int) $leadA->fresh()->real_estate_lead_id, 'o dedupe devia ligar o pedido à lead de A');

        return [$consent, $inquiryId, (array) DB::table('real_estate_leads')->find($inquiryId)];
    }

    public static function linkedInquiriesOnWithdrawal(): array
    {
        $a = ['name' => 'Joana Martins', 'email' => 'joana@teste.pt'];

        return [
            // Reprodução do #80 na retirada: só o telefone de B coincide com A.
            'B só com o telefone de A' => [$a, ['name' => 'Outra Pessoa', 'email' => 'outra@teste.pt'], false],
            'o próprio pedido de A' => [$a, [], true],
            'só o email diferente' => [$a, ['email' => 'outra@teste.pt'], false],
            'só o nome diferente' => [$a, ['name' => 'Outra Pessoa'], false],
            'só o telefone, sem email nem nome' => [$a, ['name' => null, 'email' => null], false],
            // Revisão t3y 17/11: o mesmo email E telefone com o nome completado é A.
            'nome completado, o mesmo email e telefone' => [$a, ['name' => 'Joana Martins Silva'], true],
            // Revisão 17/11 (B): o primeiro nome tem de coincidir.
            'só o apelido de A, o mesmo email e telefone' => [$a, ['name' => 'Martins'], false],
            'A registada só com o apelido, o mesmo email e telefone' => [['name' => 'Martins', 'email' => 'joana@teste.pt'], ['name' => 'Joana Martins'], false],
            // A sem email, B só com o telefone de A: o nome contradiz.
            'A sem email, B com o telefone de A' => [['name' => 'Joana Martins'], ['name' => 'Outra Pessoa', 'email' => 'outra@teste.pt'], false],
            // Era o risco residual do dedupe (A ficava com o email e o nome de B).
            // Desde o LF-100637 (#917), um match só pelo telefone não enche a lead
            // de A, e o pedido de B fica para confirmação.
            'A sem nome nem email, B com o telefone de A' => [['name' => 'Sem nome'], ['name' => 'Outra Pessoa', 'email' => 'outra@teste.pt'], false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('linkedInquiriesOnWithdrawal')]
    public function test_withdrawal_erases_the_linked_inquiry_only_when_it_is_the_person_of_the_lead(array $lead, array $inquiry, bool $erased): void
    {
        \Illuminate\Support\Facades\Log::spy();
        [$consent, $inquiryId, $before] = $this->linkedInquiryOnWithdrawnProcess($lead, $inquiry);

        $this->withdraw($consent);

        $row = (array) DB::table('real_estate_leads')->find($inquiryId);
        foreach (self::INQUIRY_PERSONAL as $column) {
            if ($erased) {
                $this->assertNull($row[$column], "real_estate_leads.{$column} ficou com dados da pessoa.");
            } else {
                $this->assertSame($before[$column], $row[$column], "real_estate_leads.{$column} de outra pessoa foi apagado.");
            }
        }
        // Revisão 17/11 (C): o pedido apagado na retirada fica marcado (erased_at,
        // o trigger não deixa repor os dados); o que fica para confirmação não.
        $this->assertSame($erased, $row['erased_at'] !== null, 'real_estate_leads.erased_at');
        if (! $erased) {
            \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => str_contains($message, 'LF-100644: pedidos imobiliários ligados')
                && in_array($inquiryId, $context['real_estate_lead_ids'] ?? [], true))->once();
        }
    }

    /**
     * Revisão t3y 17/11 (#916) — o pedido do tracker (só IP e user agent) ligado
     * à lead do processo sai na retirada: não tem contacto nenhum que o ligue a outra pessoa.
     */
    public function test_withdrawal_erases_the_linked_tracker_inquiry_without_contacts(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();
        $inquiryId = $this->plantRealEstateInquiry(['name' => null, 'email' => null, 'phone' => null, 'notes' => null]);
        Lead::create(['source' => 'imobiliario', 'name' => 'Joana Martins', 'email' => 'joana@teste.pt', 'phone' => '912345678',
            'interest' => 'financiamento', 'status' => 'ganho', 'real_estate_lead_id' => $inquiryId, 'proposal_id' => $proposal->id]);

        $this->withdraw($consent);

        $row = (array) DB::table('real_estate_leads')->find($inquiryId);
        foreach (self::INQUIRY_PERSONAL as $column) {
            $this->assertNull($row[$column], "real_estate_leads.{$column} do tracker ficou com dados da pessoa.");
        }
    }

    /**
     * Revisão 17/11 (#916, C) — o pedido apagado na retirada fica marcado e o
     * trigger real_estate_leads_erased_fence não deixa uma edição posterior
     * (formulário do agente, dedupe) repor os dados da pessoa.
     */
    public function test_a_withdrawn_inquiry_cannot_be_refilled_by_a_later_edit(): void
    {
        [$consent, $inquiryId] = $this->linkedInquiryOnWithdrawnProcess(['name' => 'Joana Martins', 'email' => 'joana@teste.pt'], []);

        $this->withdraw($consent);
        \App\Models\RealEstateLead::findOrFail($inquiryId)->update(['name' => 'Joana Martins', 'email' => 'joana@teste.pt', 'phone' => '912345678']);

        $row = (array) DB::table('real_estate_leads')->find($inquiryId);
        $this->assertNotNull($row['erased_at']);
        foreach (['name', 'email', 'phone'] as $column) {
            $this->assertNull($row[$column], "real_estate_leads.{$column} voltou depois da retirada.");
        }
    }

    private function plantRealEstateInquiry(array $overrides = []): int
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

        return DB::table('real_estate_leads')->insertGetId($overrides + [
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
    private function makeConsentedProcess(string $number = 'LFS.09.901', ?string $holderName = null): array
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
            'name'                => $holderName ?? ($isMain ? 'Joana Martins' : 'Rui Costa'),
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

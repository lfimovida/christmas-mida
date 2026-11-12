<?php

namespace Tests\Feature\Mida;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\GeneralSetting;
use App\Models\MidaAttachment;
use App\Models\MidaConversation;
use App\Models\MidaMessage;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1661 fatia B — o que a interface dos ficheiros pede ao servidor: a flag
 * no prop partilhado `midaChatUploads`, a lista de processo/titular do seletor
 * do CC (GET …/attachments/{id}/titulares) e os ficheiros de cada pergunta no
 * histórico (GET …/conversations/{id}).
 *
 * O seletor só lista o que o /titular aceitaria antes do consentimento: um
 * processo de crédito que a Mida mostra à pessoa (canReadProcess) e cujo CC
 * ela pode abrir (IdentityDocumentAccess). Fixtures sintéticas.
 */
class MidaChatUploadsUiTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private MidaConversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Consultant', 'CEO', 'CreditTeamManager', 'MarketingDirector'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        config([
            'services.mida.enabled' => true,
            'services.mida.chat_uploads_enabled' => true,
        ]);
        GeneralSetting::updateOrCreate(['key' => 'mida_visible_roles'], [
            'value' => json_encode(['Consultant', 'CEO', 'CreditTeamManager']), 'type' => 'json',
        ]);

        $this->user = $this->staff('CEO');
        $this->conversation = MidaConversation::create(['user_id' => $this->user->id, 'title' => 'Nova conversa']);
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /** @return array{Proposal, AccountHolder} */
    private function creditProcess(string $holderName = 'Titular Sintético', ?User $creator = null, string $stage = 'Em Análise', ?string $number = null): array
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus;
            $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente', 'business_sector_id' => 2])->save();
        }
        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id' => ($creator ?? $this->staff('Consultant'))->id,
            'stage' => $stage,
            'priority' => 'media',
            'number' => $number ?? 'LFS.11.'.random_int(100, 999).'-'.uniqid(),
        ]);
        $funding = FundingProposal::create(['proposal_id' => $proposal->id, 'requested_capital' => 100000, 'financing_type' => 'Nova Aquisição']);
        $holder = new AccountHolder;
        $holder->forceFill([
            'funding_proposal_id' => $funding->id, 'name' => $holderName, 'birth_date' => '1980-05-14',
            'email' => 'synthetic@example.test', 'phone_number' => '910000001', 'first_holder' => true,
        ])->save();

        return [$proposal, $holder];
    }

    private function attachment(array $attributes = []): MidaAttachment
    {
        return MidaAttachment::create($attributes + [
            'conversation_id' => $this->conversation->id,
            'user_id' => $this->user->id,
            'original_name' => 'cc.jpg',
            'mime' => 'image/jpeg',
            'size' => 2048,
            'sha256' => str_repeat('a', 64),
            'cc_suspected' => true,
            'expires_at' => now()->addDays(30),
        ]);
    }

    private function holders(MidaAttachment $row, string $q, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->user)->getJson("/web-api/mida/attachments/{$row->id}/titulares?q=".urlencode($q));
    }

    // --------------------------------------------------------------- flag --

    public function test_the_chat_uploads_prop_is_off_by_default_and_follows_the_flag_and_mida_visibility(): void
    {
        // O valor de config/services.php sem MIDA_CHAT_UPLOADS_ENABLED no ambiente.
        $this->assertFalse((bool) (require base_path('config/services.php'))['mida']['chat_uploads_enabled'], 'desligada por omissão');
        config(['services.mida.chat_uploads_enabled' => (require base_path('config/services.php'))['mida']['chat_uploads_enabled']]);
        GeneralSetting::updateOrCreate(['key' => 'mida_visible_roles'], ['value' => json_encode(['CEO']), 'type' => 'json']);

        $this->actingAs($this->user)->get('/painel')->assertOk()
            ->assertInertia(fn ($page) => $page->where('midaEnabled', true)->where('midaChatUploads', false));

        config(['services.mida.chat_uploads_enabled' => true]);
        $this->actingAs($this->user)->get('/painel')->assertOk()
            ->assertInertia(fn ($page) => $page->where('midaChatUploads', true));

        // Quem não vê a Mida não recebe o clipe, com a flag ligada.
        $marketing = $this->staff('MarketingDirector');
        $this->actingAs($marketing)->get('/painel')
            ->assertInertia(fn ($page) => $page->where('midaEnabled', false)->where('midaChatUploads', false));
    }

    // ------------------------------------------------------------- picker --

    public function test_the_picker_lists_holders_by_name_or_process_number(): void
    {
        [$proposal, $holder] = $this->creditProcess('Joana Sintética Pires', number: 'LFS.11.777');
        $row = $this->attachment();

        $this->holders($row, 'joana')->assertOk()
            ->assertJsonPath('results.0.proposal_id', $proposal->id)
            ->assertJsonPath('results.0.account_holder_id', $holder->id)
            ->assertJsonPath('results.0.process_number', 'LFS.11.777')
            ->assertJsonPath('results.0.name', 'Joana Sintética Pires')
            ->assertJsonPath('results.0.first_holder', true);
        $this->holders($row, 'LFS.11.777')->assertOk()->assertJsonCount(1, 'results');
        // Menos de 2 caracteres, ou um % que não é curinga: nada.
        $this->holders($row, 'j')->assertOk()->assertJsonCount(0, 'results');
        $this->holders($row, '%')->assertOk()->assertJsonCount(0, 'results');
    }

    public function test_the_picker_lists_only_what_titular_would_accept(): void
    {
        [$visible] = $this->creditProcess('Rui Sintético Visível');
        $this->creditProcess('Rui Sintético Recusado', stage: 'Recusado RGPD');
        $row = $this->attachment();

        $names = collect($this->holders($row, 'Rui Sintético')->assertOk()->json('results'))->pluck('name')->all();
        $this->assertSame(['Rui Sintético Visível'], $names, 'um processo «Recusado RGPD» não aparece');

        // Uma gestora de crédito sem o processo atribuído não o vê.
        $gc = $this->staff('CreditTeamManager');
        $gcConversation = MidaConversation::create(['user_id' => $gc->id, 'title' => 'x']);
        $gcRow = $this->attachment(['user_id' => $gc->id, 'conversation_id' => $gcConversation->id]);
        $this->holders($gcRow, 'Rui Sintético', $gc)->assertOk()->assertJsonCount(0, 'results');

        // O consultor vê o processo que criou, mas não abre CCs de crédito.
        $consultant = $this->staff('Consultant');
        $this->creditProcess('Rui Sintético Do Consultor', creator: $consultant);
        $cConversation = MidaConversation::create(['user_id' => $consultant->id, 'title' => 'x']);
        $cRow = $this->attachment(['user_id' => $consultant->id, 'conversation_id' => $cConversation->id]);
        $this->assertTrue(app(\App\Services\Mida\MidaToolRegistry::class)->canReadProcess($consultant, Proposal::where('creator_id', $consultant->id)->value('id')));
        $this->holders($cRow, 'Rui Sintético', $consultant)->assertOk()->assertJsonCount(0, 'results');
        $this->assertNotNull($visible);
    }

    public function test_the_picker_is_only_for_my_locked_cc_and_only_with_the_flag(): void
    {
        $this->creditProcess('Ana Sintética');
        $row = $this->attachment();

        // O anexo de outra pessoa responde como um que não existe.
        $other = $this->staff('CEO');
        $this->holders($row, 'Ana', $other)->assertNotFound();

        // Um ficheiro que não é CC, ou um CC já desbloqueado/ligado: lista vazia.
        $plain = $this->attachment(['cc_suspected' => false, 'original_name' => 'recibo.pdf', 'mime' => 'application/pdf']);
        $this->holders($plain, 'Ana')->assertOk()->assertJsonCount(0, 'results');
        $unlocked = $this->attachment(['cc_unlocked_at' => now(), 'proposal_id' => 1, 'account_holder_id' => 1]);
        $this->holders($unlocked, 'Ana')->assertOk()->assertJsonCount(0, 'results');
        $this->holders($row, 'Ana')->assertOk()->assertJsonCount(1, 'results');

        config(['services.mida.chat_uploads_enabled' => false]);
        $this->holders($row, 'Ana')->assertNotFound();
    }

    // ------------------------------------------------------------ history --

    public function test_the_history_returns_each_questions_attachments_only_with_the_flag(): void
    {
        $question = MidaMessage::create(['conversation_id' => $this->conversation->id, 'role' => 'user', 'content' => 'O que diz?']);
        MidaMessage::create(['conversation_id' => $this->conversation->id, 'role' => 'assistant', 'content' => 'Diz isto.']);
        $row = $this->attachment(['message_id' => $question->id, 'sent_at' => now(), 'original_name' => 'recibo.pdf', 'mime' => 'application/pdf', 'cc_suspected' => false]);
        // Um anexo ainda por enviar não pertence a nenhuma pergunta.
        $this->attachment(['original_name' => 'pendente.pdf', 'mime' => 'application/pdf', 'cc_suspected' => false]);

        $messages = $this->actingAs($this->user)->getJson("/web-api/mida/conversations/{$this->conversation->id}")
            ->assertOk()->json('messages');
        $this->assertSame([[
            'id' => $row->id, 'name' => 'recibo.pdf', 'mime' => 'application/pdf', 'size' => 2048,
            'pages' => null, 'detected_type' => null, 'cc_suspected' => false, 'cc_locked' => false,
        ]], $messages[0]['attachments']);
        $this->assertArrayNotHasKey('attachments', $messages[1]);
        $this->assertArrayNotHasKey('path', $messages[0]['attachments'][0]);

        config(['services.mida.chat_uploads_enabled' => false]);
        $messages = $this->actingAs($this->user)->getJson("/web-api/mida/conversations/{$this->conversation->id}")
            ->assertOk()->json('messages');
        $this->assertArrayNotHasKey('attachments', $messages[0]);
    }
}

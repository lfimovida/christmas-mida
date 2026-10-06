<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\MarketingConsent;
use App\Models\Proposal;
use App\Models\ProposalEmailLog;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100163 / LF-100405: «Eliminar Processo» (nos dois caminhos) apaga também o
 * log de emails, os consentimentos RGPD (e o marketing nascido deles) e a pasta
 * do processo. Nenhuma destas tabelas tem FK que apague (MyISAM em dev/prod).
 */
class DeleteCreditProcessErasesRgpdTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['CEO', 'CreditManager'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        Storage::fake('private');
        // Dev/prod têm tabelas MyISAM: não há FK a apagar nem a anular. Aqui (InnoDB)
        // desliga-se, senão o cascade/nullOnDelete escondia a falta do apagamento em código.
        Schema::disableForeignKeyConstraints();
    }

    public function test_process_page_delete_erases_everything_of_that_process_only(): void
    {
        [$gone, $kept] = [$this->makeProcess('a@x.pt'), $this->makeProcess('b@x.pt')];

        $this->actingAs($this->makeUser('CEO'))
            ->delete(route('process.delete', $gone->id))
            ->assertSuccessful();

        $this->assertGone($gone);
        $this->assertKept($kept);
    }

    public function test_review_page_delete_erases_everything_of_that_process_only(): void
    {
        [$gone, $kept] = [$this->makeProcess('a@x.pt'), $this->makeProcess('b@x.pt')];

        $this->actingAs($this->makeUser('CEO'))
            ->delete(route('proposal.delete-funding', $gone->id))
            ->assertSuccessful();

        $this->assertGone($gone);
        $this->assertKept($kept);
    }

    private function assertGone(Proposal $p): void
    {
        $this->assertNull(Proposal::find($p->id));
        $this->assertSame(0, ProposalRgpdConsent::where('client_email', "{$p->id}@c.pt")->count(), 'consentimentos');
        $this->assertSame(0, ProposalEmailLog::where('recipient_email', "{$p->id}@c.pt")->count(), 'log de emails');
        $this->assertSame(0, ProposalStatusHistory::where('proposal_id', $p->id)->count(), 'histórico');
        $this->assertSame(0, MarketingConsent::where('email', "{$p->id}@marketing.pt")->count(), 'marketing');
        $this->assertFalse(Storage::disk('private')->exists("proposals/{$p->id}/x/file.txt"));
        $this->assertTrue(Storage::disk('private')->directoryMissing("proposals/{$p->id}"), 'pasta');
    }

    private function assertKept(Proposal $p): void
    {
        $this->assertNotNull(Proposal::find($p->id));
        $this->assertSame(1, ProposalRgpdConsent::where('client_email', "{$p->id}@c.pt")->count());
        $this->assertSame(2, ProposalEmailLog::where('recipient_email', "{$p->id}@c.pt")->count());
        $this->assertSame(1, ProposalStatusHistory::where('proposal_id', $p->id)->count());
        $this->assertSame(1, MarketingConsent::where('email', "{$p->id}@marketing.pt")->count());
        $this->assertTrue(Storage::disk('private')->exists("proposals/{$p->id}/x/file.txt"));
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function makeProcess(string $email): Proposal
    {
        $status = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        if (! $status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug' => 'funding-pending-validation', 'name' => 'Pendente de Validação', 'business_sector_id' => 2,
            ])->save();
        }
        $proposal = Proposal::create([
            'business_sector_id' => 2, 'proposal_status_id' => $status->id,
            'stage' => 'Novo', 'rgpd_consent_flow_exempt' => true, 'priority' => 'media',
        ]);
        $details = FundingProposal::create([
            'proposal_id' => $proposal->id, 'financing_type' => 'Crédito Habitação', 'requested_capital' => 1000,
        ]);
        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id, 'name' => 'Joana Martins', 'email' => $email,
            'phone_number' => '912345678', 'nif' => '245678913', 'first_holder' => true,
        ]);
        $holder->save();
        $consent = ProposalRgpdConsent::create([
            'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id,
            'client_name' => 'Joana Martins', 'client_email' => "{$proposal->id}@c.pt", 'sent_at' => now(), 'signed_at' => now(),
        ]);
        foreach (['rgpd_consent_request', 'funding_documents_reminder'] as $key) {
            ProposalEmailLog::create([
                'proposal_id' => $proposal->id, 'email_type_key' => $key,
                'recipient_email' => "{$proposal->id}@c.pt", 'subject' => 'Assunto', 'sent_at' => now(),
            ]);
        }
        MarketingConsent::create([
            'email' => "{$proposal->id}@marketing.pt", 'source' => 'teste', 'consent_text' => 'texto', 'consented' => true,
            'consented_at' => now(), 'consentable_type' => $consent->getMorphClass(), 'consentable_id' => $consent->id,
            'unsubscribe_token' => bin2hex(random_bytes(8)),
        ]);
        ProposalStatusHistory::create([
            'proposal_id' => $proposal->id, 'proposal_status_id' => $status->id, 'user_id' => User::factory()->create()->id, 'description' => 'x',
        ]);
        Storage::disk('private')->put("proposals/{$proposal->id}/x/file.txt", 'x');

        return $proposal;
    }
}

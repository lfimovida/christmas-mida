<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\RgpdConsentWithdrawalService;
use Database\Seeders\EmailNotificationTypesSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * LF-100646 — a retirada fala com o endereço actual dos titulares, não com o
 * que ficou no consentimento como prova. Com truncation: as notificações saem
 * depois da transacção principal, debaixo dos bloqueios do processo.
 */
class ClientLinksWithdrawalRecipientTest extends TestCase
{
    use DatabaseTruncation;

    /** @var string[] endereços «To» de cada email que saiu */
    private array $sentTo = [];

    public static function tearDownAfterClass(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDownAfterClass();
    }

    protected function beforeTruncatingDatabase(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('mysql', DB::connection()->getDriverName());
        \Tests\Support\MidaTestDatabase::confirm(app());
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->seed(EmailNotificationTypesSeeder::class);
        config(['services.mida.enabled' => false]);

        Event::listen(MessageSending::class, function (MessageSending $event) {
            foreach ($event->message->getTo() as $address) {
                $this->sentTo[] = mb_strtolower($address->getAddress());
            }
        });
    }

    public function test_the_withdrawal_notifies_the_current_addresses_not_the_old_mailboxes(): void
    {
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Crédito (teste)', 'slug' => 'credito-teste']);
        $status = new ProposalStatus;
        $status->forceFill(['slug' => 'funding-pending-validation', 'name' => 'Pendente', 'business_sector_id' => 2])->save();
        (new ProposalStatus)->forceFill(['slug' => 'funding-rgpd-rejected', 'name' => 'Recusado RGPD', 'business_sector_id' => 2])->save();
        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id' => User::factory()->create()->id,
            'stage' => 'Documentos requisitados',
            'priority' => 'media',
        ]);
        $details = FundingProposal::create(['proposal_id' => $proposal->id, 'financing_type' => 'Crédito Pessoal', 'requested_capital' => 100000]);

        $consents = [];
        foreach ([['Primeiro', 'antigo@invalid.example', 'novo@invalid.example', true], ['Segundo', 'antigo2@invalid.example', 'novo2@invalid.example', false]] as [$name, $old, $new, $first]) {
            $holder = (new AccountHolder)->forceFill([
                'funding_proposal_id' => $details->id, 'name' => $name, 'email' => $new, 'phone_number' => '912345678', 'first_holder' => $first,
            ]);
            $holder->save();
            $consents[] = ProposalRgpdConsent::create([
                'proposal_id' => $proposal->id, 'account_holder_id' => $holder->id, 'client_email' => $old, 'client_name' => $name,
                'client_nif' => '123456789', 'sent_at' => now(), 'signed_at' => now(),
            ]);
        }

        RgpdConsentWithdrawalService::withdraw($consents[0], '123456789', Request::create('/', 'POST'));

        $this->assertContains('novo@invalid.example', $this->sentTo);
        $this->assertContains('novo2@invalid.example', $this->sentTo);
        $this->assertNotContains('antigo@invalid.example', $this->sentTo);
        $this->assertNotContains('antigo2@invalid.example', $this->sentTo);
    }
}

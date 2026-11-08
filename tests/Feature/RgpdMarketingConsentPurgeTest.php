<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\MarketingConsent;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The RGPD withdrawal has to reach `marketing_consents` too.
 *
 * That table is a second register of the same person — email, name, IP and
 * user agent — but keyed by email instead of by proposal, so every
 * anonymisation step in the withdrawal service walked straight past it. A
 * client who withdrew was told their data had been erased while their address
 * stayed in clear text, still usable as a marketing list.
 */
class RgpdMarketingConsentPurgeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesSeeder::class);
        foreach (['CEO', 'CreditManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    public function test_withdrawal_deletes_the_marketing_consents_of_everyone_on_the_process(): void
    {
        [$proposal, $consent, $coHolderEmail] = $this->makeConsentedProcess();

        // The opt-in given on a public form, keyed only by email.
        MarketingConsent::record(MarketingConsent::SOURCE_CONTACT, 'joana@teste.pt', true, null, 'Joana Martins');
        // A decline is a row about the person too, and goes with them.
        MarketingConsent::record(MarketingConsent::SOURCE_RECRUITMENT, $coHolderEmail, false, null, 'Rui Martins');
        // The financing form links the row to the proposal itself.
        MarketingConsent::record(MarketingConsent::SOURCE_FINANCING, 'joana@teste.pt', true, $proposal, 'Joana Martins');

        $this->assertSame(3, MarketingConsent::count());

        $result = RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));

        $this->assertSame(RgpdConsentWithdrawalService::RESULT_OK, $result);
        $this->assertSame(0, MarketingConsent::count(), 'Every row about the withdrawing holders must be gone.');
    }

    /** LF-1648 — a retirada nunca envia a confirmação «retida» de um endereço antigo da pessoa. */
    public function test_withdrawal_sends_no_held_confirmation_for_an_old_address(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        // Sem o tipo de email seedado o envio não sairia de qualquer forma e o teste não provava nada.
        $this->seed(\Database\Seeders\EmailNotificationTypesSeeder::class);
        [$proposal, $consent] = $this->makeConsentedProcess();

        // O endereço antigo: a linha ATIVA está ligada ao processo (apaga-se com a retirada)…
        MarketingConsent::createQuietly([
            'email' => 'antigo@teste.pt', 'source' => MarketingConsent::SOURCE_FINANCING, 'consented' => true,
            'consented_at' => now()->subDays(5), 'confirmed_at' => now()->subDays(5),
            'consent_text' => MarketingConsent::CONSENT_TEXT,
            'consentable_type' => $proposal->getMorphClass(), 'consentable_id' => $proposal->getKey(),
        ]);
        // …e o pedido PENDENTE, de um formulário de contacto, não está ligado a nada: sobrevive,
        // órfão do escudo. Sem ligação ao processo, a retirada não o apaga nem lhe envia email.
        $held = MarketingConsent::createQuietly([
            'email' => 'antigo@teste.pt', 'source' => MarketingConsent::SOURCE_CONTACT, 'consented' => true,
            'consented_at' => now()->subDay(), 'consent_text' => MarketingConsent::CONSENT_TEXT, 'token' => 'tok-antigo',
        ]);

        RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));

        $this->assertSame(['antigo@teste.pt'], MarketingConsent::pluck('email')->all());
        $this->assertNotNull(MarketingConsent::find($held->id), 'o pedido não ligado sobrevive');
        $this->assertNull($held->fresh()->confirmation_sent_at);
        \Illuminate\Support\Facades\Notification::assertNotSentTo(
            new \Illuminate\Notifications\AnonymousNotifiable,
            \App\Notifications\MarketingConsentConfirmationNotification::class
        );
        \Illuminate\Support\Facades\Notification::assertSentOnDemandTimes(\App\Notifications\MarketingConsentConfirmationNotification::class, 0);
    }

    public function test_withdrawal_does_not_touch_anyone_elses_marketing_consent(): void
    {
        [, $consent] = $this->makeConsentedProcess();

        MarketingConsent::record(MarketingConsent::SOURCE_CONTACT, 'joana@teste.pt', true, null, 'Joana Martins');
        MarketingConsent::record(MarketingConsent::SOURCE_CONTACT, 'outra.pessoa@teste.pt', true, null, 'Outra Pessoa');

        RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));

        $this->assertSame(
            ['outra.pessoa@teste.pt'],
            MarketingConsent::pluck('email')->all(),
            'The delete must be scoped to the people on this process.',
        );
    }

    public function test_the_match_survives_a_differently_cased_or_padded_email(): void
    {
        [, $consent] = $this->makeConsentedProcess();

        // record() lowercases and trims on the way in; the lookup has to do the
        // same or a holder whose address was typed with capitals is missed.
        MarketingConsent::record(MarketingConsent::SOURCE_CONTACT, '  JOANA@Teste.PT ', true, null, 'Joana Martins');

        RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));

        $this->assertSame(0, MarketingConsent::count());
    }

    /**
     * @return array{0: Proposal, 1: ProposalRgpdConsent, 2: string}
     */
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
            'number'             => '9101',
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'Joana Martins',
            'email'               => 'joana@teste.pt',
            'phone_number'        => '912345678',
            'first_holder'        => true,
        ]);
        $holder->save();

        // A second titular, so the purge is shown to cover the whole process
        // and not only the person who pressed the button.
        $coHolder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'Rui Martins',
            'email'               => 'rui@teste.pt',
            'phone_number'        => '912345679',
            'first_holder'        => false,
        ]);
        $coHolder->save();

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

        return [$proposal->fresh(), $consent->fresh(), 'rui@teste.pt'];
    }
}

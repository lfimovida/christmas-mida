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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100941 (test audit round 7): what a full withdrawal writes on the consent
 * row and on the holders, field by field, on a person (non-company) process.
 * Each test here was red against a mutant of consentAnonymisationChanges /
 * anonymiseAccountHolders that the existing RGPD tests let through.
 */
class RgpdWithdrawalAnonymisationFieldsTest extends TestCase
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

    public function test_a_person_consent_gets_no_company_placeholder(): void
    {
        [, $consent] = $this->makeConsentedProcess();
        $this->assertNull($consent->company_name);

        $this->withdraw($consent);

        // A placeholder here would make the proof show a company the person never signed for.
        $this->assertNull($consent->fresh()->company_name);
    }

    public function test_the_marketing_consent_date_survives_the_withdrawal_unchanged(): void
    {
        $givenAt = Carbon::parse('2026-08-03 10:15:00');
        [, $consent] = $this->makeConsentedProcess(['marketing_consent' => true, 'marketing_consent_at' => $givenAt]);

        Carbon::setTestNow('2026-11-16 09:00:00');
        try {
            $this->withdraw($consent);
        } finally {
            Carbon::setTestNow();
        }

        $after = $consent->fresh();
        $this->assertFalse($after->marketing_consent);
        // Art. 7: WHEN the consent was given is proof; the withdrawal has its own stamp.
        $this->assertSame($givenAt->format('Y-m-d H:i:s'), Carbon::parse($after->marketing_consent_at)->format('Y-m-d H:i:s'));
    }

    public function test_every_holder_loses_every_identifying_field_and_the_whatsapp_evidence(): void
    {
        [, $consent, $holder, $coHolder] = $this->makeConsentedProcess();
        foreach ([$holder, $coHolder] as $h) {
            $h->forceFill([
                'birth_date'             => '1985-04-12',
                'whatsapp_opt_in'        => true,
                'whatsapp_opt_in_at'     => now()->subWeek(),
                'whatsapp_opt_in_by'     => User::query()->value('id'),
                'whatsapp_opt_in_source' => AccountHolder::WHATSAPP_SOURCE_STAFF,
                'whatsapp_opt_in_text'   => 'Autorizo o contacto por WhatsApp.',
                'whatsapp_opt_in_ip'     => '10.0.0.9',
            ])->save();
        }

        $this->withdraw($consent);

        // Both titulares, including the one who did not press the button.
        foreach (['first holder' => $holder, 'co-holder' => $coHolder] as $who => $h) {
            $a = $h->fresh();
            $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $a->name, "$who name");
            $this->assertSame('removido@removido.local', $a->email, "$who email");
            $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $a->phone_number, "$who phone");
            $this->assertNull($a->nif, "$who nif");
            $this->assertNull($a->birth_date, "$who birth_date");
            $this->assertFalse($a->whatsapp_opt_in, "$who whatsapp_opt_in");
            foreach (['at', 'by', 'source', 'text', 'ip'] as $f) {
                $this->assertNull($a->getAttribute("whatsapp_opt_in_$f"), "$who whatsapp_opt_in_$f");
            }
        }
    }

    private function withdraw(ProposalRgpdConsent $consent): void
    {
        $this->assertSame(
            RgpdConsentWithdrawalService::RESULT_OK,
            RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST')),
        );
    }

    /**
     * @return array{0: Proposal, 1: ProposalRgpdConsent, 2: AccountHolder, 3: AccountHolder}
     */
    private function makeConsentedProcess(array $consentExtra = []): array
    {
        foreach ([
            ['funding-pending-validation', 'Pendente de Validação'],
            ['funding-rgpd-rejected', 'Recusado RGPD'],
        ] as [$slug, $name]) {
            if (! ProposalStatus::where('slug', $slug)->exists()) {
                (new ProposalStatus())->forceFill(['slug' => $slug, 'name' => $name, 'business_sector_id' => 2])->save();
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
            'number'             => '9141',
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
            'nif'                 => '245678913',
            'first_holder'        => true,
        ]);
        $holder->save();
        $coHolder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'Rui Martins',
            'email'               => 'rui@teste.pt',
            'phone_number'        => '912345679',
            'nif'                 => '216543210',
            'first_holder'        => false,
        ]);
        $coHolder->save();

        $consent = new ProposalRgpdConsent();
        $consent->forceFill(array_merge([
            'proposal_id'       => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_name'       => 'Joana Martins',
            'client_email'      => 'joana@teste.pt',
            'client_nif'        => '245678913',
            'token'             => bin2hex(random_bytes(16)),
            'sent_at'           => now()->subDay(),
            'signed_at'         => now()->subHours(2),
        ], $consentExtra))->save();

        return [$proposal->fresh(), $consent->fresh(), $holder, $coHolder];
    }
}

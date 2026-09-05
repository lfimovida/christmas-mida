<?php

namespace Tests\Concerns;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\CancellationDebtBalance;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\House;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\RealEstateLead;
use App\Models\User;
use Spatie\Permission\Models\Role;

/**
 * A SECOND tenant in the fixture — the missing half of almost every scope test
 * in this suite (LF-100150).
 *
 * The mutation run that produced this trait broke fifteen guards on main and
 * nine of them left the test suite byte-identical. Almost every survivor was a
 * dropped `where`/ownership conjunct, and they all survived for the same
 * mechanical reason: each test file builds a world containing exactly one
 * tenant's data, so a query with no filter returns exactly the same rows as a
 * query with one. `assertSame(150.0, latestBalanceFor($agent))` cannot fail
 * when $agent is the only user with ledger rows, no matter what the model does.
 *
 * Planting a second team's data with DISTINCTIVE values turns the assertions a
 * test already makes into scope assertions, for free. It is deliberately NOT
 * wired into Tests\TestCase: it is applied per suite, so each application is
 * reviewable on its own.
 *
 * Everything it plants carries the FOREIGN_* marker values below, so a leak
 * reads unmistakably in a failure diff ("Removido" vs "Ivone Foreign").
 */
trait SeedsAForeignTenant
{
    /**
     * Memoised so a suite can call foreignUser() (or foreignLead()) from
     * several helpers within one test without tripping users.email's unique
     * index. Reset automatically between tests — the trait's state lives on the
     * test instance, which PHPUnit rebuilds per test method.
     *
     * @var array<string, mixed>
     */
    private array $foreignTenantCache = [];

    /** Values chosen to be impossible to confuse with a test's own fixture. */
    public const FOREIGN_USER_NAME     = 'Ivone Foreign (outra equipa)';
    public const FOREIGN_CLIENT_NAME   = 'Cliente Da Outra Equipa';
    public const FOREIGN_CLIENT_EMAIL  = 'outra.equipa@example.invalid';
    public const FOREIGN_CLIENT_NIF    = '199999995';
    public const FOREIGN_DOC_NAME      = 'DOCUMENTO-DA-OUTRA-EQUIPA.pdf';
    public const FOREIGN_LEAD_NAME     = 'Lead Da Outra Equipa';
    public const FOREIGN_SIGNED_IP     = '203.0.113.77';
    public const FOREIGN_DEBT_AMOUNT   = 4242.0;

    /**
     * The whole foreign world, keyed. Call once per test (or in setUp) and keep
     * the return value if you need to point at a specific foreign row.
     *
     * @return array{
     *     supervisor: User,
     *     user: User,
     *     proposal: Proposal,
     *     documents: array<int, Document>,
     *     consent: ProposalRgpdConsent,
     *     lead: RealEstateLead,
     *     house: House,
     *     agent: User,
     *     balances: array<int, CancellationDebtBalance>
     * }
     */
    protected function seedForeignTenant(): array
    {
        $supervisor = $this->foreignSupervisor();
        $user       = $this->foreignUser($supervisor);
        $proposal   = $this->foreignCreditProposal($user);

        return [
            'supervisor' => $supervisor,
            'user'       => $user,
            'proposal'   => $proposal,
            'documents'  => $this->foreignDocuments($proposal),
            'consent'    => $this->foreignConsent($proposal),
            'lead'       => $lead = $this->foreignLead(),
            'house'      => $lead->house,
            'agent'      => $lead->agent,
            'balances'   => $this->foreignDebtLedger($user),
        ];
    }

    /**
     * The foreign team's head. Present so the "team roles see their own + their
     * team's" branch has a second structure to be wrong about — without it,
     * getTeamMembers() returns an empty collection for everyone and a dropped
     * whereIn is indistinguishable from a kept one.
     */
    protected function foreignSupervisor(): User
    {
        return $this->foreignTenantCache['supervisor'] ??= (function (): User {
            Role::findOrCreate('JuniorDistrictDirector', 'web');

            $supervisor = User::factory()->create([
                'name'  => 'DDJ Foreign',
                'email' => 'ddj.foreign@example.invalid',
            ]);
            $supervisor->assignRole('JuniorDistrictDirector');

            return $supervisor;
        })();
    }

    /**
     * The other team's Gestor(a) de Crédito: a real second principal, with a
     * supervisor of her own, so "is this row mine?" has a wrong answer
     * available.
     */
    protected function foreignUser(?User $supervisor = null): User
    {
        return $this->foreignTenantCache['user'] ??= (function () use ($supervisor): User {
            Role::findOrCreate('CreditTeamManager', 'web');

            $user = User::factory()->create([
                'name'          => self::FOREIGN_USER_NAME,
                'email'         => 'ivone.foreign@example.invalid',
                'supervisor_id' => ($supervisor ?? $this->foreignSupervisor())->id,
                'is_interno'    => true,
            ]);
            $user->assignRole('CreditTeamManager');

            return $user;
        })();
    }

    /**
     * A credit process that belongs to the foreign tenant end to end: created
     * by her, assigned to her AND managed by her, so none of the three legs of
     * proposalAssignedToGc() can accidentally match the test's own user.
     */
    protected function foreignCreditProposal(?User $owner = null): Proposal
    {
        $owner = $owner ?? $this->foreignUser();

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);

        $status = ProposalStatus::where('business_sector_id', 2)->orderBy('id')->first();
        if (!$status) {
            $status = new ProposalStatus();
            $status->forceFill([
                'slug'               => 'funding-pending-validation',
                'name'               => 'Pendente de Validação',
                'business_sector_id' => 2,
            ])->save();
        }

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $owner->id,
            'assigned_id'        => $owner->id,
            'credit_manager_id'  => $owner->id,
            'stage'              => 'Documentos em validação',
            'priority'           => 'alta',
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 999000,
        ]);

        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => self::FOREIGN_CLIENT_NAME,
            'email'               => self::FOREIGN_CLIENT_EMAIL,
            'phone_number'        => '919999999',
            'first_holder'        => true,
        ])->save();

        $proposal->setRelation('proposalDetails', $details);

        return $proposal->fresh();
    }

    /**
     * Two client documents on the foreign process. Rows only — no bytes on
     * disk, because every assertion that matters is about whether the row is
     * REACHABLE, and a test that wants the file can put it there itself.
     *
     * @return array<int, Document>
     */
    protected function foreignDocuments(Proposal $proposal): array
    {
        $documents = [];

        foreach (['1', '2'] as $n) {
            $documents[] = Document::create([
                'proposal_id'  => $proposal->id,
                'name'         => str_replace('.pdf', "-{$n}.pdf", self::FOREIGN_DOC_NAME),
                'path'         => "proposals/{$proposal->id}/foreign-{$n}.pdf",
                'size'         => 1024,
                'submitted_at' => now(),
            ]);
        }

        return $documents;
    }

    /**
     * An RGPD consent on the foreign process, SIGNED, with the IPs populated.
     *
     * The IPs are the point. RgpdConsentWithdrawalService::anonymiseAllConsents
     * documents that it "keeps timestamps + IPs as legal proof"; nothing in the
     * suite asserted it (grep signed_ip tests/ was empty), so adding
     * 'signed_ip' => null to that update survived as a mutation. A consent on a
     * SECOND row of the same proposal is what makes the co-holder leg testable
     * too.
     */
    protected function foreignConsent(Proposal $proposal, bool $signed = true): ProposalRgpdConsent
    {
        $consent = new ProposalRgpdConsent();
        $consent->forceFill([
            'proposal_id'  => $proposal->id,
            'client_name'  => self::FOREIGN_CLIENT_NAME,
            'client_email' => self::FOREIGN_CLIENT_EMAIL,
            'client_nif'   => self::FOREIGN_CLIENT_NIF,
            'token'        => bin2hex(random_bytes(16)),
            'sent_at'      => now()->subDays(2),
            'signed_at'    => $signed ? now()->subDay() : null,
            'signed_ip'    => $signed ? self::FOREIGN_SIGNED_IP : null,
        ])->save();

        return $consent->fresh();
    }

    /**
     * A real-estate lead owned by a SECOND agent. RealEstateAgentController's
     * updateLead/deleteLead guard is `$lead->agent_id !== $user->id`; with one
     * agent in the fixture, deleting the guard changes nothing observable.
     */
    protected function foreignLead(): RealEstateLead
    {
        if (isset($this->foreignTenantCache['lead'])) {
            return $this->foreignTenantCache['lead'];
        }

        Role::findOrCreate('RealEstateAgent', 'web');

        $agent = User::factory()->create([
            'name'  => 'Agente Da Outra Equipa',
            'email' => 'agente.foreign@example.invalid',
        ]);
        $agent->assignRole('RealEstateAgent');

        $house = House::create([
            'title'         => 'Casa da outra equipa',
            'listing_type'  => 'buy',
            'location'      => 'Rua Foreign 1',
            'city'          => 'Braga',
            'property_type' => 'apartment',
            'price'         => 250000,
            'bedrooms'      => 3,
            'bathrooms'     => 2,
            'area'          => 120,
            'agent_id'      => $agent->id,
            'is_active'     => true,
        ]);

        $lead = RealEstateLead::create([
            'house_id'     => $house->id,
            'agent_id'     => $agent->id,
            'name'         => self::FOREIGN_LEAD_NAME,
            'email'        => 'lead.foreign@example.invalid',
            'phone'        => '911111111',
            'inquiry_date' => now()->toDateString(),
            'status'       => 'interested',
            'notes'        => 'Notas da outra equipa',
            'source'       => 'whatsapp_contact',
        ]);

        $lead->setRelation('house', $house);
        $lead->setRelation('agent', $agent);

        return $this->foreignTenantCache['lead'] = $lead;
    }

    /**
     * Ledger rows for a SECOND user, with a running balance that is both larger
     * and later than anything a test plants for its own agent.
     *
     * CancellationDebtBalance::latestBalanceFor() orders by id DESC and takes
     * the first row; recalculateBalancesFor() rewrites every row it selects.
     * Drop the `where('user_id')` from either and, with one user in the table,
     * nothing moves. With these rows present, latestBalanceFor() returns the
     * foreign 4242.0 and recalculate() rewrites the foreign chain — both loud.
     *
     * @return array<int, CancellationDebtBalance>
     */
    protected function foreignDebtLedger(?User $owner = null): array
    {
        $owner = $owner ?? $this->foreignUser();

        return [
            CancellationDebtBalance::create([
                'user_id'       => $owner->id,
                'entry_type'    => 'debt_created',
                'amount'        => 1000.0,
                'balance_after' => 1000.0,
                'description'   => 'Dívida da outra equipa (1/2)',
            ]),
            CancellationDebtBalance::create([
                'user_id'       => $owner->id,
                'entry_type'    => 'debt_created',
                'amount'        => self::FOREIGN_DEBT_AMOUNT - 1000.0,
                'balance_after' => self::FOREIGN_DEBT_AMOUNT,
                'description'   => 'Dívida da outra equipa (2/2)',
            ]),
        ];
    }
}

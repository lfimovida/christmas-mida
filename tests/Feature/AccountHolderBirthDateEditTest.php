<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Editing a titular's birth date from the process detail.
 *
 * Until now the date was written once — at process creation or at emission —
 * and there was no path anywhere in the app to correct a typo: the input was
 * hardcoded `disabled`, the frontend never sent the field, and the endpoint did
 * not accept it. L&F asked for it to be editable in the holder card.
 */
class AccountHolderBirthDateEditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    private function makeUser(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    /** @return array{0: Proposal, 1: AccountHolder} */
    private function makeProcessWithHolder(?string $birthDate = '1980-05-14'): array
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

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $this->makeUser('Consultant')->id,
            'stage'              => 'Em Análise',
            'priority'           => 'media',
        ]);

        $funding = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'requested_capital' => 150000.00,
            'financing_type'    => 'Nova Aquisição',
        ]);

        // AccountHolder declares no $fillable, so it is fully guarded — the app
        // builds it by assignment (see createAccountHolderObject). Same here.
        $holder = new AccountHolder();
        $holder->name = 'Titular de Teste';
        $holder->birth_date = $birthDate;
        $holder->email = 'titular@test.local';
        $holder->phone_number = '912345678';
        $holder->funding_proposal_id = $funding->id;
        $holder->first_holder = true;
        $holder->save();

        return [$proposal, $holder];
    }

    private function patchHolder(User $actor, Proposal $proposal, AccountHolder $holder, array $payload)
    {
        return $this->actingAs($actor)->patch(
            route('process.update-holder', ['proposalId' => $proposal->id, 'holderId' => $holder->id]),
            $payload + [
                'name'  => $holder->name,
                'email' => $holder->email,
                'phone' => $holder->phone_number,
            ]
        );
    }

    public function test_the_birth_date_can_be_corrected(): void
    {
        [$proposal, $holder] = $this->makeProcessWithHolder('1980-05-14');

        $response = $this->patchHolder(
            $this->makeUser('CreditManager'),
            $proposal,
            $holder,
            ['birth_date' => '1981-06-15']
        );

        $response->assertSessionHasNoErrors();
        $this->assertSame('1981-06-15', $holder->fresh()->birth_date);
    }

    /**
     * Same rule the emission and creation forms already enforce — a birth date
     * in the future is not a typo worth storing.
     */
    public function test_a_future_birth_date_is_rejected(): void
    {
        [$proposal, $holder] = $this->makeProcessWithHolder('1980-05-14');

        $response = $this->patchHolder(
            $this->makeUser('CreditManager'),
            $proposal,
            $holder,
            ['birth_date' => now()->addDay()->toDateString()]
        );

        $response->assertSessionHasErrors('birth_date');
        $this->assertSame('1980-05-14', $holder->fresh()->birth_date, 'the stored date must not move');
    }

    public function test_a_nonsense_birth_date_is_rejected(): void
    {
        [$proposal, $holder] = $this->makeProcessWithHolder('1980-05-14');

        $response = $this->patchHolder(
            $this->makeUser('CreditManager'),
            $proposal,
            $holder,
            ['birth_date' => 'nao-e-uma-data']
        );

        $response->assertSessionHasErrors('birth_date');
        $this->assertSame('1980-05-14', $holder->fresh()->birth_date);
    }

    /**
     * The reason the rule is `nullable` and not `required`: holders created
     * before the field was collected have no date, and the column is nullable on
     * purpose. Requiring it would lock their name and email behind a date
     * somebody would have to invent.
     */
    public function test_a_holder_with_no_birth_date_can_still_be_edited(): void
    {
        [$proposal, $holder] = $this->makeProcessWithHolder(null);

        $response = $this->actingAs($this->makeUser('CreditManager'))->patch(
            route('process.update-holder', ['proposalId' => $proposal->id, 'holderId' => $holder->id]),
            [
                'name'       => 'Nome Corrigido',
                'email'      => 'novo@test.local',
                'phone'      => '911111111',
                'birth_date' => null,
            ]
        );

        $response->assertSessionHasNoErrors();
        $this->assertSame('Nome Corrigido', $holder->fresh()->name);
        $this->assertNull($holder->fresh()->birth_date);
    }

    /**
     * Clearing the input posts '' — it must land as NULL, so "unknown" has a
     * single representation in a column that is a string, not a date.
     */
    public function test_clearing_the_date_stores_null_and_not_an_empty_string(): void
    {
        [$proposal, $holder] = $this->makeProcessWithHolder('1980-05-14');

        $response = $this->patchHolder(
            $this->makeUser('CreditManager'),
            $proposal,
            $holder,
            ['birth_date' => '']
        );

        $response->assertSessionHasNoErrors();

        $stored = DB::table('account_holders')->where('id', $holder->id)->value('birth_date');
        $this->assertNull($stored);
    }

    /**
     * The date rides along with the rest of the card, so it must not open a way
     * past the permission gate the other fields already sit behind.
     */
    public function test_a_consultant_from_another_process_cannot_change_it(): void
    {
        [$proposal, $holder] = $this->makeProcessWithHolder('1980-05-14');

        $response = $this->patchHolder(
            $this->makeUser('Consultant'),
            $proposal,
            $holder,
            ['birth_date' => '1990-01-01']
        );

        $response->assertForbidden();
        $this->assertSame('1980-05-14', $holder->fresh()->birth_date);
    }
}

<?php

namespace Tests\Feature;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\ProposalStatusHistory;
use App\Models\User;
use App\Services\WhatsAppConsentHistory;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1646, review fail 09/11 (Vitor): the client withdraws WhatsApp on the
 * public RGPD page while someone in the backoffice has the holder card open and
 * saves a name change. The save used to send the box as the card showed it
 * (ticked) and re-enable the consent the client had just withdrawn.
 * A withdrawal must win over a concurrent save.
 */
class WhatsAppWithdrawalRaceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.default' => 'array']);
        $this->seed(RolesSeeder::class);
        Role::findOrCreate('CreditManager', 'web');
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    /** @return array{0: Proposal, 1: AccountHolder, 2: ProposalRgpdConsent, 3: User} */
    private function make(): array
    {
        foreach (['funding-pending-validation' => 'Pendente de Validação', 'funding-rgpd-rejected' => 'Recusado RGPD'] as $slug => $name) {
            if (! ProposalStatus::where('slug', $slug)->exists()) {
                (new ProposalStatus())->forceFill(['slug' => $slug, 'name' => $name, 'business_sector_id' => 2])->save();
            }
        }
        $staff = tap(User::factory()->create(), fn ($u) => $u->assignRole('CreditManager'));

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => ProposalStatus::where('slug', 'funding-pending-validation')->value('id'),
            'creator_id' => $staff->id,
            'stage' => 'RGPD enviado',
            'priority' => 'media',
            'number' => '9101',
        ]);
        $details = FundingProposal::create([
            'proposal_id' => $proposal->id, 'financing_type' => 'Nova Aquisição', 'requested_capital' => 100000,
        ]);
        $holder = (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name' => 'Teste Sintético',
            'email' => 'sintetico@teste.invalid',
            'phone_number' => '912345678',
            'first_holder' => true,
            'whatsapp_opt_in' => true,
            'whatsapp_opt_in_at' => now()->subDay(),
            'whatsapp_opt_in_source' => AccountHolder::WHATSAPP_SOURCE_RGPD_PAGE,
            'whatsapp_opt_in_text' => AccountHolder::WHATSAPP_CONSENT_TEXT,
        ]);
        $holder->save();
        $consent = (new ProposalRgpdConsent())->forceFill([
            'proposal_id' => $proposal->id,
            'account_holder_id' => $holder->id,
            'client_name' => 'Teste Sintético',
            'client_email' => 'sintetico@teste.invalid',
            'token' => bin2hex(random_bytes(16)),
            'sent_at' => now()->subDay(),
            'signed_at' => now()->subHours(2),
        ]);
        $consent->save();

        return [$proposal->fresh(), $holder->fresh(), $consent, $staff];
    }

    /** The card as the staff member opened it: box ticked, untouched; only the name changes. */
    private function staffSavesName(Proposal $proposal, AccountHolder $holder, User $staff)
    {
        return $this->actingAs($staff)->patch(
            route('process.update-holder', ['proposalId' => $proposal->id, 'holderId' => $holder->id]),
            [
                'name' => 'Teste Sintético Novo',
                'email' => 'sintetico@teste.invalid',
                'phone' => '912345678',
                'whatsapp_opt_in' => true,
                'whatsapp_opt_in_seen' => true,
            ]
        );
    }

    private function staffLines(Proposal $proposal): array
    {
        return ProposalStatusHistory::where('proposal_id', $proposal->id)
            ->where('description', 'like', WhatsAppConsentHistory::PREFIX.'A equipa%')
            ->pluck('description')->all();
    }

    /** Vitor's case: the client withdrew while the card was open; then the card is saved. */
    public function test_a_name_save_from_a_card_opened_before_the_withdrawal_does_not_re_enable_it(): void
    {
        [$proposal, $holder, $consent, $staff] = $this->make();

        $this->post(route('public.rgpd.whatsapp', ['token' => $consent->token]), ['whatsapp_opt_in' => false])->assertRedirect();
        $this->assertFalse((bool) $holder->fresh()->whatsapp_opt_in);

        $this->staffSavesName($proposal, $holder, $staff)->assertSessionHasNoErrors();

        $fresh = $holder->fresh();
        $this->assertSame('Teste Sintético Novo', $fresh->name, 'the name change is kept');
        $this->assertFalse((bool) $fresh->whatsapp_opt_in, 'the client withdrawal wins over the save');
        $this->assertNull($fresh->whatsapp_opt_in_at);
        $this->assertNull($fresh->whatsapp_opt_in_source);
        $this->assertSame([], $this->staffLines($proposal), 'no «a equipa registou» line for a consent nobody gave');
    }

    /**
     * The tighter interleaving: the save loaded the holder (opt-in still on)
     * before the client's withdrawal committed, and writes after it. Simulated by
     * committing the withdrawal at the moment the save takes its proposal lock.
     */
    public function test_a_withdrawal_that_commits_while_the_save_is_in_flight_still_wins(): void
    {
        [$proposal, $holder, , $staff] = $this->make();

        $fired = false;
        DB::listen(function ($query) use (&$fired, $holder) {
            if (! $fired && str_contains($query->sql, 'from `proposals`') && str_contains($query->sql, 'for update')) {
                $fired = true;
                // What the public toggle leaves behind (recordWhatsAppOptIn(false)).
                DB::table('account_holders')->where('id', $holder->id)->update([
                    'whatsapp_opt_in' => false, 'whatsapp_opt_in_at' => null, 'whatsapp_opt_in_by' => null,
                    'whatsapp_opt_in_source' => null, 'whatsapp_opt_in_text' => null, 'whatsapp_opt_in_ip' => null,
                ]);
            }
        });

        $this->staffSavesName($proposal, $holder, $staff)->assertSessionHasNoErrors();

        $this->assertTrue($fired, 'the interleaving hook must have run');
        $fresh = $holder->fresh();
        $this->assertSame('Teste Sintético Novo', $fresh->name);
        $this->assertFalse((bool) $fresh->whatsapp_opt_in, 'the in-flight withdrawal wins');
        $this->assertSame([], $this->staffLines($proposal), 'no history line claiming the team re-enabled it');
    }

    /**
     * Runs $clientWrite at the moment the save takes its proposal lock: the
     * save has already loaded the holder, the client's change lands before
     * the save reads the consent under the holder lock.
     */
    private function duringTheSave(AccountHolder $holder, array $clientWrite): \Closure
    {
        $fired = false;
        DB::listen(function ($query) use (&$fired, $holder, $clientWrite) {
            if (! $fired && str_contains($query->sql, 'from `proposals`') && str_contains($query->sql, 'for update')) {
                $fired = true;
                DB::table('account_holders')->where('id', $holder->id)->update($clientWrite);
            }
        });

        return function () use (&$fired) { return $fired; };
    }

    /**
     * Review 26b50910f (MED): the staff member ticks a box the card showed
     * unticked while the client authorises on the public page. The client's
     * own record must stay (source, date), and no «a equipa registou» line:
     * nothing changed by the staff save. Protects the re-read under the lock.
     */
    public function test_a_staff_tick_does_not_overwrite_a_client_grant_that_landed_during_the_save(): void
    {
        [$proposal, $holder, , $staff] = $this->make();
        $holder->forceFill([
            'whatsapp_opt_in' => false, 'whatsapp_opt_in_at' => null,
            'whatsapp_opt_in_source' => null, 'whatsapp_opt_in_text' => null,
        ])->save();
        $clientAt = now()->subMinute()->startOfSecond();
        $fired = $this->duringTheSave($holder, [
            'whatsapp_opt_in' => true, 'whatsapp_opt_in_at' => $clientAt,
            'whatsapp_opt_in_source' => AccountHolder::WHATSAPP_SOURCE_RGPD_PAGE,
            'whatsapp_opt_in_text' => AccountHolder::WHATSAPP_CONSENT_TEXT,
        ]);

        $this->actingAs($staff)->patch(
            route('process.update-holder', ['proposalId' => $proposal->id, 'holderId' => $holder->id]),
            ['name' => 'Teste Sintético', 'email' => 'sintetico@teste.invalid', 'phone' => '912345678',
                'whatsapp_opt_in' => true, 'whatsapp_opt_in_seen' => false]
        )->assertSessionHasNoErrors();

        $this->assertTrue($fired());
        $fresh = $holder->fresh();
        $this->assertTrue((bool) $fresh->whatsapp_opt_in);
        $this->assertSame(AccountHolder::WHATSAPP_SOURCE_RGPD_PAGE, $fresh->whatsapp_opt_in_source, 'the client record is not relabelled as staff');
        $this->assertEquals($clientAt, $fresh->whatsapp_opt_in_at, 'the client date is kept');
        $this->assertSame([], $this->staffLines($proposal));
    }

    /** Same, the other way: staff unticks while the client withdraws. One withdrawal, not credited to the team. */
    public function test_a_staff_untick_racing_a_client_withdrawal_writes_no_team_line(): void
    {
        [$proposal, $holder, , $staff] = $this->make();
        $fired = $this->duringTheSave($holder, [
            'whatsapp_opt_in' => false, 'whatsapp_opt_in_at' => null, 'whatsapp_opt_in_by' => null,
            'whatsapp_opt_in_source' => null, 'whatsapp_opt_in_text' => null, 'whatsapp_opt_in_ip' => null,
        ]);

        $this->actingAs($staff)->patch(
            route('process.update-holder', ['proposalId' => $proposal->id, 'holderId' => $holder->id]),
            ['name' => 'Teste Sintético', 'email' => 'sintetico@teste.invalid', 'phone' => '912345678',
                'whatsapp_opt_in' => false, 'whatsapp_opt_in_seen' => true]
        )->assertSessionHasNoErrors();

        $this->assertTrue($fired());
        $this->assertFalse((bool) $holder->fresh()->whatsapp_opt_in);
        $this->assertSame([], $this->staffLines($proposal), 'the withdrawal was the client\'s, not the team\'s');
    }

    /** A deliberate change on the card still works: staff unticks, or ticks a box shown unticked. */
    public function test_a_real_change_on_the_card_is_still_applied(): void
    {
        [$proposal, $holder, , $staff] = $this->make();
        $patch = fn (bool $on, bool $seen) => $this->actingAs($staff)->patch(
            route('process.update-holder', ['proposalId' => $proposal->id, 'holderId' => $holder->id]),
            ['name' => 'Teste Sintético', 'email' => 'sintetico@teste.invalid', 'phone' => '912345678',
                'whatsapp_opt_in' => $on, 'whatsapp_opt_in_seen' => $seen]
        );

        $patch(false, true)->assertSessionHasNoErrors();
        $this->assertFalse((bool) $holder->fresh()->whatsapp_opt_in);

        $patch(true, false)->assertSessionHasNoErrors();
        $fresh = $holder->fresh();
        $this->assertTrue((bool) $fresh->whatsapp_opt_in);
        $this->assertSame(AccountHolder::WHATSAPP_SOURCE_STAFF, $fresh->whatsapp_opt_in_source);
        $this->assertCount(2, $this->staffLines($proposal));
    }

    /** Leaving the seen value out would bring the stale-form overwrite back: refused. */
    public function test_the_opt_in_without_the_seen_value_is_refused(): void
    {
        [$proposal, $holder, $consent, $staff] = $this->make();
        $this->post(route('public.rgpd.whatsapp', ['token' => $consent->token]), ['whatsapp_opt_in' => false]);

        $this->actingAs($staff)->patch(
            route('process.update-holder', ['proposalId' => $proposal->id, 'holderId' => $holder->id]),
            ['name' => 'Teste Sintético Novo', 'email' => 'sintetico@teste.invalid', 'phone' => '912345678', 'whatsapp_opt_in' => true]
        )->assertSessionHasErrors('whatsapp_opt_in_seen');

        $this->assertFalse((bool) $holder->fresh()->whatsapp_opt_in);
    }
}

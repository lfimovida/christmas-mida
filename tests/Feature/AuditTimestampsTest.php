<?php

namespace Tests\Feature;

use App\Console\Commands\BackfillGcAssignments;
use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\CancellationDebtBalance;
use App\Models\FundingProposal;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100142 — `DB::table()->update()` does not stamp `updated_at` (only the
 * Eloquent builder does, via addUpdatedAtColumn()).
 *
 * Two consequences this pins down:
 *
 *  - A row that WAS changed must say so. A purged note that is
 *    timestamp-identical to one never touched cannot evidence a right-to-
 *    erasure action, and a money ledger row must not change value silently.
 *  - A row changed by a BACKFILL must not say so. The Gestora de Crédito sorts
 *    and scans her list by updated_at, so a bulk reassignment that restamped
 *    every row would make the whole backlog read as freshly modified.
 */
class AuditTimestampsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesSeeder::class);
        foreach (['CEO', 'CreditManager', 'CreditTeamManager', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
    }

    // ---------------------------------------------------------------
    // RGPD purge — the timestamp must move
    // ---------------------------------------------------------------

    public function test_rgpd_withdrawal_stamps_updated_at_on_purged_process_notes(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();

        $stale = Carbon::parse('2026-01-05 09:00:00');
        DB::table('process_notes')->insert([
            'proposal_id' => $proposal->id,
            'user_id'     => $proposal->creator_id,
            'note'        => 'A cliente Joana Martins pediu para ligar depois das 18h.',
            'created_at'  => $stale,
            'updated_at'  => $stale,
        ]);

        $result = RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));
        $this->assertSame(RgpdConsentWithdrawalService::RESULT_OK, $result);

        $note = DB::table('process_notes')->where('proposal_id', $proposal->id)->first();

        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $note->note);
        $this->assertTrue(
            Carbon::parse($note->updated_at)->greaterThan($stale),
            'The purged note kept its original updated_at, so the erasure left no evidence of when it happened.'
        );
    }

    public function test_rgpd_withdrawal_stamps_updated_at_on_purged_status_histories(): void
    {
        [$proposal, $consent] = $this->makeConsentedProcess();

        $stale = Carbon::parse('2026-01-05 09:00:00');
        DB::table('proposal_status_histories')->insert([
            'proposal_id'        => $proposal->id,
            'proposal_status_id' => $proposal->proposal_status_id,
            'user_id'            => $proposal->creator_id,
            'description'        => 'Documentação rejeitada. Nota: o IRS da Joana Martins está ilegível.',
            'created_at'         => $stale,
            'updated_at'         => $stale,
        ]);

        $result = RgpdConsentWithdrawalService::withdraw($consent, '245678913', Request::create('/', 'POST'));
        $this->assertSame(RgpdConsentWithdrawalService::RESULT_OK, $result);

        $row = DB::table('proposal_status_histories')
            ->where('proposal_id', $proposal->id)
            ->where('created_at', $stale)
            ->first();

        $this->assertSame(RgpdConsentWithdrawalService::PURGED_DESCRIPTION_NOTE, $row->description);
        $this->assertTrue(
            Carbon::parse($row->updated_at)->greaterThan($stale),
            'The purged status history kept its original updated_at, so the erasure left no evidence of when it happened.'
        );
    }

    // ---------------------------------------------------------------
    // Money ledger — the timestamp must move
    // ---------------------------------------------------------------

    public function test_ledger_recalculation_stamps_updated_at_on_rewritten_rows(): void
    {
        $agent = User::factory()->create();
        $agent->assignRole('Consultant');

        $stale = Carbon::parse('2026-02-11 14:30:00');

        $first = CancellationDebtBalance::create([
            'user_id'       => $agent->id,
            'entry_type'    => 'debt_created',
            'amount'        => 100.0,
            'balance_after' => 100.0,
        ]);
        $second = CancellationDebtBalance::create([
            'user_id'       => $agent->id,
            'entry_type'    => 'debt_created',
            'amount'        => 50.0,
            // Deliberately wrong, so recalculateBalancesFor() has to rewrite it.
            'balance_after' => 999.0,
        ]);

        DB::table('cancellation_debt_balances')
            ->whereIn('id', [$first->id, $second->id])
            ->update(['created_at' => $stale, 'updated_at' => $stale]);

        CancellationDebtBalance::recalculateBalancesFor($agent->id);

        $rewritten = DB::table('cancellation_debt_balances')->where('id', $second->id)->first();
        $untouched = DB::table('cancellation_debt_balances')->where('id', $first->id)->first();

        $this->assertEqualsWithDelta(150.0, (float) $rewritten->balance_after, 0.001);
        $this->assertTrue(
            Carbon::parse($rewritten->updated_at)->greaterThan($stale),
            'A money ledger row changed value without stamping updated_at.'
        );

        // The row whose balance was already correct is not rewritten at all.
        $this->assertTrue(
            Carbon::parse($untouched->updated_at)->equalTo($stale),
            'A ledger row that did not change value should not be restamped.'
        );
    }

    // ---------------------------------------------------------------
    // GC backfill — the timestamp must NOT move
    // ---------------------------------------------------------------

    public function test_gc_backfill_does_not_restamp_updated_at(): void
    {
        $gc = User::factory()->create();
        $gc->assignRole('CreditTeamManager');

        $status = $this->ensureStatus('funding-pending-validation', 'Pendente de Validação');

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $gc->id,
            'stage'              => 'Simulação banco',
            'priority'           => 'media',
            'number'             => '9101',
        ]);

        $stale = Carbon::parse('2025-11-02 08:15:00');
        DB::table('proposals')->where('id', $proposal->id)->update([
            'credit_manager_id' => null,
            'created_at'        => $stale,
            'updated_at'        => $stale,
        ]);

        $this->artisan(BackfillGcAssignments::class, ['gcUserId' => $gc->id])
            ->assertExitCode(0);

        $row = DB::table('proposals')->where('id', $proposal->id)->first();

        $this->assertSame($gc->id, (int) $row->credit_manager_id, 'The backfill did not assign the process.');
        $this->assertTrue(
            Carbon::parse($row->updated_at)->equalTo($stale),
            'The GC backfill restamped updated_at, so every reassigned process now reads as freshly modified in the Gestora list.'
        );
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function ensureStatus(string $slug, string $name): ProposalStatus
    {
        if (!ProposalStatus::where('slug', $slug)->exists()) {
            (new ProposalStatus())->forceFill([
                'slug'               => $slug,
                'name'               => $name,
                'business_sector_id' => 2,
            ])->save();
        }

        return ProposalStatus::where('slug', $slug)->first();
    }

    private function makeConsentedProcess(): array
    {
        $this->ensureStatus('funding-pending-validation', 'Pendente de Validação');
        $this->ensureStatus('funding-rgpd-rejected', 'Recusado RGPD');

        $status  = ProposalStatus::where('slug', 'funding-pending-validation')->first();
        $creator = User::factory()->create();
        $creator->assignRole('CreditManager');

        $proposal = Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $creator->id,
            'stage'              => 'Simulação banco',
            'priority'           => 'media',
            'number'             => '9002',
        ]);

        $details = FundingProposal::create([
            'proposal_id'       => $proposal->id,
            'financing_type'    => 'Crédito Pessoal',
            'requested_capital' => 100000,
        ]);

        (new AccountHolder())->forceFill([
            'funding_proposal_id' => $details->id,
            'name'                => 'Joana Martins',
            'email'               => 'joana@teste.pt',
            'phone_number'        => '912345678',
            'first_holder'        => true,
        ])->save();

        $consent = new ProposalRgpdConsent();
        $consent->forceFill([
            'proposal_id'  => $proposal->id,
            'client_name'  => 'Joana Martins',
            'client_email' => 'joana@teste.pt',
            'client_nif'   => '245678913',
            'token'        => bin2hex(random_bytes(16)),
            'sent_at'      => now()->subDay(),
            'signed_at'    => now()->subHours(2),
        ])->save();

        return [$proposal->fresh(), $consent->fresh()];
    }
}

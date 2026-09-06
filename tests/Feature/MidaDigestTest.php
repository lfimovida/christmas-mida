<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\FundingRequiredDocument;
use App\Models\GeneralSetting;
use App\Models\Lead;
use App\Models\Proposal;
use App\Models\RvsSnapshotReceipt;
use App\Models\User;
use App\Services\MidaDigest\MidaDigestService;
use App\Support\MidaAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The digest — the one place where Mida speaks first.
 *
 * Every line she raises links to a screen, so the danger is exactly the danger
 * of every dashboard in this platform: a count computed over more rows than the
 * viewer may see. Each test below therefore seeds a SECOND consultant whose
 * records must never reach the first one's digest; without that second person
 * the assertions still pass with the scoping deleted, which is how a dropped
 * `where` reaches production.
 *
 * The cap is tested for the same reason it exists: the bubble sits on a floating
 * button, so three lines is the whole budget no matter how much is wrong.
 */
class MidaDigestTest extends TestCase
{
    use RefreshDatabase;

    private User $agent;
    private User $otherAgent;
    private MidaDigestService $service;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['CEO', 'SuperAdmin', 'Consultant'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        config()->set('services.mida.enabled', true);

        GeneralSetting::updateOrCreate(['key' => 'mida_visibility'], [
            'value' => MidaAccess::MODE_ALL,
            'type' => 'string',
        ]);
        GeneralSetting::updateOrCreate(['key' => 'mida_visible_roles'], [
            'value' => json_encode(MidaAccess::DEFAULT_ROLES),
            'type' => 'json',
        ]);

        $this->agent = User::factory()->create(['can_access_insurance' => true]);
        $this->agent->assignRole('Consultant');

        $this->otherAgent = User::factory()->create(['can_access_insurance' => true]);
        $this->otherAgent->assignRole('Consultant');

        $this->service = app(MidaDigestService::class);

        Cache::flush();
    }

    private function staleLeadFor(User $user, int $count = 1): void
    {
        for ($i = 0; $i < $count; $i++) {
            $lead = Lead::create([
                'name' => 'Lead ' . $user->id . '-' . $i,
                'status' => 'novo',
                'owner_id' => $user->id,
                'assigned_consultant_id' => $user->id,
                'last_contacted_at' => null,
            ]);

            // created_at is not fillable; the item only counts leads that have
            // existed long enough to have been called, so it has to be aged.
            Lead::where('id', $lead->id)->update(['created_at' => now()->subDays(30)]);
        }
    }

    private function overdueReceiptFor(User $user, string $policyNumber): void
    {
        RvsSnapshotReceipt::create([
            'report' => 'overdue',
            'policy_number' => $policyNumber,
            'owner_user_id' => $user->id,
            'holder_name' => 'Titular ' . $policyNumber,
            'premium_total' => 100,
            'due_date' => now()->subDays(45)->toDateString(),
            'days_overdue' => 45,
        ]);
    }

    /**
     * A credit process belonging to $user with one document still awaiting
     * review — the exact predicate the digest counts.
     */
    private function pendingDocumentFor(User $user): void
    {
        $slot = FundingRequiredDocument::firstOrCreate(
            ['financing_type' => 'Nova Aquisição', 'title' => 'Recibo de vencimento'],
            ['order' => 1, 'is_required' => true, 'is_per_holder' => true]
        );

        $proposal = Proposal::factory()->credit()->create(['creator_id' => $user->id]);

        Document::create([
            'proposal_id' => $proposal->id,
            'funding_required_document_id' => $slot->id,
            'review_status' => 'pending',
            'name' => 'recibo.pdf',
        ]);
    }

    /** One unread database notification, without going through a Notification class. */
    private function unreadNotificationFor(User $user): void
    {
        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(),
            'type' => 'App\\Notifications\\TestNotification',
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'data' => json_encode(['message' => 'teste']),
            'read_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function keys(User $user): array
    {
        return array_column($this->service->forUser($user), 'key');
    }

    // ---------------------------------------------------------------- SCOPING --

    public function test_a_stale_lead_of_another_agent_never_reaches_my_digest(): void
    {
        $this->staleLeadFor($this->otherAgent, 2);

        $this->assertNotContains('leads_no_contact', $this->keys($this->agent));

        Cache::flush();
        $this->assertContains('leads_no_contact', $this->keys($this->otherAgent));
    }

    public function test_an_overdue_policy_of_another_agent_never_reaches_my_digest(): void
    {
        $this->overdueReceiptFor($this->otherAgent, 'AP-999');

        $this->assertNotContains('policies_overdue', $this->keys($this->agent));

        Cache::flush();
        $this->assertContains('policies_overdue', $this->keys($this->otherAgent));
    }

    public function test_a_recently_contacted_lead_is_not_late(): void
    {
        $lead = Lead::create([
            'name' => 'Lead fresca',
            'status' => 'novo',
            'owner_id' => $this->agent->id,
            'assigned_consultant_id' => $this->agent->id,
            'last_contacted_at' => now(),
        ]);
        Lead::where('id', $lead->id)->update(['created_at' => now()->subDays(30)]);

        $this->assertNotContains('leads_no_contact', $this->keys($this->agent));
    }

    public function test_a_won_or_lost_lead_is_not_late(): void
    {
        foreach (['ganho', 'perdido'] as $status) {
            $lead = Lead::create([
                'name' => 'Lead ' . $status,
                'status' => $status,
                'owner_id' => $this->agent->id,
                'assigned_consultant_id' => $this->agent->id,
                'last_contacted_at' => null,
            ]);
            Lead::where('id', $lead->id)->update(['created_at' => now()->subDays(30)]);
        }

        $this->assertNotContains('leads_no_contact', $this->keys($this->agent));
    }

    public function test_a_pending_document_of_another_agents_process_never_reaches_my_digest(): void
    {
        $this->pendingDocumentFor($this->otherAgent);

        $this->assertNotContains('process_documents_pending', $this->keys($this->agent));

        Cache::flush();
        $this->assertContains('process_documents_pending', $this->keys($this->otherAgent));
    }

    public function test_the_insurance_item_is_skipped_for_a_user_without_insurance_access(): void
    {
        $walled = User::factory()->create(['can_access_insurance' => false]);
        $walled->assignRole('Consultant');
        $this->overdueReceiptFor($walled, 'AP-100');

        $this->assertNotContains('policies_overdue', $this->keys($walled));
    }

    // -------------------------------------------------------------------- CAP --

    public function test_the_digest_never_returns_more_than_three_items(): void
    {
        // Four separate items would qualify; only three may come out.
        $this->staleLeadFor($this->agent, 4);
        $this->overdueReceiptFor($this->agent, 'AP-1');
        $this->overdueReceiptFor($this->agent, 'AP-2');
        $this->pendingDocumentFor($this->agent);
        $this->unreadNotificationFor($this->agent);

        $items = $this->service->forUser($this->agent);

        $this->assertCount(MidaDigestService::MAX_ITEMS, $items);
        $this->assertSame(3, MidaDigestService::MAX_ITEMS);

        // The three that survive are the warnings, not the notification count.
        $this->assertNotContains('notifications_unread', array_column($items, 'key'));
    }

    public function test_warnings_come_before_information(): void
    {
        $this->staleLeadFor($this->agent, 1);
        $this->overdueReceiptFor($this->agent, 'AP-1');

        $severities = array_column($this->service->forUser($this->agent), 'severity');
        $sorted = $severities;
        usort($sorted, fn ($a, $b) => ($b === 'warn' ? 1 : 0) <=> ($a === 'warn' ? 1 : 0));

        $this->assertSame($sorted, $severities);
    }

    // ------------------------------------------------------------------ SHAPE --

    public function test_every_item_carries_key_text_url_and_severity(): void
    {
        $this->staleLeadFor($this->agent, 1);

        foreach ($this->service->forUser($this->agent) as $item) {
            $this->assertArrayHasKey('key', $item);
            $this->assertArrayHasKey('text', $item);
            $this->assertArrayHasKey('url', $item);
            $this->assertContains($item['severity'], ['info', 'warn']);
            $this->assertNotSame('', trim($item['text']));
        }
    }

    public function test_the_text_never_carries_a_client_name(): void
    {
        $this->overdueReceiptFor($this->agent, 'AP-1');
        $this->staleLeadFor($this->agent, 1);

        $text = implode(' ', array_column($this->service->forUser($this->agent), 'text'));

        $this->assertStringNotContainsString('Titular', $text);
        $this->assertStringNotContainsString('Lead ', $text);
        $this->assertStringNotContainsString('AP-1', $text);
    }

    // -------------------------------------------------------------- ENDPOINT --

    public function test_the_endpoint_returns_the_callers_own_digest(): void
    {
        $this->staleLeadFor($this->agent, 1);

        $this->actingAs($this->agent)
            ->getJson('/web-api/mida/digest')
            ->assertOk()
            ->assertJsonStructure(['items' => [['key', 'text', 'url', 'severity']]]);

        $this->actingAs($this->otherAgent)
            ->getJson('/web-api/mida/digest')
            ->assertOk()
            ->assertJsonCount(0, 'items');
    }

    public function test_the_digest_is_cached_per_user(): void
    {
        $this->staleLeadFor($this->agent, 1);

        $first = $this->service->forUser($this->agent);
        $this->staleLeadFor($this->agent, 3);
        $this->assertSame($first, $this->service->forUser($this->agent));

        MidaDigestService::forget($this->agent);
        $this->assertNotSame($first, $this->service->forUser($this->agent));
    }
}

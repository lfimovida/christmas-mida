<?php

namespace Tests\Feature\Mida;

use App\Models\GeneralSetting;
use App\Models\MidaMeeting;
use App\Models\User;
use App\Policies\MidaMeetingFinancePolicy;
use App\Services\MidaMeet\Finance\FinancialSummary;
use App\Services\MidaMeet\Finance\MeetingFinance;
use App\Services\MidaMeet\Finance\Tariff;
use App\Support\MidaMeetingAccess;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

final class MidaMeetingFinancialPanelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        foreach (['CEO', 'SuperAdmin', 'CreditManager'] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    private function user(string $role): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->assignRole($role);

        return $user;
    }

    private function meeting(User $user, int $chars = 100, string $at = '2026-10-13'): MidaMeeting
    {
        return MidaMeeting::create([
            'uuid' => fake()->uuid(), 'generation' => 'synthetic-generation',
            'title' => 'Synthetic financial meeting', 'platform' => 'zoom', 'status' => 'ended',
            'variant' => 'web_gpu', 'requested_by' => $user->id,
            'callback_token_hash' => hash('sha256', 'synthetic'),
            'usage' => ['sessions' => [['session' => 'synthetic-generation', 'stt_seconds' => 0, 'llm_tokens' => 0,
                'recall_seconds' => 0, 'operations' => ['tts' => [
                    'provider' => 'fixture', 'service' => 'tts', 'model' => 'synthetic', 'chars' => $chars, 'at' => $at,
                ]]]]],
        ]);
    }

    public function test_financial_access_is_closed_for_ceo_and_superadmin_without_gate_bypass(): void
    {
        $ceo = $this->user('CEO');
        $super = $this->user('SuperAdmin');
        $meeting = $this->meeting($ceo);
        $policy = app(MidaMeetingFinancePolicy::class);
        $this->assertTrue($policy->viewAny($ceo)->denied());
        $this->assertTrue($policy->viewAny($super)->denied());
        $this->actingAs($ceo)->get(route('mida-meetings.index'))->assertInertia(fn (Assert $page) => $page->where('finance', null));
        $this->get(route('mida-meetings.show', $meeting->uuid))->assertInertia(fn (Assert $page) => $page->where('finance', null));
        $this->getJson(route('mida-meetings.state', $meeting->uuid))->assertJsonPath('finance', null);
        $this->actingAs($super)->get(route('mida-meetings.show', $meeting->uuid))->assertForbidden();
    }

    public function test_monthly_query_counts_only_latest_visible_meeting_quote_and_frozen_prices(): void
    {
        $owner = $this->user('CEO');
        $other = $this->user('CreditManager');
        $mine = $this->meeting($owner);
        $theirs = $this->meeting($other, 500);
        MeetingFinance::provision(new Tariff('fixture', 'tts', 'synthetic', 'character', 'EUR', '0.01', provenance: 'synthetic'));
        $ledger = new MeetingFinance;
        $ledger->capture($mine);
        $ledger->capture($theirs);
        $usage = $mine->usage;
        $usage['sessions'][0]['operations']['tts']['chars'] = 200;
        $mine->forceFill(['usage' => $usage])->save();
        $ledger->capture($mine);
        $summary = (new FinancialSummary)->month(MidaMeeting::where('requested_by', $owner->id), '2026-10');
        $this->assertSame(['EUR' => '2.00'], $summary['totals']);
        $this->assertCount(1, $summary['lines']);
        $this->assertSame($mine->uuid, $summary['lines'][0]['measurement']['meeting_id']);
    }

    public function test_test_only_financial_grant_preserves_meeting_visibility_and_validates_month(): void
    {
        GeneralSetting::updateOrCreate(['key' => MidaMeetingAccess::SETTING_KEY], ['value' => json_encode(['CEO', 'CreditManager']), 'type' => 'json']);
        $user = $this->user('CreditManager');
        $mine = $this->meeting($user);
        $other = $this->meeting($this->user('CEO'));
        $this->app->instance(MidaMeetingFinancePolicy::class, new class extends MidaMeetingFinancePolicy
        {
            public function viewAny(User $user): Response
            {
                return Response::allow();
            }
        });
        $this->actingAs($user)->get(route('mida-meetings.show', $mine->uuid))
            ->assertInertia(fn (Assert $page) => $page->where('finance.cost_status', 'unknown'));
        $this->get(route('mida-meetings.show', $other->uuid))->assertForbidden();
        $this->getJson(route('mida-meetings.state', $other->uuid))->assertForbidden();
        $this->getJson(route('mida-meetings.index', ['month' => 'invalid']))->assertUnprocessable();
    }
}

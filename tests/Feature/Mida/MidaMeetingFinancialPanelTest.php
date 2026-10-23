<?php

namespace Tests\Feature\Mida;

use App\Models\GeneralSetting;
use App\Models\MidaMeeting;
use App\Models\User;
use App\Policies\MidaMeetingFinancePolicy;
use App\Policies\MidaMeetingPolicy;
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
        foreach (['CEO', 'SuperAdmin', 'CreditManager', 'Consultant', 'FinancialDirector', 'MarketingDirector'] as $role) {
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

    public function test_ceo_can_read_finance_and_superadmin_only_aggregates_without_gate_bypass(): void
    {
        $ceo = $this->user('CEO');
        $super = $this->user('SuperAdmin');
        $meeting = $this->meeting($ceo);
        $other = $this->meeting($this->user('CreditManager'), 500);
        $meeting->forceFill(['title' => 'Private CEO title', 'join_url' => 'https://zoom.us/j/private',
            'participants' => ['Private participant'], 'minutes' => 'Private minutes'])->save();
        MeetingFinance::provision(new Tariff('fixture', 'tts', 'synthetic', 'character', 'EUR', '0.01', provenance: 'synthetic'));
        app(MeetingFinance::class)->capture($meeting);
        app(MeetingFinance::class)->capture($other);
        $policy = app(MidaMeetingFinancePolicy::class);
        $this->assertTrue($policy->viewAny($ceo)->allowed());
        $this->assertTrue($policy->viewAny($super)->allowed());
        $this->assertTrue($policy->view($super, $meeting)->denied());
        $this->assertTrue(app(MidaMeetingPolicy::class)->view($super, $meeting)->denied());
        $this->actingAs($ceo)->get(route('mida-meetings.index', ['month' => '2026-10']))
            ->assertInertia(fn (Assert $page) => $page->where('finance.totals.EUR', '6.00'));
        $this->get(route('mida-meetings.show', $other->uuid))
            ->assertInertia(fn (Assert $page) => $page->where('finance.totals.EUR', '5.00'));
        $this->getJson(route('mida-meetings.state', $meeting->uuid))->assertJsonPath('finance.totals.EUR', '1.00');
        $this->actingAs($super)->get(route('mida-meetings.finance', ['month' => '2026-10']))
            ->assertInertia(fn (Assert $page) => $page->component('Mida/Financeiro/Index')
                ->where('finance.totals.EUR', '6.00')->has('finance.lines', 1)
                ->where('routeAccess.midaMeetingFinance', true)->where('routeAccess.midaMeetings', false)
                ->missing('live')->missing('finished')->missing('meeting'));
        $response = $this->getJson(route('mida-meetings.finance-state', ['month' => '2026-10', 'uuid' => $meeting->uuid]))
            ->assertOk()->assertJsonPath('finance.totals.EUR', '6.00')->assertJsonCount(1, 'finance.lines');
        foreach ([$meeting->uuid, $other->uuid, 'Private CEO title', 'Private participant', 'Private minutes',
            'https://zoom.us/j/private', 'meeting_id', 'generation', 'requested_by', 'participants', '"tariff"'] as $private) {
            $this->assertStringNotContainsString($private, $response->getContent());
        }
        $this->get(route('mida-meetings.index'))->assertForbidden();
        $this->actingAs($super)->get(route('mida-meetings.show', $meeting->uuid))->assertForbidden();
        foreach ([$meeting, $other] as $privateMeeting) {
            $this->getJson(route('mida-meetings.state', $privateMeeting->uuid))->assertForbidden();
            foreach (MidaMeeting::ARTIFACTS as $kind) {
                $this->get(route('mida-meetings.artifact', [$privateMeeting->uuid, $kind]))->assertForbidden();
            }
            $this->postJson(route('mida-meetings.action', $privateMeeting->uuid), ['action' => 'mute'])->assertForbidden();
            $this->getJson('/mida/financeiro/'.$privateMeeting->uuid)->assertNotFound();
        }
        $this->getJson('/mida/financeiro/exportacao')->assertNotFound();
    }

    public function test_financial_urls_require_read_roles_and_never_grant_write_operations(): void
    {
        foreach (['CreditManager', 'Consultant', 'FinancialDirector', 'MarketingDirector'] as $role) {
            $other = $this->user($role);
            $this->actingAs($other)->get(route('mida-meetings.finance'))->assertForbidden();
            $this->getJson(route('mida-meetings.finance-state'))->assertForbidden();
            $this->assertTrue(app(MidaMeetingFinancePolicy::class)->viewAny($other)->denied());
        }
        foreach (['CEO', 'SuperAdmin'] as $role) {
            $this->actingAs($this->user($role));
            $this->getJson(route('mida-meetings.finance-state', ['month' => 'invalid']))->assertUnprocessable();
            foreach (['postJson', 'putJson', 'patchJson', 'deleteJson'] as $method) {
                $this->{$method}(route('mida-meetings.finance'), [])->assertStatus(405);
                $this->{$method}(route('mida-meetings.finance-state'), [])->assertStatus(405);
            }
            foreach (['tarifas', 'faturas', 'reconciliacoes', 'alertas', 'limites', 'descontos', 'configuracoes'] as $operation) {
                $this->postJson('/mida/financeiro/'.$operation, [])->assertNotFound();
            }
        }
    }

    public function test_authorized_meeting_owner_without_financial_role_never_receives_finance(): void
    {
        GeneralSetting::updateOrCreate(['key' => MidaMeetingAccess::SETTING_KEY], ['value' => json_encode(['CEO', 'CreditManager']), 'type' => 'json']);
        $owner = $this->user('CreditManager');
        $mine = $this->meeting($owner);
        $other = $this->meeting($this->user('CEO'));
        $this->actingAs($owner)->get(route('mida-meetings.index'))
            ->assertInertia(fn (Assert $page) => $page->where('finance', null)->where('routeAccess.midaMeetingFinance', false));
        $this->getJson(route('mida-meetings.state', $mine->uuid))->assertJsonPath('finance', null);
        $this->getJson(route('mida-meetings.state', $other->uuid))->assertForbidden();
        $this->getJson(route('mida-meetings.finance-state'))->assertForbidden();
    }

    public function test_finance_does_not_expand_an_explicit_superadmin_meeting_scope(): void
    {
        GeneralSetting::updateOrCreate(['key' => MidaMeetingAccess::SETTING_KEY], ['value' => json_encode(['CEO', 'SuperAdmin']), 'type' => 'json']);
        $super = $this->user('SuperAdmin');
        $mine = $this->meeting($super);
        $other = $this->meeting($this->user('CEO'));
        $this->actingAs($super)->getJson(route('mida-meetings.state', $mine->uuid))->assertOk();
        $this->getJson(route('mida-meetings.state', $other->uuid))->assertForbidden();
        $this->get(route('mida-meetings.artifact', [$other->uuid, 'minutes']))->assertForbidden();
        $this->postJson(route('mida-meetings.action', $other->uuid), ['action' => 'mute'])->assertForbidden();
    }

    public function test_finance_requires_authentication(): void
    {
        $this->get(route('mida-meetings.finance'))->assertRedirect(route('login'));
        $this->getJson(route('mida-meetings.finance-state'))->assertUnauthorized();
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

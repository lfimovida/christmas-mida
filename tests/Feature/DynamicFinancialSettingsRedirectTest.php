<?php

namespace Tests\Feature;

use App\Models\GeneralSetting;
use App\Models\User;
use App\Services\CreditSimulatorSettings;
use App\Services\DynamicSettings\DynamicSettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class DynamicFinancialSettingsRedirectTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.dynamic_financial_settings' => true]); // LF-100597
        $this->withoutVite();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::findOrCreate('CEO', 'web');
        Role::findOrCreate('SuperAdmin', 'web');
        config(['dynamic_financial_settings.euribor_frequency' => 'monthly_average']);
    }

    private function actor(): User
    {
        $actor = User::factory()->create();
        $actor->assignRole('CEO');

        return $actor;
    }

    private function proposal(array $overrides = [])
    {
        return app(DynamicSettingService::class)->record(array_replace([
            'provider' => 'bpstat', 'variable_key' => 'rates.euribor_6m', 'unit' => 'percent',
            'value' => '2.8500', 'source_identifier' => '13168438',
            'source_url' => 'https://bpstat.bportugal.pt/serie/13168438',
            'reference_date' => now('UTC')->subMonthNoOverflow()->endOfMonth()->format('Y-m-d'),
            'publication_date' => null, 'fetched_at' => now('UTC'),
            'metadata' => ['frequency' => 'monthly_average'],
        ], $overrides));
    }

    public static function fiscalReviews(): iterable
    {
        foreach (['imt_hpp_continente', 'selo'] as $key) {
            foreach (['listing', 'decision', 'external', 'absent'] as $referer) {
                yield $key.' / '.$referer => [$key, $referer];
            }
        }
    }

    #[DataProvider('fiscalReviews')]
    public function test_fiscal_review_redirects_to_canonical_proposal_without_applying_values(string $key, string $referer): void
    {
        $actor = $this->actor();
        $proposal = $this->proposal([
            'provider' => 'dre', 'variable_key' => $key, 'unit' => 'review_required', 'value' => null,
            'source_identifier' => 'Lei SINTETICA PR430/2026',
            'source_url' => 'https://files.diariodarepublica.pt/1s/2026/09/18000/0000100002.pdf',
            'metadata' => ['evidence' => 'CIMT e imposto do selo', 'raw_hash' => str_repeat('a', 64), 'effective_date' => null],
        ]);
        $before = CreditSimulatorSettings::all();
        $housingBefore = GeneralSetting::getValue('vh_default_euribor');
        $decisionUrl = route('admin.dynamic-settings.decide', $proposal->id);
        $canonicalUrl = route('admin.dynamic-settings.index', ['proposal' => $proposal->id]);
        $headers = ['X-Inertia' => 'true'];
        if ($referer !== 'absent') {
            $headers['Referer'] = match ($referer) {
                'listing' => route('admin.dynamic-settings.index'),
                'decision' => $decisionUrl,
                'external' => 'https://example.invalid/previous',
            };
        }

        $response = $this->actingAs($actor)
            ->withSession(['_previous' => ['url' => $decisionUrl]])
            ->withHeaders($headers)
            ->post($decisionUrl, ['action' => 'review', 'note' => 'Validação sintética']);

        // Assert the destination before the status to expose unsafe back() targets.
        $response->assertRedirect($canonicalUrl)->assertStatus(303)->assertSessionHas('success');
        $proposal->refresh();
        $this->assertSame('reviewed', $proposal->status);
        $this->assertSame('Validação sintética', $proposal->decision_note);
        $this->assertSame($actor->id, $proposal->decided_by);
        $this->assertNotNull($proposal->decided_at);
        $this->assertNull($proposal->applied_value);
        $this->assertSame($before, CreditSimulatorSettings::all());
        $this->assertSame($housingBefore, GeneralSetting::getValue('vh_default_euribor'));
        $this->assertDatabaseCount('credit_simulator_setting_audits', 0);
        $this->flushHeaders();
        $this->get($canonicalUrl)->assertOk()->assertInertia(fn ($page) => $page
            ->component('Admin/DynamicSettings')
            ->where('selectedProposal', $proposal->id)
            ->where('proposals.data.0.status', 'reviewed')
            ->where('proposals.data.0.decision_note', 'Validação sintética')
            ->where('proposals.data.0.decider', $actor->name)
            ->where('proposals.data.0.applied_value', null));
    }

    public static function rateDecisions(): iterable
    {
        yield 'approve' => ['approve', 'approved', 2.85];
        yield 'reject' => ['reject', 'rejected', 2.75];
    }

    #[DataProvider('rateDecisions')]
    public function test_approve_and_reject_use_the_same_canonical_redirect(string $action, string $status, float $expected): void
    {
        $proposal = $this->proposal();
        $decisionUrl = route('admin.dynamic-settings.decide', $proposal->id);
        $this->actingAs($this->actor())->withHeaders(['X-Inertia' => 'true', 'Referer' => $decisionUrl])
            ->post($decisionUrl, ['action' => $action])
            ->assertRedirect(route('admin.dynamic-settings.index', ['proposal' => $proposal->id]))->assertStatus(303);
        $this->assertSame($status, $proposal->fresh()->status);
        $this->assertSame($expected, (float) CreditSimulatorSettings::all()['rates.euribor_6m']);
    }

    public function test_stale_decision_redirects_canonically_and_keeps_the_warning(): void
    {
        $proposal = $this->proposal();
        CreditSimulatorSettings::put(['rates.euribor_6m' => 3.1], null);
        $decisionUrl = route('admin.dynamic-settings.decide', $proposal->id);
        $this->actingAs($this->actor())->withHeaders(['X-Inertia' => 'true', 'Referer' => $decisionUrl])
            ->post($decisionUrl, ['action' => 'approve'])
            ->assertRedirect(route('admin.dynamic-settings.index', ['proposal' => $proposal->id]))
            ->assertStatus(303)->assertSessionHas('warning');
        $this->assertSame('stale', $proposal->fresh()->status);
        $this->assertSame(3.1, (float) CreditSimulatorSettings::all()['rates.euribor_6m']);
    }
}

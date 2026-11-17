<?php

namespace Tests\Feature;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalRgpdConsent;
use App\Models\ProposalStatus;
use App\Models\User;
use App\Services\RgpdConsentWithdrawalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * LF-100502: `rgpd:backfill-purged-consents` deixa os consentimentos purgados
 * antes de 31/08 iguais aos de hoje (NIF a null, …) e não toca em mais nada.
 * Dados sintéticos.
 */
class BackfillPurgedRgpdConsentsTest extends TestCase
{
    use RefreshDatabase;

    private const NIF = '299999998';
    private const NAME = 'Zulmira Sintética';
    private const EMAIL = 'zulmira.sintetica@example.test';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'financiamentos']);
        $this->user = User::factory()->create();
    }

    private function makeProposal(): Proposal
    {
        $status = new ProposalStatus();
        $status->forceFill(['slug' => 'funding-pending-validation-' . uniqid(), 'name' => 'x', 'business_sector_id' => 2])->save();

        return Proposal::create([
            'business_sector_id' => 2,
            'proposal_status_id' => $status->id,
            'creator_id'         => $this->user->id,
            'stage'              => 'Recusado RGPD',
            'priority'           => 'media',
        ]);
    }

    private function consent(?Proposal $p, array $attrs): ProposalRgpdConsent
    {
        return ProposalRgpdConsent::create($attrs + [
            'proposal_id'  => $p?->id,
            'client_email' => self::EMAIL,
            'client_name'  => self::NAME,
            'client_nif'   => self::NIF,
            'sent_at'      => now()->subMonths(3),
            'signed_at'    => now()->subMonths(3),
        ]);
    }

    /** @return array<string, ProposalRgpdConsent> */
    private function scenario(): array
    {
        // Retirada antiga (pré-31/08): o titular que retirou e o co-titular,
        // ambos «Removido», com o NIF real; o co-titular ainda com telefone,
        // user agent, empresa e marketing autorizado.
        $old = $this->makeProposal();
        $withdrawer = $this->consent($old, [
            'client_name'  => RgpdConsentWithdrawalService::PURGED_PLACEHOLDER,
            'client_email' => RgpdConsentWithdrawalService::PURGED_PLACEHOLDER,
            'rejected_at'  => now()->subMonths(2),
            'rejected_ip'  => '10.0.0.1',
        ]);
        $coHolder = $this->consent($old, [
            'client_name'       => RgpdConsentWithdrawalService::PURGED_PLACEHOLDER,
            'client_email'      => RgpdConsentWithdrawalService::PURGED_PLACEHOLDER,
            'client_nif'        => '288888880',
            'client_phone'      => '910000000',
            'signed_user_agent' => 'Mozilla/5.0 sintético',
            'company_name'      => 'Empresa Sintética Lda',
            'company_nif'       => '500000000',
            'company_email'     => 'geral@empresa.example.test',
            'marketing_consent' => true,
            'marketing_consent_at' => now()->subMonths(3),
        ]);

        // Consentimento válido (assinado, não retirado) noutro processo.
        $live = $this->consent($this->makeProposal(), []);

        // Já purgado hoje: nada por fazer.
        $done = $this->consent($old, []);
        $done->update(RgpdConsentWithdrawalService::consentAnonymisationChanges($done));

        // «Removido» num processo sem retirada registada: não explicável, fica.
        $odd = $this->consent($this->makeProposal(), [
            'client_name' => RgpdConsentWithdrawalService::PURGED_PLACEHOLDER,
        ]);

        return compact('withdrawer', 'coHolder', 'live', 'done', 'odd');
    }

    public function test_dry_run_is_the_default_and_writes_nothing(): void
    {
        $s = $this->scenario();
        $snapshot = ProposalRgpdConsent::orderBy('id')->get()->map->getAttributes()->all();

        $this->artisan('rgpd:backfill-purged-consents')->assertExitCode(0);
        $this->artisan('rgpd:backfill-purged-consents', ['--dry-run' => true])->assertExitCode(0);

        $this->assertSame($snapshot, ProposalRgpdConsent::orderBy('id')->get()->map->getAttributes()->all());
        $this->assertSame(self::NIF, $s['withdrawer']->fresh()->client_nif);
    }

    public function test_apply_cleans_only_the_old_purged_rows_like_todays_purge(): void
    {
        $s = $this->scenario();
        $liveBefore = $s['live']->fresh()->getAttributes();
        $oddBefore = $s['odd']->fresh()->getAttributes();
        $doneBefore = $s['done']->fresh()->getAttributes();
        $marketingGivenAt = $s['coHolder']->fresh()->getAttributes()['marketing_consent_at'];

        $this->artisan('rgpd:backfill-purged-consents', ['--apply' => true])->assertExitCode(0);

        $w = $s['withdrawer']->fresh();
        $this->assertNull($w->client_nif);
        $this->assertTrue(RgpdConsentWithdrawalService::isAnonymised($w));
        // A prova da retirada fica.
        $this->assertNotNull($w->rejected_at);
        $this->assertSame('10.0.0.1', $w->rejected_ip);

        $c = $s['coHolder']->fresh();
        $this->assertNull($c->client_nif);
        $this->assertNull($c->client_phone);
        $this->assertNull($c->signed_user_agent);
        $this->assertSame(RgpdConsentWithdrawalService::PURGED_PLACEHOLDER, $c->company_name);
        $this->assertNull($c->company_nif);
        $this->assertNull($c->company_email);
        $this->assertFalse($c->marketing_consent);
        // Art. 7: when the consent was given is proof; only the answer is demoted (LF-100941).
        $this->assertSame($marketingGivenAt, $c->getAttributes()['marketing_consent_at']);
        // Igual ao que a purga de hoje escreve: nada mais por mudar.
        foreach (RgpdConsentWithdrawalService::consentAnonymisationChanges($c) as $field => $value) {
            $this->assertSame($value, $c->getAttribute($field), $field);
        }

        $this->assertSame($liveBefore, $s['live']->fresh()->getAttributes());
        $this->assertSame($oddBefore, $s['odd']->fresh()->getAttributes());
        $this->assertSame($doneBefore, $s['done']->fresh()->getAttributes());
    }

    public function test_second_run_finds_nothing(): void
    {
        $this->scenario();

        $this->artisan('rgpd:backfill-purged-consents', ['--apply' => true])->assertExitCode(0);
        $snapshot = ProposalRgpdConsent::orderBy('id')->get()->map->getAttributes()->all();

        Artisan::call('rgpd:backfill-purged-consents', ['--apply' => true]);
        $this->assertStringContainsString('(antes): 0', Artisan::output());
        $this->assertSame($snapshot, ProposalRgpdConsent::orderBy('id')->get()->map->getAttributes()->all());
    }

    public function test_output_and_log_carry_counts_only(): void
    {
        $s = $this->scenario();
        $logged = [];
        Log::listen(function ($event) use (&$logged) {
            $logged[] = $event->message . ' ' . json_encode($event->context);
        });

        Artisan::call('rgpd:backfill-purged-consents');
        $dry = Artisan::output();
        Artisan::call('rgpd:backfill-purged-consents', ['--apply' => true]);
        $applied = Artisan::output();

        $this->assertStringContainsString('(antes): 2', $dry);
        $this->assertStringContainsString((string) $s['withdrawer']->id, $dry);
        $this->assertStringContainsString('Anonimizadas 2 linha(s)', $applied);
        $this->assertStringContainsString('Ignoradas 1 linha(s)', $dry);

        $haystack = $dry . $applied . implode("\n", $logged);
        $this->assertNotEmpty($logged);
        foreach ([self::NIF, '288888880', self::NAME, self::EMAIL, '910000000', 'Empresa Sintética', '500000000', 'geral@empresa'] as $pii) {
            $this->assertStringNotContainsString($pii, $haystack);
        }
    }

    public function test_apply_and_dry_run_together_are_refused(): void
    {
        $s = $this->scenario();

        $this->artisan('rgpd:backfill-purged-consents', ['--apply' => true, '--dry-run' => true])->assertExitCode(1);

        $this->assertSame(self::NIF, $s['withdrawer']->fresh()->client_nif);
    }
}

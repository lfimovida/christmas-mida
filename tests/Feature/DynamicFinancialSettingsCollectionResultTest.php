<?php

namespace Tests\Feature;

use App\Models\GeneralSetting;
use App\Models\User;
use App\Services\CreditSimulatorSettings;
use App\Services\DynamicSettings\DreProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DynamicFinancialSettingsCollectionResultTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features.dynamic_financial_settings' => true]); // LF-100597
        $this->travelTo(\Carbon\Carbon::parse('2026-10-27T12:00:00Z'));
        config([
            'dynamic_financial_settings.euribor_frequency' => 'monthly_average',
            'dynamic_financial_settings.dre_enabled' => true,
            'services.mida.dre.feeds' => [['url' => 'https://files.diariodarepublica.pt/rss/serie1.xml', 'series' => 'I', 'part' => null]],
        ]);
        foreach (['CEO', 'SuperAdmin'] as $role) {
            Role::findOrCreate($role, 'web');
            User::factory()->create()->assignRole($role);
        }
        Http::preventStrayRequests();
    }

    private function fakeSources(string $six, string $twelve, string $dre): void
    {
        Http::fake(function ($request) use ($six, $twelve, $dre) {
            if (str_starts_with($request->url(), 'https://files.diariodarepublica.pt/')) {
                if ($dre === 'failed') {
                    return Http::response('Synthetic failure', 503);
                }

                // Valid feed, with no relevant fiscal publication.
                return Http::response('<rss><channel><item><title>Aviso administrativo</title><description>Documento sintético sem matéria fiscal</description><link>https://files.diariodarepublica.pt/1s/2026/09/synthetic.pdf</link></item></channel></rss>');
            }
            $id = str_contains($request->url(), '13168438') ? '13168438' : '13168437';
            $state = $id === '13168438' ? $six : $twelve;
            if ($state === 'timeout') {
                throw new ConnectionException('Synthetic timeout');
            }
            if ($state === 'failed') {
                return Http::response([], 503);
            }
            if (str_contains($request->url(), '/series/')) {
                return Http::response(json_decode(file_get_contents(base_path('tests/Fixtures/bpstat/metadata.json')), true));
            }
            $data = json_decode(file_get_contents(base_path('tests/Fixtures/bpstat/'.$id.'.json')), true);
            if ($state === 'null') {
                $data['value'][2] = null;
            } elseif ($state === 'empty') {
                $data = [];
            } elseif ($state === 'malformed') {
                $data['value'] = 'unusable';
            } elseif ($state === 'invalid-json') {
                return Http::response('{invalid-json');
            }

            return Http::response($data);
        });
    }

    #[DataProvider('collectionResults')]
    public function test_collection_reports_source_health_and_preserves_valid_idempotent_proposals(
        string $six, string $twelve, string $dre, int $exit, string $summary, int $proposals
    ): void {
        $this->fakeSources($six, $twelve, $dre);
        $before = CreditSimulatorSettings::all();
        $housing = GeneralSetting::getValue('vh_default_euribor');
        for ($run = 0; $run < 2; $run++) {
            $command = $this->artisan('settings:detect-external');
            if ($six !== 'valid') {
                $command->expectsOutputToContain('BPstat rates.euribor_6m:');
            }
            if ($twelve !== 'valid') {
                $command->expectsOutputToContain('BPstat rates.euribor_12m:');
            }
            if ($dre === 'failed') {
                $command->expectsOutputToContain('DRE:');
            }
            if ($run === 1 && $exit === 0) {
                $command->expectsOutput('Sem novas propostas.');
            }
            $command->expectsOutputToContain('Novas propostas: '.($run === 0 ? $proposals : 0).'.')
                ->expectsOutput($summary)->assertExitCode($exit)->run();
            $this->assertDatabaseCount('dynamic_setting_change_proposals', $proposals);
            $this->assertDatabaseCount('external_setting_observations', $proposals);
            $this->assertDatabaseCount('notifications', $proposals * 2);
            $this->assertDatabaseCount('credit_simulator_setting_audits', 0);
            $this->assertDatabaseMissing('dynamic_setting_change_proposals', ['status' => 'approved']);
            $this->assertSame($before, CreditSimulatorSettings::all());
            $this->assertSame($housing, GeneralSetting::getValue('vh_default_euribor'));
        }
    }

    public static function collectionResults(): array
    {
        $success = 'Deteção concluída. Nenhum valor foi aplicado.';
        $partial = 'Recolha incompleta. Nenhum valor foi aplicado.';
        $failed = 'Falha na recolha: nenhuma fonte foi processada integralmente. Nenhum valor foi aplicado.';

        return [
            'all sources valid, DRE without relevant news' => ['valid', 'valid', 'valid', 0, $success, 3],
            'unusable latest value' => ['null', 'valid', 'valid', 1, $partial, 2],
            'empty BPstat dataset' => ['empty', 'valid', 'valid', 1, $partial, 2],
            'malformed BPstat dataset' => ['malformed', 'valid', 'valid', 1, $partial, 2],
            'invalid BPstat JSON' => ['invalid-json', 'valid', 'valid', 1, $partial, 2],
            'HTTP timeout' => ['timeout', 'valid', 'valid', 1, $partial, 2],
            'HTTP failure' => ['failed', 'valid', 'valid', 1, $partial, 2],
            'DRE fails after valid BPstat sources' => ['valid', 'valid', 'failed', 1, $partial, 3],
            'two failures and valid BPstat proposals' => ['failed', 'valid', 'failed', 1, $partial, 2],
            'two failures and valid DRE without news' => ['failed', 'failed', 'valid', 1, $partial, 0],
            'all sources fail' => ['failed', 'failed', 'failed', 1, $failed, 0],
            'all BPstat data unusable and DRE fails' => ['empty', 'null', 'failed', 1, $failed, 0],
        ];
    }

    public function test_valid_unchanged_rates_and_no_relevant_dre_news_are_successful_without_proposals(): void
    {
        CreditSimulatorSettings::put(['rates.euribor_6m' => 2.7133, 'rates.euribor_12m' => 2.9537], null);
        GeneralSetting::setValue('vh_default_euribor', '2.954');
        $this->fakeSources('valid', 'valid', 'valid');
        $before = CreditSimulatorSettings::all();
        for ($run = 0; $run < 2; $run++) {
            $this->artisan('settings:detect-external')
                ->expectsOutput('Sem novas propostas.')
                ->expectsOutput('Deteção concluída. Nenhum valor foi aplicado.')
                ->assertExitCode(0);
            $this->assertDatabaseCount('external_setting_observations', 3);
            $this->assertDatabaseCount('dynamic_setting_change_proposals', 0);
            $this->assertDatabaseCount('notifications', 0);
            $this->assertSame($before, CreditSimulatorSettings::all());
            $this->assertSame('2.954', GeneralSetting::getValue('vh_default_euribor'));
        }
    }

    public function test_dre_failure_after_yield_preserves_committed_proposals_without_claiming_a_complete_source(): void
    {
        config(['dynamic_financial_settings.euribor_frequency' => null]);
        $observation = app(DreProvider::class)->fromText([
            'official_url' => 'https://files.diariodarepublica.pt/1s/2026/09/synthetic.pdf',
            'official_identifier' => 'Lei sintética 1/2026', 'document_title' => 'Documento fiscal sintético',
            'published_at' => '2026-09-28',
        ], 'Imposto do Selo', hash('sha256', 'synthetic'))[0];
        $dre = Mockery::mock(DreProvider::class);
        $dre->shouldReceive('observations')->twice()->andReturnUsing(function () use ($observation) {
            yield $observation;
            throw new \RuntimeException('Synthetic failure in next document');
        });
        $this->app->instance(DreProvider::class, $dre);
        $before = CreditSimulatorSettings::all();
        $housing = GeneralSetting::getValue('vh_default_euribor');
        for ($run = 0; $run < 2; $run++) {
            $this->artisan('settings:detect-external')
                ->expectsOutputToContain('DRE:')
                ->expectsOutput('Fontes processadas integralmente: 0. Novas propostas: '.($run === 0 ? 1 : 0).'.')
                ->expectsOutput('Falha na recolha: nenhuma fonte foi processada integralmente. Nenhum valor foi aplicado.')
                ->assertExitCode(1);
            $this->assertDatabaseCount('external_setting_observations', 1);
            $this->assertDatabaseCount('dynamic_setting_change_proposals', 1);
            $this->assertDatabaseCount('notifications', 2);
            $this->assertDatabaseHas('dynamic_setting_change_proposals', ['status' => 'pending']);
            $this->assertSame($before, CreditSimulatorSettings::all());
            $this->assertSame($housing, GeneralSetting::getValue('vh_default_euribor'));
        }
    }
}

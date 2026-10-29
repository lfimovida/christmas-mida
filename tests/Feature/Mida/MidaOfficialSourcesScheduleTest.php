<?php

namespace Tests\Feature\Mida;

use App\Models\MidaDreDocument;
use App\Models\MidaDataSource;
use App\Models\MidaExternalDocument;
use App\Services\Mida\External\MidaExternalPdfExtractor;
use App\Services\Mida\External\MidaExternalSource;
use App\Services\Mida\External\MidaExternalSourceRegistry;
use App\Services\Mida\MidaDreFeedClient;
use App\Services\Mida\MidaDrePdfExtractor;
use App\Services\Mida\MidaDreSyncService;
use App\Services\Mida\MidaEmbedder;
use App\Services\Mida\MidaExternalDocumentSyncService;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\TestCase;

/**
 * LF-100417: as fontes oficiais da Mida (DRE e IMPIC, LF-100285) só chegam à
 * produção se o agendador as correr — o contentor scheduler é o único processo
 * que lá corre comandos sozinho. Estes testes fixam as entradas no agendador, o
 * gating por MIDA_ENABLED (no agendador E nos comandos) e que uma corrida pelo
 * comando numa base vazia ingere e a seguinte não reprocessa nada.
 */
class MidaOfficialSourcesScheduleTest extends TestCase
{
    use RefreshDatabase;

    public function test_dre_sync_is_scheduled_three_times_a_day_in_lisbon_and_only_with_mida_enabled(): void
    {
        $event = $this->scheduledEvent('mida:sync-dre');

        $this->assertStringContainsString('--limit=20', $event->command);
        $this->assertSame('30 5,13,21 * * *', $event->expression);
        $this->assertSame('Europe/Lisbon', $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(60, $event->expiresAt);
        $this->assertTrue($event->onOneServer);
        $this->assertTrue($event->runInBackground);
        $this->assertOutputIsKeptAndFailuresAreLogged($event, 'mida:sync-dre');

        config(['services.mida.enabled' => true]);
        $this->assertTrue($event->filtersPass($this->app));
        config(['services.mida.enabled' => false]);
        $this->assertFalse($event->filtersPass($this->app));
    }

    public function test_dre_schedule_is_skipped_when_the_source_is_disabled(): void
    {
        $event = $this->scheduledEvent('mida:sync-dre');
        config(['services.mida.enabled' => true]);
        MidaDataSource::where('key', 'dre')->update(['enabled' => false]);

        $this->assertFalse($event->filtersPass($this->app));
    }

    public function test_impic_sync_is_scheduled_weekly_off_hours_in_lisbon_and_only_with_mida_enabled(): void
    {
        $event = $this->scheduledEvent('mida:sync-impic');

        $this->assertStringContainsString('--limit=5', $event->command);
        $this->assertSame('45 5 * * 1', $event->expression);
        $this->assertSame('Europe/Lisbon', $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(60, $event->expiresAt);
        $this->assertTrue($event->onOneServer);
        $this->assertTrue($event->runInBackground);
        $this->assertOutputIsKeptAndFailuresAreLogged($event, 'mida:sync-impic');

        config(['services.mida.enabled' => true]);
        $this->assertTrue($event->filtersPass($this->app));
        config(['services.mida.enabled' => false]);
        $this->assertFalse($event->filtersPass($this->app));
    }

    public function test_impic_schedule_is_skipped_when_the_source_is_disabled(): void
    {
        $event = $this->scheduledEvent('mida:sync-impic');
        config(['services.mida.enabled' => true]);
        MidaDataSource::where('key', 'impic')->update(['enabled' => false]);

        $this->assertFalse($event->filtersPass($this->app));
    }

    public function test_blocked_sources_are_not_scheduled(): void
    {
        $commands = $this->scheduledCommands();
        // Âncora: a lista tem as entradas da Mida (não está vazia por engano).
        $this->assertNotEmpty(array_filter($commands, fn (string $c) => str_contains($c, 'mida:sync-dre')));

        foreach (['mida:sync-asf', 'mida:sync-bdp'] as $blocked) {
            $this->assertSame([], array_values(array_filter($commands, fn (string $c) => str_contains($c, $blocked))), $blocked);
        }
    }

    public function test_dre_command_calls_the_sync_only_when_mida_is_enabled(): void
    {
        $sync = Mockery::mock(MidaDreSyncService::class);
        $sync->shouldReceive('sync')->once()->andReturn($this->emptySummary());
        $this->app->instance(MidaDreSyncService::class, $sync);

        config(['services.mida.enabled' => true]);
        $this->artisan('mida:sync-dre')
            ->expectsOutputToContain('Encontrados: 0')
            ->assertSuccessful();

        // Desligada: o mock já gastou o seu único `sync`; uma segunda chamada
        // rebentava o teste. O comando tem de sair antes de lhe tocar.
        config(['services.mida.enabled' => false]);
        $this->artisan('mida:sync-dre')
            ->expectsOutputToContain('Mida está desativada')
            ->doesntExpectOutputToContain('Encontrados')
            ->assertSuccessful();
    }

    public function test_impic_command_calls_the_sync_only_when_mida_is_enabled(): void
    {
        $sync = Mockery::mock(MidaExternalDocumentSyncService::class);
        $sync->shouldReceive('sync')->once()->with('impic', 5, false, false)->andReturn($this->emptySummary() + ['source' => 'impic']);
        $this->app->instance(MidaExternalDocumentSyncService::class, $sync);

        config(['services.mida.enabled' => true]);
        $this->artisan('mida:sync-impic')
            ->expectsOutputToContain('Encontrados: 0')
            ->assertSuccessful();

        config(['services.mida.enabled' => false]);
        $this->artisan('mida:sync-impic')
            ->expectsOutputToContain('Mida está desativada')
            ->doesntExpectOutputToContain('Encontrados')
            ->assertSuccessful();
    }

    public function test_dre_command_on_an_empty_database_ingests_once_and_then_skips(): void
    {
        config(['services.mida.enabled' => true]);
        $this->assertSame(0, MidaDreDocument::count());

        $url = 'https://files.diariodarepublica.pt/2s/2026/09/18300/0000200016.pdf';
        $feed = Mockery::mock(MidaDreFeedClient::class);
        $feed->shouldReceive('fetch')->twice()->with(20)->andReturn([[
            'publication_channel' => 'DRE',
            'series' => 'II',
            'part' => 'E',
            'document_type' => 'Aviso',
            'official_identifier' => 'Aviso do Banco de Portugal n.º 3/2026',
            'origin_institution' => 'Banco de Portugal',
            'representation_type' => 'DRE_PDF',
            'relevance_categories' => ['bdp_regulatory_act'],
            'title' => 'Aviso do Banco de Portugal n.º 3/2026',
            'description' => 'Regulamenta deveres de informação das instituições de crédito.',
            'official_url' => $url,
            'source_key' => hash('sha256', $url),
            'published_at' => '2026-09-21',
        ]]);
        $feed->shouldReceive('downloadPdf')->twice()->andReturnUsing(fn () => $this->temporaryPdf());
        $this->app->instance(MidaDreFeedClient::class, $feed);

        $extractor = Mockery::mock(MidaDrePdfExtractor::class);
        $extractor->shouldReceive('extract')->once()->andReturn([
            'text' => "Artigo 1.º\nO presente aviso contém uma norma suficientemente longa para ser indexada e pesquisada.",
            'page_count' => 2,
        ]);
        $this->app->instance(MidaDrePdfExtractor::class, $extractor);
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embed')->once()->andReturn([[1.0, 0.0]]);
        $this->app->instance(MidaEmbedder::class, $embedder);

        $this->artisan('mida:sync-dre --limit=20')
            ->expectsOutputToContain('processados: 1; inalterados: 0; falhados: 0')
            ->assertSuccessful();
        $this->artisan('mida:sync-dre --limit=20')
            ->expectsOutputToContain('processados: 0; inalterados: 1; falhados: 0')
            ->assertSuccessful();

        $this->assertSame(1, MidaDreDocument::count());
    }

    public function test_impic_command_on_an_empty_database_ingests_once_and_then_skips(): void
    {
        config(['services.mida.enabled' => true]);
        $this->assertSame(0, MidaExternalDocument::count());

        $url = 'https://www.impic.pt/impic/assets/misc/circular-1-2026.pdf';
        $source = Mockery::mock(MidaExternalSource::class);
        $source->shouldReceive('discover')->twice()->with(5)->andReturn([[
            'source' => 'impic',
            'institution' => 'Instituto dos Mercados Públicos, do Imobiliário e da Construção',
            'title' => 'Circular Informativa n.º 1/2026',
            'description' => 'Mediação imobiliária.',
            'published_at' => '2026-01-15',
            'document_type' => 'Circular Informativa',
            'official_identifier' => 'Circular Informativa n.º 1/2026',
            'official_url' => $url,
            'source_page_url' => 'https://www.impic.pt/impic/pt-pt/circulares-e-informacoes/circulares-informativas',
            'source_key' => hash('sha256', $url),
        ]]);
        $source->shouldReceive('downloadPdf')->twice()->andReturnUsing(fn () => $this->temporaryPdf());
        $registry = Mockery::mock(MidaExternalSourceRegistry::class);
        $registry->shouldReceive('get')->twice()->with('impic')->andReturn($source);
        $this->app->instance(MidaExternalSourceRegistry::class, $registry);

        $extractor = Mockery::mock(MidaExternalPdfExtractor::class);
        $extractor->shouldReceive('extract')->once()->andReturn([
            'text' => "1. Enquadramento\nA presente circular contém informação oficial suficientemente longa para indexação.",
            'page_count' => 1,
        ]);
        $this->app->instance(MidaExternalPdfExtractor::class, $extractor);
        $embedder = Mockery::mock(MidaEmbedder::class);
        $embedder->shouldReceive('embed')->once()->andReturn([[1.0, 0.0]]);
        $this->app->instance(MidaEmbedder::class, $embedder);

        $this->artisan('mida:sync-impic --limit=5')
            ->expectsOutputToContain('processados: 1; inalterados: 0; falhados: 0')
            ->assertSuccessful();
        $this->artisan('mida:sync-impic --limit=5')
            ->expectsOutputToContain('processados: 0; inalterados: 1; falhados: 0')
            ->assertSuccessful();

        $this->assertSame(1, MidaExternalDocument::where('source', 'impic')->count());
    }

    /**
     * Em segundo plano a saída iria para /dev/null: fica num ficheiro, e uma
     * saída ≠ 0 deixa um Log::error — o nível que chega ao GlitchTip.
     * finish() é o que o schedule:finish chama quando o processo em segundo
     * plano acaba, com o código de saída dele.
     */
    private function assertOutputIsKeptAndFailuresAreLogged(Event $event, string $command): void
    {
        $this->assertSame(storage_path('logs/mida-sync.log'), $event->output);
        $this->assertTrue($event->shouldAppendOutput);

        Log::spy();
        $event->finish($this->app, 1);
        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message) => str_contains($message, $command));

        // Sucesso: nenhum erro novo (o spy acumula — continua a ser só um).
        $event->finish($this->app, 0);
        Log::shouldHaveReceived('error')->once();
    }

    private function scheduledEvent(string $command): Event
    {
        $matches = array_values(array_filter(
            $this->scheduledEvents(),
            fn (Event $event) => str_contains((string) $event->command, $command),
        ));
        $this->assertCount(1, $matches, "Esperava exatamente uma entrada {$command} no agendador.");

        return $matches[0];
    }

    /** @return list<string> */
    private function scheduledCommands(): array
    {
        return array_map(fn (Event $event) => (string) $event->command, $this->scheduledEvents());
    }

    /** @return list<Event> */
    private function scheduledEvents(): array
    {
        // Carrega routes/console.php, onde vivem as entradas do agendador.
        $this->app->make(Kernel::class)->bootstrap();

        return $this->app->make(Schedule::class)->events();
    }

    private function emptySummary(): array
    {
        return ['found' => 0, 'ingested' => 0, 'skipped' => 0, 'failed' => 0, 'documents' => []];
    }

    private function temporaryPdf(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'mida-schedule-test-');
        file_put_contents($path, "%PDF-1.7\ntest fixture");

        return $path;
    }
}

<?php

namespace Tests\Feature;

use App\Models\House;
use App\Models\HouseImage;
use App\Models\RealEstateProcess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * A etapa «Anúncio do Imóvel» publica e despublica o imóvel — LF-100243 — e é
 * isso que fecha a LF-1421 (fotografias públicas por URL direto).
 *
 * O que estes testes protegem, por ordem de importância:
 *
 *  1. **A regra tem uma definição só.** `House::isPubliclyAdvertised()` (por
 *     linha) e `House::scopePubliclyAdvertised()` (em SQL) são duas expressões
 *     da mesma coisa. Há um teste que percorre TODAS as etapas do funil, com e
 *     sem `is_active`, e exige que concordem sobre cada imóvel — porque foi
 *     exactamente uma dupla definição («o mesmo título») que produziu o defeito
 *     mais sério da F3.
 *  2. **As fotografias seguem a regra**, nos dois sentidos: um anónimo abre-as
 *     enquanto o imóvel está anunciado e recebe 404 antes e depois.
 *  3. **Nada de flags**: não há escrita nenhuma a fazer ao mudar de etapa.
 */
class RealEstateAdvertisingTest extends TestCase
{
    use RefreshDatabase, MakesRealEstateProcesses;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        Storage::fake('private');
        Storage::fake('public');
    }

    /**
     * Move a etapa pelo endpoint real (e não com um `forceFill`), para o
     * histórico ser o verdadeiro — é dele que sai a frase «publicado desde».
     * Quem move é o Gestor(a) de Imobiliário, o único papel que pode fechar.
     */
    private function moveStage(RealEstateProcess $process, string $stage): RealEstateProcess
    {
        $manager = $this->manager ??= $this->userWithRole('RealEstateManager');

        $this->actingAs($manager)
            ->patch(route('real-estate.process.update-stage', ['id' => $process->id]), ['stage' => $stage])
            ->assertSessionHasNoErrors();

        return $process->fresh();
    }

    private ?\App\Models\User $manager = null;

    /**
     * Volta a ser um visitante anónimo.
     *
     * `moveStage` autentica-se como Gestor(a) de Imobiliário, e sem isto o
     * pedido seguinte ia ainda com essa sessão — um teste chamado «um anónimo
     * não vê» passaria a verificar que um gestor vê. Foi o que aconteceu na
     * primeira escrita destes testes.
     */
    private function asAnonymous(): void
    {
        $this->app['auth']->guard()->logout();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }

    private function advertisedProcess(): RealEstateProcess
    {
        $consultant = $this->userWithRole('RealEstateAgent');
        $process = $this->makeProcess($consultant);
        $this->signRgpd($process);
        $this->registerContract($process);
        $process->house->update(['is_active' => true]);

        return $this->moveStage($process, 'Anúncio do Imóvel');
    }

    private function photoFor(House $house): HouseImage
    {
        return HouseImage::storeFor($house, UploadedFile::fake()->image('casa.jpg'), 0);
    }

    // ------------------------------------------------ a regra, uma só vez

    /**
     * A regra por linha e a regra em SQL concordam em TODOS os estados.
     *
     * É o controlo estrutural: não se lê o código das duas e se conclui que
     * dizem o mesmo — constrói-se um imóvel por etapa (mais o caso sem
     * processo), com `is_active` ligado e desligado, e exige-se que o conjunto
     * que o SQL devolve seja exactamente o conjunto dos que respondem `true`.
     */
    public function test_the_row_rule_and_the_sql_rule_agree_on_every_stage(): void
    {
        $consultant = $this->userWithRole('RealEstateAgent');
        $expected = [];

        foreach (array_merge(RealEstateProcess::allStages(), [null]) as $stage) {
            foreach ([true, false] as $active) {
                $house = $this->makeHouse(['is_active' => $active]);
                if ($stage !== null) {
                    $this->makeProcess($consultant, ['house_id' => $house->id, 'stage' => $stage]);
                }
                if ($house->fresh()->isPubliclyAdvertised()) {
                    $expected[] = $house->id;
                }
            }
        }

        sort($expected);
        $fromSql = House::publiclyAdvertised()->pluck('id')->sort()->values()->all();

        $this->assertSame($expected, $fromSql);
        // Controlo do controlo: se nada fosse publicado, o teste passaria vazio.
        $this->assertNotEmpty($expected);
    }

    public function test_the_property_enters_the_public_site_when_the_process_reaches_the_advertising_stage(): void
    {
        $consultant = $this->userWithRole('RealEstateAgent');
        $process = $this->makeProcess($consultant);
        $process->house->update(['is_active' => true]);

        $this->assertFalse($process->house->fresh()->isPubliclyAdvertised());

        $this->signRgpd($process);
        $this->registerContract($process);
        $this->moveStage($process, 'Anúncio do Imóvel');

        $this->assertTrue($process->house->fresh()->isPubliclyAdvertised());
        $this->get('/imobiliario/' . $process->house_id)->assertOk();
    }

    /** Vendido, reservado e cancelado tiram o imóvel do site. */
    public function test_the_property_leaves_when_it_is_sold_reserved_or_cancelled(): void
    {
        foreach (['CPCV', 'Processo em Análise de Crédito', 'Escriturado', 'Recusado', 'Não Qualificado', 'Expirado'] as $stage) {
            $process = $this->advertisedProcess();
            $this->assertTrue($process->house->fresh()->isPubliclyAdvertised(), $stage);

            $this->moveStage($process, $stage);

            $this->assertFalse(
                $process->house->fresh()->isPubliclyAdvertised(),
                "O imóvel devia ter saído do site em «{$stage}»."
            );
            $this->get('/imobiliario/' . $process->house_id)->assertNotFound();
        }
    }

    /** Receber propostas não tira o imóvel do mercado. */
    public function test_receiving_offers_keeps_the_property_advertised(): void
    {
        $process = $this->advertisedProcess();
        $this->moveStage($process, 'Propostas Recebidas');

        $this->assertTrue($process->house->fresh()->isPubliclyAdvertised());
    }

    /** O interruptor da Gestão de Imóveis continua a poder vetar. */
    public function test_the_housing_switch_still_vetoes_an_advertised_property(): void
    {
        $process = $this->advertisedProcess();
        $process->house->update(['is_active' => false]);

        $house = $process->house->fresh();
        $this->assertFalse($house->isPubliclyAdvertised());
        $this->assertStringContainsString('desativado na Gestão de Imóveis', $house->notAdvertisedReason());
        $this->assertStringContainsString('Anúncio do Imóvel', $house->notAdvertisedReason());
    }

    /**
     * O motivo que se dá é o motivo que se aplica.
     *
     * Um imóvel desativado E longe da etapa de anúncio não está fora do site
     * «apesar de estar anunciado»: nunca lá chegou. É a mesma família de
     * defeitos da F3 — uma frase verdadeira sobre um estado que não existe.
     */
    public function test_the_reason_names_the_stage_when_the_process_never_reached_the_advertising_stage(): void
    {
        $consultant = $this->userWithRole('RealEstateAgent');
        $process = $this->makeProcess($consultant, ['stage' => 'Marketing do Imóvel']);
        $process->house->update(['is_active' => false]);

        $reason = $process->house->fresh()->notAdvertisedReason();

        $this->assertStringContainsString('ainda não chegou à etapa', $reason);
        $this->assertStringNotContainsString('Gestão de Imóveis', $reason);
    }

    /** E quando saiu, diz com que palavra saiu. */
    public function test_the_reason_says_the_property_was_sold_reserved_or_cancelled(): void
    {
        $process = $this->advertisedProcess();
        $this->moveStage($process, 'CPCV');

        $this->assertStringContainsString('ficou reservado', $process->house->fresh()->notAdvertisedReason());
    }

    /** Um imóvel sem processo mantém a regra antiga: só o `is_active`. */
    public function test_a_house_without_a_process_keeps_the_old_rule(): void
    {
        $active = $this->makeHouse(['is_active' => true]);
        $inactive = $this->makeHouse(['is_active' => false]);

        $this->assertTrue($active->isPubliclyAdvertised());
        $this->assertFalse($inactive->isPubliclyAdvertised());
    }

    // ---------------------------------------------- LF-1421: as fotografias

    public function test_a_new_photo_never_lands_on_the_public_disk(): void
    {
        $house = $this->makeHouse();
        $image = $this->photoFor($house);

        $this->assertSame('private', $image->disk);
        $this->assertTrue(Storage::disk('private')->exists($image->stored_path));
        $this->assertFalse(Storage::disk('public')->exists($image->stored_path));
        // E o URL que sai para o browser é o da rota controlada, nunca /storage.
        $this->assertStringNotContainsString('/storage/', $image->url);
        $this->assertSame(route('house-images.show', ['id' => $image->id]), $image->url);
    }

    public function test_an_anonymous_visitor_sees_the_photo_of_an_advertised_property(): void
    {
        $process = $this->advertisedProcess();
        $image = $this->photoFor($process->house);
        $this->asAnonymous();

        $this->get(route('house-images.show', ['id' => $image->id]))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    /**
     * O caso que abriu a LF-1421: um imóvel com `is_active = false` respondia
     * 200 a um anónimo.
     */
    public function test_an_anonymous_visitor_cannot_see_the_photo_of_a_property_that_is_not_advertised(): void
    {
        $consultant = $this->userWithRole('RealEstateAgent');
        $process = $this->makeProcess($consultant);
        $process->house->update(['is_active' => false]);
        $image = $this->photoFor($process->house);

        $this->get(route('house-images.show', ['id' => $image->id]))->assertNotFound();
    }

    /** E deixa de a ver no instante em que o imóvel sai do site. */
    public function test_the_photo_stops_being_reachable_when_the_property_leaves(): void
    {
        $process = $this->advertisedProcess();
        $image = $this->photoFor($process->house);
        $this->asAnonymous();

        $this->get(route('house-images.show', ['id' => $image->id]))->assertOk();

        $this->moveStage($process, 'Escriturado');
        $this->asAnonymous();

        $this->get(route('house-images.show', ['id' => $image->id]))->assertNotFound();
    }

    public function test_the_consultant_of_the_process_still_opens_the_photo_of_an_unadvertised_property(): void
    {
        $consultant = $this->userWithRole('RealEstateAgent');
        $process = $this->makeProcess($consultant);
        $image = $this->photoFor($process->house);

        $this->actingAs($consultant)
            ->get(route('house-images.show', ['id' => $image->id]))
            ->assertOk();
    }

    public function test_a_consultant_from_another_structure_gets_a_404_not_a_403(): void
    {
        $mine = $this->userWithRole('RealEstateAgent');
        $theirs = $this->userWithRole('Consultant');
        $process = $this->makeProcess($mine);
        $image = $this->photoFor($process->house);

        // 404 e não 403: um 403 confirmaria que a fotografia existe.
        $this->actingAs($theirs)
            ->get(route('house-images.show', ['id' => $image->id]))
            ->assertNotFound();
    }

    public function test_deleting_a_photo_removes_the_file_from_the_private_disk(): void
    {
        $house = $this->makeHouse();
        $image = $this->photoFor($house);
        $path = $image->stored_path;

        $image->deleteWithFile();

        $this->assertFalse(Storage::disk('private')->exists($path));
        $this->assertDatabaseMissing('house_images', ['id' => $image->id]);
    }

    // ------------------------------------------------------- o que o ecrã diz

    public function test_the_detail_says_the_property_is_published_and_offers_a_link_that_works(): void
    {
        $process = $this->advertisedProcess();

        $response = $this->actingAs($process->assignee)
            ->get(route('real-estate.process.detail', ['id' => $process->id]));

        $response->assertOk();
        $ad = $response->viewData('page')['props']['process']['advertising'];

        $this->assertTrue($ad['published']);
        $this->assertNotNull($ad['public_url']);
        $this->assertNotNull($ad['since_formatted']);
        // O link tem de abrir mesmo — o «Ver» sem destino da F3 não se repete.
        $this->get($ad['public_url'])->assertOk();
    }

    /**
     * Não publicado: NÃO há link. Um «Ver no site» que desse 404 seria o mesmo
     * defeito com outra roupa.
     */
    public function test_the_detail_offers_no_public_link_while_the_property_is_not_published(): void
    {
        $consultant = $this->userWithRole('RealEstateAgent');
        $process = $this->makeProcess($consultant);
        $process->house->update(['is_active' => true]);

        $response = $this->actingAs($consultant)
            ->get(route('real-estate.process.detail', ['id' => $process->id]));

        $ad = $response->viewData('page')['props']['process']['advertising'];

        $this->assertFalse($ad['published']);
        $this->assertNull($ad['public_url']);
        $this->assertNull($ad['since_formatted']);
        $this->assertStringContainsString('Anúncio do Imóvel', $ad['blocked_reason']);
    }

    /**
     * A frase «publicado desde X» vem do histórico de etapas, e passar de
     * «Anúncio» para «Propostas Recebidas» não a reinicia.
     */
    public function test_the_published_since_date_is_the_entry_not_the_last_change(): void
    {
        $process = $this->advertisedProcess();
        $entry = $process->advertisingStartedAt();
        $this->assertNotNull($entry);

        $this->travel(2)->days();
        $this->moveStage($process, 'Propostas Recebidas');

        $this->assertSame(
            $entry->toDateTimeString(),
            $process->fresh()->advertisingStartedAt()?->toDateTimeString()
        );
    }

    /** Saiu do site: a data de publicação deixa de existir, não fica pendurada. */
    public function test_a_property_that_left_has_no_published_since_date(): void
    {
        $process = $this->advertisedProcess();
        $this->moveStage($process, 'Escriturado');

        $this->assertNull($process->fresh()->advertisingStartedAt());
    }
}

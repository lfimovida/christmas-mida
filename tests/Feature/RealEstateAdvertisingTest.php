<?php

namespace Tests\Feature;

use App\Models\House;
use App\Models\HouseImage;
use App\Models\RealEstateProcess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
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

        // O próprio remédio tem de se provar. Um `asAnonymous()` que não
        // limpasse a sessão deixaria estes testes a passar exactamente como
        // passavam antes de ele existir — e o defeito que eles guardam é,
        // literalmente, «uma asserção que parece ser sobre um anónimo e não é».
        $this->assertFalse(\Illuminate\Support\Facades\Auth::check(), 'asAnonymous() não desautenticou.');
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

        // **Como anónimo.** Sem isto, o pedido ia com a sessão do Gestor(a) do
        // `moveStage` e o teste passava a dizer que um gestor autenticado vê o
        // site — que é exactamente a fuga que ele devia apanhar.
        $this->asAnonymous();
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
            $this->asAnonymous();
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
        // Imóvel ACTIVO: a única causa é a etapa, e é essa que tem de ser dita.
        $process = $this->makeProcess($consultant, ['stage' => 'Marketing do Imóvel']);
        $process->house->update(['is_active' => true]);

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

    /**
     * A LISTAGEM pública, vista por um anónimo.
     *
     * A ficha do imóvel já estava coberta; a listagem não estava, e é a página
     * por onde toda a gente entra.
     */
    public function test_the_public_listing_shows_advertised_properties_and_hides_the_rest_to_an_anonymous_visitor(): void
    {
        $advertised = $this->advertisedProcess();

        $consultant = $this->userWithRole('RealEstateAgent');
        $hidden = $this->makeProcess($consultant, ['stage' => 'Marketing do Imóvel']);
        $hidden->house->update(['is_active' => true]);

        $this->asAnonymous();
        $response = $this->get('/imobiliario')->assertOk();

        // Por id: o payload do site público não leva o `title`, e uma asserção
        // sobre um campo que não existe passa sempre pelo lado errado.
        $ids = collect($response->viewData('page')['props']['houses'])->pluck('id');
        $this->assertContains($advertised->house_id, $ids);
        $this->assertNotContains($hidden->house_id, $ids);
    }

    /**
     * E nenhum `src` que o site público entrega aponta para o disco público —
     * a prova, do lado do HTML, de que a LF-1421 não voltou por aqui.
     */
    public function test_the_public_listing_never_hands_out_a_storage_url(): void
    {
        $process = $this->advertisedProcess();
        $this->photoFor($process->house);

        $this->asAnonymous();
        $props = $this->get('/imobiliario')->assertOk()->viewData('page')['props'];

        $images = collect($props['houses'])->pluck('images')->flatten();
        $this->assertNotEmpty($images);
        foreach ($images as $src) {
            $this->assertStringNotContainsString('/storage/', $src);
        }
    }

    // ------------------------------------------- o motivo é o que se aplica

    /**
     * O motivo tem de sair do processo que DECIDIU, não do último criado.
     *
     * Imóvel com dois processos — o #1 a anunciar, o #2 em «Novo» — e
     * `is_active = false`. A causa é o veto da Gestão de Imóveis; dizer «o
     * processo ainda não chegou à etapa de anúncio» seria verdade sobre o #2 e
     * causa de nada.
     */
    public function test_the_reason_comes_from_the_deciding_process_not_the_latest(): void
    {
        $advertised = $this->advertisedProcess();
        $house = $advertised->house;

        $consultant = $this->userWithRole('RealEstateAgent');
        $this->makeProcess($consultant, ['house_id' => $house->id, 'stage' => 'Novo']);
        $house->update(['is_active' => false]);

        $reason = $house->fresh()->notAdvertisedReason();

        $this->assertStringContainsString('desativado na Gestão de Imóveis', $reason);
        $this->assertStringNotContainsString('ainda não chegou à etapa', $reason);
    }

    /** Quando as duas causas se aplicam, a frase diz as duas. */
    public function test_two_causes_are_both_named(): void
    {
        $consultant = $this->userWithRole('RealEstateAgent');
        $process = $this->makeProcess($consultant, ['stage' => 'Marketing do Imóvel']);
        $process->house->update(['is_active' => false]);

        $reason = $process->house->fresh()->notAdvertisedReason();

        $this->assertStringContainsString('ainda não chegou à etapa', $reason);
        $this->assertStringContainsString('desativado na Gestão de Imóveis', $reason);
    }

    // --------------------- o cartão fala DESTE processo, não só do imóvel

    /**
     * Um processo escriturado não diz «publicado» só porque outro processo do
     * mesmo imóvel o mantém no site.
     */
    public function test_a_closed_process_does_not_claim_to_be_publishing_the_property(): void
    {
        $advertised = $this->advertisedProcess();
        $house = $advertised->house;

        $consultant = $this->userWithRole('RealEstateAgent');
        $closed = $this->makeProcess($consultant, ['house_id' => $house->id]);
        $this->signRgpd($closed);
        $this->registerContract($closed);
        $this->moveStage($closed, 'Escriturado');

        $manager = $this->userWithRole('RealEstateManager');
        $ad = $this->actingAs($manager)
            ->get(route('real-estate.process.detail', ['id' => $closed->id]))
            ->viewData('page')['props']['process']['advertising'];

        // O imóvel está no site (o outro processo põe-no lá)…
        $this->assertTrue($ad['published']);
        // …mas NÃO por este, e é esta a chave que o cartão lê.
        $this->assertFalse($ad['published_by_this_process']);
        $this->assertSame($advertised->number, $ad['published_by_other_process']['number']);
        $this->assertNull($ad['since_formatted']);
        $this->assertSame('vendido', $ad['exit_reason']);
    }

    // ------------------------------------- o imóvel apagado não «mudou»

    public function test_a_deleted_property_is_named_as_deleted_not_as_missing(): void
    {
        $process = $this->advertisedProcess();
        $process->house->delete();

        $manager = $this->userWithRole('RealEstateManager');
        $ad = $this->actingAs($manager)
            ->get(route('real-estate.process.detail', ['id' => $process->id]))
            ->viewData('page')['props']['process']['advertising'];

        $this->assertTrue($ad['property_missing']);
        $this->assertStringContainsString('foi apagado', $ad['blocked_reason']);
        $this->assertFalse($ad['published']);
    }

    // ------------------------------- a migração sabe o que não conseguiu

    /**
     * A forma absoluta de `image_path` é reconhecida.
     *
     * `Storage::url()` devolve um URL absoluto quando o disco por omissão é o
     * `public`. A primeira versão da migração só procurava `/storage/%` e uma
     * linha assim ficava pública **e sem log**.
     */
    public function test_the_legacy_path_parser_understands_both_shapes(): void
    {
        $this->assertSame('houses/2/a.jpg', HouseImage::relativePathFromLegacy('/storage/houses/2/a.jpg'));
        $this->assertSame('houses/2/a.jpg', HouseImage::relativePathFromLegacy('https://lf.example/storage/houses/2/a.jpg'));
        $this->assertSame('houses/2/a.jpg', HouseImage::relativePathFromLegacy('http://127.0.0.1:8899/storage/houses/2/a.jpg'));
        // Imagem estática do repositório: não é ficheiro nosso em disco.
        $this->assertNull(HouseImage::relativePathFromLegacy('img/house/house-1.png'));
        $this->assertNull(HouseImage::relativePathFromLegacy(null));
        $this->assertNull(HouseImage::relativePathFromLegacy('/storage/'));
    }

    /** A auditoria vê uma linha por migrar em qualquer das duas formas. */
    public function test_the_audit_sees_a_row_left_behind_in_either_shape(): void
    {
        $house = $this->makeHouse();

        $this->assertTrue(HouseImage::publicDiskAudit()['clean']);

        foreach (['/storage/houses/9/a.jpg', 'https://lf.example/storage/houses/9/b.jpg'] as $i => $legacy) {
            HouseImage::create(['house_id' => $house->id, 'image_path' => $legacy, 'order' => $i]);
        }

        $audit = HouseImage::publicDiskAudit();
        $this->assertFalse($audit['clean']);
        $this->assertSame(2, $audit['rows_left']);
    }

    /** E vê um ficheiro esquecido no disco público, mesmo com a linha certa. */
    public function test_the_audit_sees_a_file_left_behind_on_the_public_disk(): void
    {
        $house = $this->makeHouse();
        $this->photoFor($house);
        $this->assertTrue(HouseImage::publicDiskAudit()['clean']);

        // O caso do `delete()` que falha em silêncio: a linha diz «private» e
        // o original fica público.
        Storage::disk('public')->put('houses/' . $house->id . '/esquecida.jpg', 'x');

        $audit = HouseImage::publicDiskAudit();
        $this->assertFalse($audit['clean']);
        $this->assertSame(1, $audit['files_left']);
    }

    /** A migração das fotografias, carregada do ficheiro para lhe correr o `down()`. */
    private function photoMigration(): object
    {
        return require database_path('migrations/2026_09_22_100000_move_house_images_off_the_public_disk.php');
    }

    /**
     * **Reverter não pode republicar.** Era o buraco: o `down()` estava escrito
     * para «devolver o estado anterior», e para uma fotografia carregada depois
     * da migração não há estado anterior — o que fazia era publicá-la. Um
     * `migrate:rollback` (deploy falhado) convertia a correcção na fuga.
     */
    public function test_rolling_back_refuses_while_there_are_photos_that_were_never_public(): void
    {
        $house = $this->makeHouse();
        $image = $this->photoFor($house);

        try {
            $this->photoMigration()->down();
            $this->fail('O down() devia ter-se recusado a correr.');
        } catch (\RuntimeException $e) {
            // O que a mensagem tem de fazer: oferecer o caminho NÃO destrutivo,
            // com o comando por extenso, e dizer explicitamente para não apagar
            // fotografias. Quem lê isto está a meio de uma reversão de
            // emergência e vai fazer o que a mensagem disser.
            $this->assertStringContainsString('LF1421_ROLLBACK_KEEP_PRIVATE=1 php artisan migrate:rollback', $e->getMessage());
            $this->assertStringContainsString('Não apagues fotografias', $e->getMessage());
            $this->assertStringContainsString('Nada foi alterado.', $e->getMessage());
        }

        // E não mexeu em nada: o ficheiro continua privado.
        $this->assertTrue(Storage::disk('private')->exists($image->stored_path));
        $this->assertFalse(Storage::disk('public')->exists($image->stored_path));
    }

    /**
     * E a saída que a mensagem oferece **existe mesmo**.
     *
     * Uma mensagem de erro que aconselha sem dar o comando é como não a ter:
     * quem a lê sob pressão inventa o seu próprio remédio, e o remédio óbvio
     * aqui seria apagar fotografias. Com o sinalizador, o esquema é revertido
     * e **nenhum ficheiro é movido** — a apresentação parte, que é reversível;
     * publicar não seria.
     */
    public function test_the_escape_the_message_offers_reverts_without_publishing_anything(): void
    {
        $house = $this->makeHouse();
        $image = $this->photoFor($house);
        $path = $image->stored_path;

        $_SERVER['LF1421_ROLLBACK_KEEP_PRIVATE'] = '1';

        try {
            $this->photoMigration()->down();
        } finally {
            unset($_SERVER['LF1421_ROLLBACK_KEEP_PRIVATE']);
        }

        // Reverteu (as colunas foram-se)…
        $this->assertFalse(Schema::hasColumn('house_images', 'stored_path'));
        // …e não publicou nada: os bytes continuam no disco privado.
        $this->assertTrue(Storage::disk('private')->exists($path));
        $this->assertFalse(Storage::disk('public')->exists($path));
    }

    /**
     * Com apenas linhas herdadas, o `down()` reverte **exactamente** o que o
     * `up()` moveu — que é o que uma reversão honesta é.
     */
    public function test_rolling_back_restores_only_what_was_public_before(): void
    {
        $house = $this->makeHouse();
        $legacy = 'houses/' . $house->id . '/legado.jpg';
        Storage::disk('private')->put($legacy, 'bytes-antigos');

        // Uma linha como o up() a deixa: veio do disco público (image_path
        // preenchido) e foi movida para o privado.
        HouseImage::create([
            'house_id' => $house->id,
            'image_path' => '/storage/' . $legacy,
            'stored_path' => $legacy,
            'disk' => 'private',
            'order' => 0,
        ]);

        $this->photoMigration()->down();

        $this->assertTrue(Storage::disk('public')->exists($legacy));
        $this->assertFalse(Storage::disk('private')->exists($legacy));
        $this->assertSame('bytes-antigos', Storage::disk('public')->get($legacy));
    }

    /** O comando de auditoria falha quando sobra alguma coisa. */
    public function test_the_audit_command_fails_when_something_is_still_public(): void
    {
        $this->artisan('imoveis:auditar-fotografias')->assertSuccessful();

        $house = $this->makeHouse();
        HouseImage::create(['house_id' => $house->id, 'image_path' => '/storage/houses/9/a.jpg', 'order' => 0]);

        $this->artisan('imoveis:auditar-fotografias')->assertFailed();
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

        $this->asAnonymous();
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
        // O link tem de abrir mesmo, **e a um anónimo** — é um link para o site
        // público. O «Ver» sem destino da F3 não se repete, e um «Ver» que só
        // funcionasse com sessão seria o mesmo defeito noutra roupa.
        $this->asAnonymous();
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

    // ------------------------------- zero não é um preço (LF-100243)

    /**
     * Um imóvel por orçamentar não é anunciado ao público a «0€».
     *
     * É o mesmo defeito que o flyer impresso tinha, a sair pela porta mais
     * larga: aqui o «0€» ia para o título da página e para a lista de
     * /imobiliario, à vista de qualquer visitante anónimo. `price` e `area`
     * são NOT NULL e a validação aceita `min:0`, por isso 0 é a única forma
     * que a ausência tem de ser guardada — não há um «zero genuíno» que este
     * teste esteja a esconder.
     */
    public function test_a_property_without_a_price_is_not_advertised_at_zero_euros(): void
    {
        $process = $this->advertisedProcess();
        $process->house->update(['price' => 0, 'area' => 0, 'lot_size' => 0]);
        $house = $process->house->fresh();

        $this->assertNull($house->formatted_price);
        $this->assertNull($house->formatted_area);
        $this->assertNull($house->formatted_lot_size);

        $this->asAnonymous();
        $property = $this->get(route('property-details', ['id' => $house->id]))
            ->assertOk()
            ->viewData('page')['props']['property'];

        $this->assertNull($property['formatted_price'], 'A página do imóvel serviu um preço.');
        $this->assertNull($property['formatted_area']);
        $this->assertNotSame('0€', $property['formatted_price']);
        $this->assertNotSame('0 m²', $property['formatted_area']);

        // E a lista pública, que é o outro sítio onde o «0€» aparecia.
        $this->asAnonymous();
        $listed = collect($this->get(route('real-estate'))->assertOk()
            ->viewData('page')['props']['houses'])->firstWhere('id', $house->id);

        $this->assertNotNull($listed, 'O imóvel devia continuar anunciado — só sem preço.');
        $this->assertNull($listed['formatted_price']);
        $this->assertNull($listed['formatted_area']);
    }

    /**
     * O controlo positivo. Sem ele, acessores que devolvessem sempre null
     * passavam no teste de cima — a mesma armadilha do teste que isto
     * substitui, mudada de sítio.
     */
    public function test_a_real_price_and_area_still_reach_the_public_formatted(): void
    {
        $process = $this->advertisedProcess();
        $process->house->update(['price' => 240000, 'area' => 108, 'lot_size' => 220]);
        $house = $process->house->fresh();

        $this->assertSame('240.000€', $house->formatted_price);
        $this->assertSame('108 m²', $house->formatted_area);
        $this->assertSame('220 m²', $house->formatted_lot_size);

        $this->asAnonymous();
        $property = $this->get(route('property-details', ['id' => $house->id]))
            ->assertOk()
            ->viewData('page')['props']['property'];

        $this->assertSame('240.000€', $property['formatted_price']);
        $this->assertSame('108 m²', $property['formatted_area']);
    }

    /**
     * **O guarda tem de ser `> 0`, e não um teste de veracidade.**
     *
     * `price`, `area` e `lot_size` têm cast `decimal:2`, por isso o valor
     * chega como a string «0.00» — e «0.00» é *verdadeiro* em PHP. Um
     * `$this->price ? … : null` compila, lê-se como um guarda, e deixa passar
     * o «0€» na mesma. Era exactamente isso que estava no `lot_size`: parecia
     * o membro protegido dos três e só apanhava o null.
     *
     * Este teste falha se alguém «simplificar» os três acessores para o
     * idioma mais curto.
     */
    public function test_the_zero_guard_survives_the_decimal_cast(): void
    {
        $house = $this->makeHouse(['price' => 0, 'area' => 0, 'lot_size' => 0])->fresh();

        // A premissa, explícita: se isto deixar de ser verdade, o teste de
        // veracidade volta a bastar e este teste perde o sentido.
        $this->assertTrue((bool) $house->price, 'A string «0.00» deixou de ser verdadeira em PHP.');
        $this->assertSame('0.00', (string) $house->price);

        $this->assertNull($house->formatted_price);
        $this->assertNull($house->formatted_area);
        $this->assertNull($house->formatted_lot_size);
    }
}

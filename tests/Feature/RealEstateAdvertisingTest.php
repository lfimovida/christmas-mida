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
     * LF-100335 — nenhum teste desta classe pode cometer a transacção.
     *
     * Uma instrução de esquema (um `down()`, um `Schema::table`) comete a
     * transacção do RefreshDatabase, e o teste seguinte paga um `migrate:fresh`
     * inteiro (~8 min sob carga). Foi assim que esta classe passou os 1500 s.
     * Um teste desses vai para RealEstateAdvertisingMigrationRollbackTest (grupo
     * `migrations`); aqui fica vermelho, com o nome do teste, em vez de lento.
     */
    protected function tearDown(): void
    {
        $committed = ! \Illuminate\Support\Facades\DB::connection()->getPdo()->inTransaction();

        parent::tearDown();

        if ($committed) {
            $this->fail(
                $this->name() . ' cometeu a transacção do RefreshDatabase (instrução de esquema?): o teste seguinte '
                . 'teria de correr migrate:fresh. Move-o para RealEstateAdvertisingMigrationRollbackTest.'
            );
        }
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
        $this->deliverEnergyCertificate($process);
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
        $this->deliverEnergyCertificate($process);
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
        $this->deliverEnergyCertificate($process);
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
        $this->deliverEnergyCertificate($hidden);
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

    // Os dois testes que correm o `down()` até ao fim (a saída não destrutiva e
    // a reversão com linhas herdadas) estão em
    // RealEstateAdvertisingMigrationRollbackTest, no grupo `migrations`: o
    // `dropColumn` do `down()` comete a transacção do RefreshDatabase e obriga o
    // teste seguinte a um `migrate:fresh` inteiro (LF-100335). O teste acima fica
    // aqui porque o `down()` recusa-se antes de tocar no esquema.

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

    /**
     * A house created with the process is born `pending` + inactive. Entering
     * «Anúncio do Imóvel» must publish it with nobody touching Gestão de
     * Imóveis — otherwise «published as soon as it enters the stage» is false
     * for every house this module creates (and the card said so on screen).
     */
    public function test_entering_the_advertising_stage_publishes_a_house_nobody_reviewed_yet(): void
    {
        $consultant = $this->userWithRole('RealEstateAgent');
        $process = $this->makeProcess($consultant);
        $this->signRgpd($process);
        $this->registerContract($process);
        $this->deliverEnergyCertificate($process);
        $house = $process->house;
        $house->update(['status' => 'pending', 'is_active' => false]);
        $photo = $this->photoFor($house);

        $manager = $this->manager ??= $this->userWithRole('RealEstateManager');
        $this->actingAs($manager)
            ->patch(route('real-estate.process.update-stage', ['id' => $process->id]), ['stage' => 'Anúncio do Imóvel'], ['X-Inertia' => 'true'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($m) => str_contains($m, 'O imóvel foi aprovado e publicado no site.'));

        $house->refresh();
        $this->assertSame('approved', $house->status);
        $this->assertTrue((bool) $house->is_active);

        $this->asAnonymous();
        $this->get(route('property-details', ['id' => $house->id]))->assertOk();
        $this->get(route('house-images.show', ['id' => $photo->id]))->assertOk();
    }

    /**
     * LF-1502 (revisão do #830): sem o Certificado Energético, entrar no
     * «Anúncio do Imóvel» pela etapa real recusa-se com a frase, e a casa fica
     * fora do site — nunca publicada às escondidas da regra.
     */
    public function test_entering_the_advertising_stage_without_the_energy_certificate_is_refused_and_publishes_nothing(): void
    {
        $consultant = $this->userWithRole('RealEstateAgent');
        $process = $this->makeProcess($consultant, ['stage' => 'Marketing do Imóvel']);
        $this->signRgpd($process);
        $this->registerContract($process);
        $house = $process->house;
        $house->update(['status' => 'pending', 'is_active' => false]);

        $manager = $this->manager ??= $this->userWithRole('RealEstateManager');
        $this->actingAs($manager)
            ->patch(route('real-estate.process.update-stage', ['id' => $process->id]), ['stage' => 'Anúncio do Imóvel'], ['X-Inertia' => 'true'])
            ->assertSessionHasErrors(['stage' => House::ENERGY_CERTIFICATE_STAGE_REFUSAL]);

        $house->refresh();
        $this->assertSame('pending', $house->status);
        $this->assertFalse((bool) $house->is_active);
        $this->assertFalse($house->isPubliclyAdvertised());
        $this->assertSame('Marketing do Imóvel', $process->fresh()->stage);

        // A exceção da gestão abre a etapa.
        $house->recordEnergyCertificateOverride($manager);
        $this->actingAs($manager)
            ->patch(route('real-estate.process.update-stage', ['id' => $process->id]), ['stage' => 'Anúncio do Imóvel'], ['X-Inertia' => 'true'])
            ->assertSessionHasNoErrors();
        $this->assertTrue((bool) $house->fresh()->is_active);
    }

    /** «Voltar a publicar» é passar a publicada: sem certificado recusa-se e a casa fica fora. */
    public function test_resuming_an_advertisement_without_the_energy_certificate_is_refused(): void
    {
        $consultant = $this->userWithRole('RealEstateAgent');
        $process = $this->makeProcess($consultant, ['stage' => 'Anúncio do Imóvel']);
        $this->signRgpd($process);
        $this->registerContract($process);
        // Uma casa de antes da regra, aprovada e suspensa por este processo
        // (LF-100650: só essa o processo pode retomar).
        $process->house->forceFill([
            'status' => 'approved', 'is_active' => false,
            'deactivated_by' => House::DEACTIVATED_BY_PROCESS, 'deactivated_by_process_id' => $process->id,
        ])->saveQuietly();

        $this->actingAs($consultant)
            ->patch(route('real-estate.process.resume-advertising', ['id' => $process->id]))
            ->assertSessionHasErrors(['reason' => House::ENERGY_CERTIFICATE_STAGE_REFUSAL]);
        $this->assertFalse((bool) $process->house->fresh()->is_active);
    }

    /** A rede de segurança no modelo: um caminho novo que se esqueça da regra rebenta em vez de publicar. */
    public function test_no_write_puts_an_existing_house_on_the_site_without_the_certificate(): void
    {
        $house = $this->makeHouse(['status' => 'approved', 'is_active' => false]);

        try {
            $house->update(['is_active' => true]);
            $this->fail('A casa passou a publicada sem certificado.');
        } catch (\DomainException $e) {
            $this->assertSame(House::ENERGY_CERTIFICATE_REFUSAL, $e->getMessage());
        }
        $this->assertFalse((bool) $house->fresh()->is_active);
        $this->assertFalse($house->fresh()->approveForAdvertising());
    }

    /** A manager's deliberate «off» survives the stage: the switch is a veto. */
    public function test_an_approved_and_deactivated_house_keeps_the_veto(): void
    {
        $consultant = $this->userWithRole('RealEstateAgent');
        $process = $this->makeProcess($consultant);
        $this->signRgpd($process);
        $this->registerContract($process);
        $house = $process->house;
        $house->update(['status' => 'approved', 'is_active' => false]);
        $photo = $this->photoFor($house);

        $this->moveStage($process, 'Anúncio do Imóvel');

        $this->assertFalse((bool) $house->fresh()->is_active);
        $this->asAnonymous();
        $this->get(route('property-details', ['id' => $house->id]))->assertNotFound();
        $this->get(route('house-images.show', ['id' => $photo->id]))->assertNotFound();
    }

    /** An agent's edit still waiting for a manager is not approved by the stage. */
    public function test_a_pending_edit_is_not_approved_by_the_stage(): void
    {
        $consultant = $this->userWithRole('RealEstateAgent');
        $process = $this->makeProcess($consultant);
        $this->signRgpd($process);
        $this->registerContract($process);
        $house = $process->house;
        $house->update([
            'status' => 'pending',
            'is_active' => false,
            'pending_changes' => ['price' => ['old' => 240000, 'new' => 1]],
        ]);

        $this->moveStage($process, 'Anúncio do Imóvel');

        $house->refresh();
        $this->assertSame('pending', $house->status);
        $this->assertFalse((bool) $house->is_active);
        $this->assertEquals(240000, (float) $house->price);
    }

    /**
     * The public «Contacta-me» follows the consultant of the process that is
     * advertising the house, not whoever registered it in Gestão de Imóveis
     * (`houses.agent_id`). A house with no process keeps its agent.
     */
    public function test_the_public_contact_is_the_advertising_processs_consultant(): void
    {
        $registrar = $this->userWithRole('RealEstateAgent', null, ['name' => 'Quem Registou', 'phone_number' => '910000001']);
        $consultant = $this->userWithRole('RealEstateAgent', null, ['name' => 'Consultora Do Processo', 'phone_number' => '910000002']);
        $house = $this->makeHouse(['agent_id' => $registrar->id, 'agent_name' => null, 'status' => 'approved', 'is_active' => true]);
        $process = $this->makeProcess($consultant, ['house_id' => $house->id]);
        $this->signRgpd($process);
        $this->registerContract($process);
        $this->moveStage($process, 'Anúncio do Imóvel');

        $this->asAnonymous();
        $property = $this->get(route('property-details', ['id' => $house->id]))
            ->assertOk()->viewData('page')['props']['property'];
        $this->assertSame('Consultora Do Processo', $property['agent_name']);
        $this->assertSame('910000002', $property['agent_phone']);

        // Control: a house with no process still shows its agent.
        $plain = $this->makeHouse(['agent_id' => $registrar->id, 'agent_name' => null, 'status' => 'approved', 'is_active' => true, 'location' => 'Rua Sem Processo 1']);
        $property = $this->get(route('property-details', ['id' => $plain->id]))
            ->assertOk()->viewData('page')['props']['property'];
        $this->assertSame('Quem Registou', $property['agent_name']);
        $this->assertSame('910000001', $property['agent_phone']);
    }

    /**
     * «Suspender anúncio» takes the house off the site without leaving the
     * stage, with the reason in the notes; «Voltar a publicar» puts it back.
     */
    public function test_the_advertisement_can_be_suspended_and_resumed_without_changing_the_stage(): void
    {
        $process = $this->advertisedProcess();
        $house = $process->house;
        $photo = $this->photoFor($house);
        $consultant = $process->assignee;

        $ad = $this->actingAs($consultant)->get(route('real-estate.process.detail', ['id' => $process->id]))
            ->viewData('page')['props']['process']['advertising'];
        $this->assertTrue($ad['can_suspend']);
        $this->assertFalse($ad['can_resume']);

        // The reason is required.
        $this->actingAs($consultant)
            ->patch(route('real-estate.process.suspend-advertising', ['id' => $process->id]), ['reason' => ''])
            ->assertSessionHasErrors('reason');
        $this->assertTrue((bool) $house->fresh()->is_active);

        $this->actingAs($consultant)
            ->patch(route('real-estate.process.suspend-advertising', ['id' => $process->id]), ['reason' => 'O proprietário pediu uma pausa.'])
            ->assertSessionHasNoErrors();

        $this->assertSame('Anúncio do Imóvel', $process->fresh()->stage);
        $this->assertFalse((bool) $house->fresh()->is_active);
        $this->assertDatabaseHas('real_estate_process_notes', [
            'real_estate_process_id' => $process->id,
            'user_id' => $consultant->id,
            'note' => 'Anúncio suspenso — o imóvel saiu do site público. Motivo: O proprietário pediu uma pausa.',
        ]);

        $ad = $this->actingAs($consultant)->get(route('real-estate.process.detail', ['id' => $process->id]))
            ->viewData('page')['props']['process']['advertising'];
        $this->assertFalse($ad['can_suspend']);
        $this->assertTrue($ad['can_resume']);
        $this->assertStringContainsString('o anúncio está suspenso', mb_strtolower($ad['blocked_reason']));

        $this->asAnonymous();
        $this->get(route('property-details', ['id' => $house->id]))->assertNotFound();
        $this->get(route('house-images.show', ['id' => $photo->id]))->assertNotFound();

        $this->actingAs($consultant)
            ->patch(route('real-estate.process.resume-advertising', ['id' => $process->id]))
            ->assertSessionHasNoErrors();
        $this->assertTrue((bool) $house->fresh()->is_active);
        $this->assertDatabaseHas('real_estate_process_notes', [
            'real_estate_process_id' => $process->id,
            'note' => 'Anúncio retomado — o imóvel voltou ao site público.',
        ]);

        // «Desde …» must not claim the ad has been up since the stage began.
        $ad = $this->actingAs($consultant)->get(route('real-estate.process.detail', ['id' => $process->id]))
            ->viewData('page')['props']['process']['advertising'];
        $this->assertSame('resumed', $ad['since_kind']);

        $this->asAnonymous();
        $this->get(route('property-details', ['id' => $house->id]))->assertOk();
        $this->get(route('house-images.show', ['id' => $photo->id]))->assertOk();
    }

    /**
     * The confirmation before entering the stage must know when the house will
     * NOT go up (a manager's veto) — and must not say so for a house that is
     * only pending review, which the stage approves.
     */
    public function test_the_payload_says_when_entering_the_stage_will_not_publish(): void
    {
        $consultant = $this->userWithRole('RealEstateAgent');
        $process = $this->makeProcess($consultant);
        $this->signRgpd($process);
        $this->registerContract($process);

        $flag = fn () => $this->actingAs($consultant)->get(route('real-estate.process.detail', ['id' => $process->id]))
            ->viewData('page')['props']['process']['advertising']['house_vetoed'];

        $process->house->update(['status' => 'pending', 'is_active' => false]);
        $this->assertFalse($flag());

        $process->house->update(['status' => 'approved', 'is_active' => false]);
        $this->assertTrue($flag());
    }

    /** Nothing to suspend before the stage; nothing to resume after leaving it. */
    public function test_suspend_and_resume_only_apply_in_the_advertising_stage(): void
    {
        $consultant = $this->userWithRole('RealEstateAgent');
        $process = $this->makeProcess($consultant);
        $this->signRgpd($process);
        $this->registerContract($process);
        $this->deliverEnergyCertificate($process);
        $process->house->update(['status' => 'approved', 'is_active' => true]);

        $this->actingAs($consultant)
            ->patch(route('real-estate.process.suspend-advertising', ['id' => $process->id]), ['reason' => 'x'])
            ->assertSessionHasErrors('reason');

        $process->house->update(['is_active' => false]);
        $this->actingAs($consultant)
            ->patch(route('real-estate.process.resume-advertising', ['id' => $process->id]))
            ->assertSessionHasErrors('reason');
        $this->assertFalse((bool) $process->house->fresh()->is_active);
    }

    /** Someone who cannot edit the process cannot take its house off the site. */
    public function test_a_stranger_cannot_suspend_the_advertisement(): void
    {
        $process = $this->advertisedProcess();
        $stranger = $this->userWithRole('RealEstateAgent');

        $this->actingAs($stranger)
            ->patch(route('real-estate.process.suspend-advertising', ['id' => $process->id]), ['reason' => 'x'])
            ->assertStatus(404);
        $this->assertTrue((bool) $process->house->fresh()->is_active);
    }

    /**
     * Editing house A in Gestão de Imóveis cannot delete a photo of house B by
     * slipping its id into `deleted_images[]` — the id is resolved within the
     * house being edited, as `image_orders` already was.
     */
    public function test_editing_one_house_cannot_delete_another_houses_photo(): void
    {
        $ceo = $this->userWithRole('CEO');
        $mine = $this->makeHouse();
        $theirs = $this->makeHouse(['location' => 'Rua de Outra Casa 1']);
        $myPhoto = $this->photoFor($mine);
        $theirPhoto = $this->photoFor($theirs);

        $this->actingAs($ceo)
            ->post(route('admin.houses.update', ['id' => $mine->id]), [
                'listing_type' => 'buy',
                'location' => $mine->location,
                'city' => $mine->city,
                'property_type' => $mine->property_type,
                'price' => 240000,
                'bedrooms' => 3,
                'bathrooms' => 2,
                'area' => 108,
                'deleted_images' => [$theirPhoto->id, $myPhoto->id],
            ])
            ->assertSessionHasNoErrors();

        // Control: the photo of the house being edited IS deleted.
        $this->assertDatabaseMissing('house_images', ['id' => $myPhoto->id]);
        $this->assertDatabaseHas('house_images', ['id' => $theirPhoto->id]);
        $this->assertTrue(Storage::disk('private')->exists($theirPhoto->stored_path));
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
        $this->deliverEnergyCertificate($process);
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

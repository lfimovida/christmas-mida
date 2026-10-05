<?php

namespace Tests\Feature;

use App\Models\House;
use App\Models\HouseImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * O `down()` da migração das fotografias dos imóveis (LF-1421), corrido até ao
 * fim — LF-100243, isolado em LF-100335.
 *
 * **Porque é que estes dois testes vivem aqui e não no RealEstateAdvertisingTest.**
 * O `down()` faz `dropColumn`. Em MySQL/MariaDB uma instrução de esquema comete
 * a transacção aberta, e a transacção era o que o RefreshDatabase ia desfazer no
 * fim do teste. O Laravel dá por isso (a ligação já não está numa transacção) e
 * marca a base como suja: o teste SEGUINTE corre um `migrate:fresh` inteiro, que
 * sob carga mediu ~8 min. Dois destes a meio da classe grande punham-na acima do
 * limite de 1500 s. Aqui, no grupo `migrations` (excluído da suite por omissão
 * no phpunit.xml, como o MigrationRollbackTest), o custo é pago só por quem os
 * pede:
 *
 *     php artisan test --group=migrations --filter=RealEstateAdvertisingMigrationRollbackTest
 *
 * Medido a 24/09/2026, com a máquina em load 30-50: cada teste desta classe
 * paga o seu próprio `migrate:fresh` (680 s e 712 s; 1393 s a classe). Não há
 * como poupar o segundo: o que o `down()` cometeu (linhas do setUp incluídas)
 * já não se desfaz, e só uma base nova é limpa.
 *
 * O teste irmão que prova que o `down()` se RECUSA a correr ficou na classe
 * grande: recusa-se antes de tocar no esquema, e não comete nada.
 */
#[Group('migrations')]
class RealEstateAdvertisingMigrationRollbackTest extends TestCase
{
    use RefreshDatabase, MakesRealEstateProcesses;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRealEstateWorld();
        Storage::fake('private');
        Storage::fake('public');
    }

    private function photoFor(House $house): HouseImage
    {
        return HouseImage::storeFor($house, UploadedFile::fake()->image('casa.jpg'), 0);
    }

    /** A migração das fotografias, carregada do ficheiro para lhe correr o `down()`. */
    private function photoMigration(): object
    {
        return require database_path('migrations/2026_09_22_100000_move_house_images_off_the_public_disk.php');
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
        // …e, com isso, cometeu a transacção do RefreshDatabase. É esta a razão
        // de a classe existir, e a premissa da guarda no tearDown do
        // RealEstateAdvertisingTest: se deixasse de ser verdade, a guarda
        // estaria a vigiar uma coisa que não acontece.
        $this->assertFalse(DB::connection()->getPdo()->inTransaction(), 'o down() devia ter cometido a transacção');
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
}

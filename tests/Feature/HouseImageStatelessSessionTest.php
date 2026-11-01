<?php

namespace Tests\Feature;

use App\Models\HouseImage;
use App\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\MakesRealEstateProcesses;
use Tests\TestCase;

/**
 * LF-100289 — a rota das fotografias de imóveis só arranca a sessão quando o
 * pedido já traz o cookie de sessão (StartSessionIfCookie). Sem cookie não há
 * INSERT em `sessions`; as regras de acesso ficam as mesmas e falham fechado.
 */
class HouseImageStatelessSessionTest extends TestCase
{
    use RefreshDatabase, MakesRealEstateProcesses;

    protected function setUp(): void
    {
        parent::setUp();
        // O driver de produção: é nele que cada imagem custava um INSERT.
        config(['session.driver' => 'database']);
        $this->seedRealEstateWorld();
        Storage::fake('private');
        Storage::fake('public');
    }

    private function photoOfAdvertisedHouse(): HouseImage
    {
        $consultant = $this->userWithRole('RealEstateAgent');
        $process = $this->makeProcess($consultant);
        $this->signRgpd($process);
        $this->registerContract($process);
        $this->deliverEnergyCertificate($process);
        $process->house->update(['is_active' => true]);
        $manager = $this->userWithRole('RealEstateManager');
        $this->actingAs($manager)
            ->patch(route('real-estate.process.update-stage', ['id' => $process->id]), ['stage' => 'Anúncio do Imóvel'])
            ->assertSessionHasNoErrors();

        return HouseImage::storeFor($process->house->fresh(), UploadedFile::fake()->image('casa.jpg'), 0);
    }

    /**
     * Uma sessão já gravada em `sessions` com este utilizador autenticado,
     * devolvida como id de cookie.
     *
     * Depois de gravar, esquece o driver e o store em memória (e os guards): o
     * pedido seguinte só encontra o utilizador se a rota ARRANCAR a sessão a
     * partir do cookie e a ler da tabela, como num pedido real. Sem isto o
     * teste lia o mesmo objeto em memória e passava com o middleware a não
     * correr (revisão do PR #690).
     */
    private function sessionCookieFor(User $user): string
    {
        $store = app('session')->driver();
        $store->setId($id = Str::random(40));
        $store->put('login_web_'.sha1(SessionGuard::class), $user->id);
        $store->save();

        app('session')->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app['auth']->forgetGuards();
        $this->assertSame(1, DB::table('sessions')->where('id', $id)->count(), 'a sessão não ficou na tabela');

        return $id;
    }

    private function asAnonymousWithNoSessions(): void
    {
        $this->app['auth']->guard()->logout();
        $this->app['auth']->forgetGuards();
        DB::table('sessions')->delete();
        $this->assertFalse(\Illuminate\Support\Facades\Auth::check());
    }

    public function test_no_cookie_advertised_property_serves_the_photo_without_creating_a_session(): void
    {
        $image = $this->photoOfAdvertisedHouse();
        $this->asAnonymousWithNoSessions();

        $response = $this->get(route('house-images.show', ['id' => $image->id]));

        $response->assertOk();
        $this->assertSame(0, DB::table('sessions')->count(), 'a fotografia criou uma sessão');
        $this->assertNull($response->headers->getCookies()[0] ?? null, 'a fotografia emitiu um cookie');
    }

    public function test_no_cookie_unadvertised_property_is_404_and_creates_no_session(): void
    {
        $process = $this->makeProcess($this->userWithRole('RealEstateAgent'));
        $process->house->update(['is_active' => false]);
        $image = HouseImage::storeFor($process->house, UploadedFile::fake()->image('casa.jpg'), 0);
        $this->asAnonymousWithNoSessions();

        $this->get(route('house-images.show', ['id' => $image->id]))->assertNotFound();
        $this->assertSame(0, DB::table('sessions')->count());
    }

    public function test_with_the_session_cookie_the_owner_still_opens_an_unadvertised_photo(): void
    {
        $owner = $this->userWithRole('RealEstateAgent');
        $process = $this->makeProcess($owner);
        $image = HouseImage::storeFor($process->house, UploadedFile::fake()->image('casa.jpg'), 0);
        $cookie = $this->sessionCookieFor($owner);

        $this->withCookie(config('session.cookie'), $cookie)
            ->get(route('house-images.show', ['id' => $image->id]))
            ->assertOk();
    }

    public function test_with_the_session_cookie_another_structure_still_gets_404(): void
    {
        $owner = $this->userWithRole('RealEstateAgent');
        $other = $this->userWithRole('Consultant');
        $process = $this->makeProcess($owner);
        $image = HouseImage::storeFor($process->house, UploadedFile::fake()->image('casa.jpg'), 0);
        $cookie = $this->sessionCookieFor($other);

        $this->withCookie(config('session.cookie'), $cookie)
            ->get(route('house-images.show', ['id' => $image->id]))
            ->assertNotFound();
    }
}

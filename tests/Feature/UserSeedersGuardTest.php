<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\MockUsersSeeder;
use Database\Seeders\RealEstateUsersSeeder;
use Database\Seeders\TestDataSeeder2025;
use Database\Seeders\UsersSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100657 (auditoria #9) — os três seeders que criam utilizadores.
 *
 * Antes criavam contas, SuperAdmin e CEO incluídos, com uma password literal
 * do repositório e sem guarda de ambiente; o UsersSeeder trazia ainda dados
 * pessoais de colaboradores. Estes testes provam a guarda, que a password não
 * sai do repositório, e que os dados pessoais saíram.
 */
class UserSeedersGuardTest extends TestCase
{
    use RefreshDatabase;

    private const SEEDERS = [
        'users' => [UsersSeeder::class],
        'mock' => [MockUsersSeeder::class],
        'real estate' => [RealEstateUsersSeeder::class],
    ];

    /**
     * LF-100657 (ronda 2): o quarto seeder que cria contas. Precisa dos dados
     * de referência (setores, estados) para correr até ao fim, por isso entra
     * nos testes da guarda e do código-fonte, não nos que o correm.
     */
    private const GUARDED_ONLY = [
        'test data 2025' => [TestDataSeeder2025::class],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'SuperAdmin', 'CEO', 'OperationsDirector', 'FinancialDirector', 'NationalCoordinator',
            'MarketingDirector', 'Coordinator', 'AdministrativeCoordinator', 'AcademyDirector',
            'CreditManager', 'JuniorDistrictDirector', 'TeamDirector', 'Consultant', 'RealEstateManager',
        ] as $role) {
            Role::findOrCreate($role, 'web');
        }
    }

    public static function seeders(): array
    {
        return self::SEEDERS;
    }

    public static function allUserSeeders(): array
    {
        return self::SEEDERS + self::GUARDED_ONLY;
    }

    /** @param class-string<Seeder> $seeder */
    #[DataProvider('allUserSeeders')]
    public function test_recusa_correr_em_producao_e_nao_cria_contas(string $seeder): void
    {
        app()['env'] = 'production';
        $before = User::count();

        try {
            app($seeder)->run();
            $this->fail("{$seeder} correu em produção.");
        } catch (RuntimeException $e) {
            $this->assertMatchesRegularExpression('/APP_ENV=production/', $e->getMessage());
        }

        $this->assertSame($before, User::count());
    }

    /** @param class-string<Seeder> $seeder */
    #[DataProvider('allUserSeeders')]
    public function test_recusa_quando_o_app_url_aponta_para_producao(string $seeder): void
    {
        // O dev da L&F corre com APP_ENV=staging: o host também conta.
        app()['env'] = 'staging';
        config(['app.url' => 'https://lfimovida.pt']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/aponta para produção/u');

        app($seeder)->run();
    }

    /** @param class-string<Seeder> $seeder */
    #[DataProvider('allUserSeeders')]
    public function test_recusa_um_ambiente_desconhecido(string $seeder): void
    {
        app()['env'] = 'homologacao';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/não está em/u');

        app($seeder)->run();
    }

    /** @param class-string<Seeder> $seeder */
    #[DataProvider('seeders')]
    public function test_sem_seed_user_password_nenhuma_string_do_repositorio_abre_as_contas(string $seeder): void
    {
        config(['app.seed_user_password' => null]);

        app($seeder)->run();

        $users = User::all();
        $this->assertNotEmpty($users);

        // Qualquer literal entre plicas no ficheiro do seeder (é aí que a
        // password estava) não pode autenticar nenhuma das contas criadas.
        $source = file_get_contents((new \ReflectionClass($seeder))->getFileName());
        preg_match_all("/'([^']{4,})'/", $source, $m);
        $literals = array_unique($m[1]);

        foreach ($users as $user) {
            foreach ($literals as $literal) {
                $this->assertFalse(
                    Hash::check($literal, $user->password),
                    "{$seeder}: a conta #{$user->id} abre com uma string escrita no seeder."
                );
            }
        }
    }

    /** @param class-string<Seeder> $seeder */
    #[DataProvider('seeders')]
    public function test_com_seed_user_password_as_contas_abrem_com_ela(string $seeder): void
    {
        config(['app.seed_user_password' => 'seed-test-Pw-7731']);

        app($seeder)->run();

        $users = User::all();
        $this->assertNotEmpty($users);
        foreach ($users as $user) {
            $this->assertTrue(Hash::check('seed-test-Pw-7731', $user->password));
        }
    }

    public function test_os_seeders_nao_trazem_dados_pessoais_de_colaboradores(): void
    {
        foreach (self::allUserSeeders() as [$seeder]) {
            $source = file_get_contents((new \ReflectionClass($seeder))->getFileName());

            // assertFalse/assertSame e não assertStringNotContainsString: uma
            // falha não pode imprimir o ficheiro (os dados pessoais antigos).
            foreach (['@lfimovida.pt', '@hotmail.com'] as $needle) {
                $this->assertFalse(str_contains($source, $needle), "{$seeder} ainda contém {$needle}.");
            }
            // Um NIF/IBAN/telefone/data escrito à mão; um rand() sintético pode ficar.
            foreach (['taxpayer_number', 'iban', 'phone_number', 'birth_date'] as $key) {
                $this->assertSame(0, preg_match("/'{$key}'\\s*=>\\s*(['\"]|Carbon::parse)/", $source), "{$seeder} ainda tem {$key} literal.");
            }
            // Nenhuma password literal: todas vêm de seedUserPassword().
            $this->assertSame(0, preg_match("/'password'\\s*=>\\s*'/", $source), "{$seeder} ainda tem uma password literal.");
        }
    }
}

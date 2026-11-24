<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * LF-101162: o artigo do manual «Alterar a palavra-passe e o perfil» descreve ecrãs reais.
 * Cada rótulo que o artigo põe a negrito tem de existir no ecrã que nomeia; se o ecrã mudar
 * um rótulo (ou a rota mudar), o artigo fica vermelho em vez de ensinar um botão que já não existe.
 * O artigo também tem de estar na matriz do ManualArticlesSeeder como geral (todos os papéis)
 * e ter a captura committed (sem ela o ManualArticlesContentSeeder deixa-o em rascunho).
 */
class ManualPasswordProfileArticleTest extends TestCase
{
    private const SLUG = 'alterar-palavra-passe-e-perfil';

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    private static function read(string $relative): string
    {
        $path = self::root().'/'.$relative;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    private function article(): string
    {
        return self::read('database/seeders/manual/'.self::SLUG.'.md');
    }

    /** Rótulo a negrito no artigo → ficheiros onde o ecrã o desenha. */
    private const LABELS = [
        'Perfil' => ['resources/js/Layouts/AuthenticatedLayout.jsx', 'resources/js/Pages/Profile/Edit.jsx'],
        'Menu da conta' => ['resources/js/Layouts/AuthenticatedLayout.jsx'],
        'Informações do Perfil' => ['resources/js/Pages/Profile/Partials/UpdateProfileInformationForm.jsx'],
        'Nome' => ['resources/js/Pages/Profile/Partials/UpdateProfileInformationForm.jsx'],
        'Email' => ['resources/js/Pages/Profile/Partials/UpdateProfileInformationForm.jsx'],
        'Código de Agente' => ['resources/js/Pages/Profile/Partials/UpdateProfileInformationForm.jsx'],
        'Cancelar a mudança de email' => ['resources/js/Pages/Profile/Partials/UpdateProfileInformationForm.jsx'],
        'O meu microsite' => ['resources/js/Pages/Profile/Partials/MicrositeLinkCard.jsx'],
        'Cartão de visita' => ['resources/js/Components/BusinessCardField.jsx'],
        'Atualizar Palavra-passe' => ['resources/js/Pages/Profile/Partials/UpdatePasswordForm.jsx'],
        'Palavra-passe Atual' => ['resources/js/Pages/Profile/Partials/UpdatePasswordForm.jsx'],
        'Nova Palavra-passe' => ['resources/js/Pages/Profile/Partials/UpdatePasswordForm.jsx'],
        'Confirmar Palavra-passe' => ['resources/js/Pages/Profile/Partials/UpdatePasswordForm.jsx'],
        'Guardar' => ['resources/js/Pages/Profile/Partials/UpdatePasswordForm.jsx', 'resources/js/Pages/Profile/Partials/UpdateProfileInformationForm.jsx'],
        'Guardado.' => ['resources/js/Pages/Profile/Partials/UpdatePasswordForm.jsx'],
        'Esqueci-me da palavra-passe' => ['resources/js/Pages/Auth/Login.jsx'],
        'Recuperar palavra-passe' => ['resources/js/Pages/Auth/ForgotPassword.jsx'],
        'Enviar link' => ['resources/js/Pages/Auth/ForgotPassword.jsx'],
    ];

    public function test_every_bold_label_in_the_article_is_on_the_screen_it_names(): void
    {
        preg_match_all('/\*\*([^*]+)\*\*/u', $this->article(), $m);
        $bold = array_values(array_unique($m[1]));
        $this->assertNotEmpty($bold);
        foreach ($bold as $label) {
            $this->assertArrayHasKey($label, self::LABELS, "rótulo «{$label}» no artigo sem ecrã associado neste teste");
        }
        foreach (self::LABELS as $label => $files) {
            $this->assertContains($label, $bold, "o teste lista «{$label}», mas o artigo já não o usa");
            foreach ($files as $file) {
                $this->assertStringContainsString($label, self::read($file), "«{$label}» já não existe em {$file}");
            }
        }
    }

    public function test_the_paths_in_the_article_are_the_real_routes(): void
    {
        $article = $this->article();
        $web = self::read('routes/web.php');
        $auth = self::read('routes/auth.php');
        $this->assertStringContainsString('`/perfil`', $article);
        $this->assertMatchesRegularExpression("#Route::get\\('/perfil'.*->name\\('profile\\.edit'\\)#", $web);
        $this->assertStringContainsString('`/iniciar-sessao`', $article);
        $this->assertMatchesRegularExpression("#Route::get\\('iniciar-sessao'#", $auth);
        $this->assertStringContainsString('route("profile.edit")', self::read('resources/js/Layouts/AuthenticatedLayout.jsx'));
        $this->assertStringContainsString('route("password.request")', self::read('resources/js/Pages/Auth/Login.jsx'));
    }

    public function test_the_numbers_in_the_article_match_the_config(): void
    {
        $article = $this->article();
        // Password::defaults() sem personalização = mínimo de 8 caracteres.
        $this->assertStringContainsString('pelo menos 8 caracteres', $article);
        foreach (['app/Providers/AppServiceProvider.php'] as $file) {
            $this->assertStringNotContainsString('Password::defaults(', self::read($file), 'as regras da palavra-passe mudaram: atualize o artigo');
        }
        $this->assertStringContainsString('60 minutos', $article);
        $this->assertMatchesRegularExpression("/'expire'\\s*=>\\s*60,/", self::read('config/auth.php'));
        // A mudança de palavra-passe termina as outras sessões (LF-100648).
        $this->assertStringContainsString('endAllSessions', self::read('app/Http/Controllers/Auth/PasswordController.php'));
    }

    public function test_the_article_is_a_general_stub_with_a_committed_screenshot(): void
    {
        $seeder = self::read('database/seeders/ManualArticlesSeeder.php');
        $this->assertMatchesRegularExpression(
            "/'slug' => '".self::SLUG."', 'is_general' => true, 'roles' => \\[\\]/",
            $seeder
        );
        $this->assertFileExists(self::root().'/public/img/manual/'.self::SLUG.'.png');
        $this->assertStringContainsString('(/img/manual/'.self::SLUG.'.png)', $this->article());
    }
}

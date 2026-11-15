<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * LF-100657 (auditoria #10) — o layout de alojamento partilhado (repositório em
 * /public_html/app, dentro do DocumentRoot) punha .env, .git e logs servíveis
 * pelo Apache. O deploy é a imagem Docker (DocumentRoot = public/); o guia, o
 * script e o ramo do front controller que o suportavam saíram.
 */
class SharedHostingLayoutRemovedTest extends TestCase
{
    public function test_the_shared_hosting_guide_and_script_are_gone(): void
    {
        $this->assertFileDoesNotExist(base_path('deploy.sh'));
        $this->assertFileDoesNotExist(base_path('SHARED_HOSTING_SETUP.md'));
    }

    public function test_the_front_controller_never_boots_from_an_app_folder_inside_public(): void
    {
        $source = file_get_contents(public_path('index.php'));

        $this->assertStringNotContainsString("/app/vendor/autoload.php", $source);
        $this->assertStringNotContainsString("__DIR__.'/app'", $source);
        $this->assertStringContainsString("\$basePath = __DIR__.'/..';", $source);
    }

    public function test_nothing_in_the_build_or_pipelines_still_calls_deploy_sh(): void
    {
        foreach (['Dockerfile', 'docker-compose.yml', 'azure-pipelines.yml', 'docker/entrypoint.sh'] as $file) {
            $path = base_path($file);
            if (! is_file($path)) {
                continue;
            }

            // Comentários históricos podem citá-lo; uma invocação não.
            $this->assertDoesNotMatchRegularExpression(
                '/^(?!\s*#).*(\.\/deploy\.sh|bash\s+\S*deploy\.sh)/m',
                file_get_contents($path),
                "{$file} ainda invoca deploy.sh."
            );
        }
    }
}

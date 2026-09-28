<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Mida\MidaSystemPrompt;
use App\Services\Mida\MidaToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * 08/09 — Mida na Área do Formando. Francisco perguntou «do que fala este
 * vídeo» e a Mida respondeu que não encontrou o vídeo no manual e que ele o
 * visse. O prompt passa a dizer-lhe o que sabe (a descrição do módulo, no
 * contexto) e o que não sabe (o conteúdo dos vídeos) — e um formando continua
 * sem ferramentas de processos de crédito.
 */
class MidaAcademyContextTest extends TestCase
{
    use RefreshDatabase;

    private function trainee(): User
    {
        Role::firstOrCreate(['name' => 'Trainee', 'guard_name' => 'web']);
        $user = User::factory()->create();
        $user->assignRole('Trainee');

        return $user;
    }

    public function test_o_prompt_diz_ao_formando_o_que_a_mida_sabe_sobre_os_videos(): void
    {
        $prompt = MidaSystemPrompt::build($this->trainee(), []);

        $this->assertStringContainsString('ACADEMIA (formandos)', $prompt);
        $this->assertStringContainsString('ainda não tenho o conteúdo deste vídeo', $prompt);
        $this->assertStringContainsString('Perguntas e Respostas', $prompt);
        $this->assertStringContainsString('não diga que procurou no manual', $prompt);
    }

    public function test_um_formando_nao_tem_ferramentas_de_processos(): void
    {
        $names = collect(app(MidaToolRegistry::class)->definitionsForUser($this->trainee()))
            ->map(fn (array $def) => $def['function']['name'] ?? $def['name'] ?? '')
            ->all();

        $this->assertNotEmpty($names);
        foreach (['list_processes', 'get_process', 'create_process', 'update_process_stage', 'update_process_priority', 'add_process_note'] as $tool) {
            $this->assertNotContains($tool, $names, "um formando não pode ter a ferramenta {$tool}");
        }
        $this->assertContains('search_user_manual', $names);
    }
}

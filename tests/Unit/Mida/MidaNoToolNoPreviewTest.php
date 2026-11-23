<?php

namespace Tests\Unit\Mida;

use App\Http\Requests\ProfileUpdateRequest;
use App\Services\Mida\MidaSystemPrompt;
use Tests\Concerns\MidaSettingsMemoryDatabase;
use Tests\Fixtures\MidaEvalGrader;
use Tests\TestCase;

/**
 * LF-100993 (ronda de qualidade 24): sem ferramenta de escrita, a Mida
 * anunciava uma pré-visualização («Ação por confirmar:», «basta pedir para
 * confirmar») e mandava mudar o telemóvel no perfil, que não o tem.
 */
class MidaNoToolNoPreviewTest extends TestCase
{
    use MidaSettingsMemoryDatabase;

    public function test_the_rule_is_in_the_prompt_with_and_without_write_tools(): void
    {
        foreach ([[], ['add_lead_note']] as $tools) {
            $prompt = MidaSystemPrompt::build(MidaEvalGrader::fakeUser('Consultant'), $tools);
            $label = $tools === [] ? 'sem ferramentas' : 'com ferramentas';
            $this->assertStringContainsString(MidaSystemPrompt::NO_TOOL_NO_PREVIEW_RULE, $prompt, $label);
            $this->assertSame(1, substr_count($prompt, 'PEDIDOS SEM FERRAMENTA'), $label);
        }
        $this->assertStringContainsString('não escreva «Ação por confirmar»', MidaSystemPrompt::NO_TOOL_NO_PREVIEW_RULE);
    }

    /** O que a regra diz do perfil é o que o formulário do perfil aceita. */
    public function test_the_personal_data_split_matches_the_profile_form_and_the_staff_record(): void
    {
        $source = file_get_contents((new \ReflectionClass(ProfileUpdateRequest::class))->getFileName());
        $rules = substr($source, strpos($source, 'function rules('));
        $this->assertSame(1, preg_match('/return\s*\[(.*?)\n\s*\];/s', $rules, $m), 'rules() de ProfileUpdateRequest');
        preg_match_all("/^\s*'([a-z_]+)'\s*=>/m", $m[1], $keys);
        $fields = $keys[1];
        $this->assertContains('name', $fields);
        $this->assertContains('email', $fields);
        foreach (['phone', 'phone_number', 'iban', 'taxpayer_number', 'birth_date'] as $field) {
            $this->assertNotContains($field, $fields, "{$field} passou a mudar-se no perfil: rever NO_TOOL_NO_PREVIEW_RULE");
        }

        $staff = file_get_contents(app_path('Http/Controllers/StaffController.php'));
        foreach (['phone_number', 'iban', 'taxpayer_number', 'birth_date'] as $field) {
            $this->assertStringContainsString("'{$field}'", $staff, "{$field} saiu da ficha da equipa");
        }
        $this->assertStringContainsString('/perfil', MidaSystemPrompt::NO_TOOL_NO_PREVIEW_RULE);
        $this->assertStringContainsString('o telemóvel, o IBAN, o NIF e a data de nascimento estão na ficha da pessoa na equipa', MidaSystemPrompt::NO_TOOL_NO_PREVIEW_RULE);
    }
}

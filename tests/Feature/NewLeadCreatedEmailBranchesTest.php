<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * LF-1929 — validação do Francisco: o email «Simulação por Confirmar» mostrava
 * «@elseFoi criada uma nova simulação…». Blade só lê «@else» como diretiva
 * quando a palavra acaba aí; «@elseFoi» saía como texto, dentro do @if.
 */
class NewLeadCreatedEmailBranchesTest extends TestCase
{
    use RefreshDatabase;

    private const UNCONFIRMED = 'Os dados abaixo são os indicados no formulário.';

    private const NEW_SIMULATION = 'Foi criada uma nova simulação com informações de contacto.';

    private function body(array $data): string
    {
        $html = view('emails.notifications.new-lead-created', ['data' => $data + ['simulation_type' => 'vp']])->render();
        // The preheader repeats the sentence on purpose: read the body only.
        $html = preg_replace('/<title>.*?<\/title>/s', '', $html);

        return preg_replace('/\s+/u', ' ', strip_tags(preg_replace('/<div[^>]*display:\s*none[^>]*>.*?<\/div>/si', '', $html)));
    }

    public function test_the_unconfirmed_branch_shows_only_its_sentence(): void
    {
        $body = $this->body(['contacts_unconfirmed' => true]);

        $this->assertStringContainsString(self::UNCONFIRMED, $body);
        $this->assertStringNotContainsString(self::NEW_SIMULATION, $body);
        $this->assertDoesNotMatchRegularExpression('/@(if|else|endif)/', $body);
    }

    public function test_the_new_simulation_branch_shows_only_its_sentence(): void
    {
        $body = $this->body([]);

        $this->assertStringContainsString(self::NEW_SIMULATION, $body);
        $this->assertStringNotContainsString(self::UNCONFIRMED, $body);
        $this->assertDoesNotMatchRegularExpression('/@(if|else|endif)/', $body);
    }

    /** The same slip anywhere else: a closing directive glued to the next word prints as text. */
    public function test_no_view_glues_a_directive_to_the_next_word(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS));
        $offenders = [];
        foreach ($files as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            if (preg_match_all('/@(else|endif|endforeach|endunless|endisset|endempty|endswitch)(?!if\b|forelse\b)[\p{L}\d_]+/u',
                file_get_contents($file->getPathname()), $m)) {
                $offenders[] = $file->getPathname().': '.implode(', ', $m[0]);
            }
        }

        $this->assertSame([], $offenders);
    }
}

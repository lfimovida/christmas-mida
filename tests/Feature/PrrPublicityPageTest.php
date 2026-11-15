<?php

namespace Tests\Feature;

use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * LF-1572 — a publicitação do apoio do PRR (Linha IA nas PME) no site público.
 * A ficha é a «FICHA WEB» da L&F, palavra por palavra: este teste prende os
 * valores que a regra de publicitação exige (beneficiário, montantes, aviso).
 */
class PrrPublicityPageTest extends TestCase
{
    public function test_the_page_is_public_and_carries_the_project_sheet(): void
    {
        $this->get('/projetos-cofinanciados')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('ProjetosCofinanciados')
                ->where('sheet', [
                    ['label' => 'Aviso', 'value' => '03/C05-i14.01/2025 “Linha IA nas PME”'],
                    ['label' => 'Projeto', 'value' => '25857 “FMB Connect.AI”'],
                    ['label' => 'Entidade beneficiária', 'value' => 'GRUPO LIBERDADE FINANCEIRA, UNIPESSOAL, LDA'],
                    ['label' => 'Região de intervenção', 'value' => 'Norte'],
                    ['label' => 'Custo total elegível', 'value' => '378.051,83 €'],
                    ['label' => 'Apoio financeiro da União Europeia', 'value' => '283.538,87 €'],
                ])
                ->has('objectives', 3)
                ->where('objectives.0', fn ($text) => str_starts_with($text, 'O projeto “FMB Connect.AI” tem como principal objetivo'))
                ->where('objectives.2', fn ($text) => str_ends_with($text, 'transição verde da economia portuguesa.'))
            );
        $this->assertSame(route('cofinanced-projects', [], false), '/projetos-cofinanciados');
    }

    public function test_the_footer_links_to_it_and_the_assets_are_published(): void
    {
        // GuestFooter is the footer of every public page (Welcome, Sobre,
        // Financiamento, Imobiliário, the legal pages, …).
        $footer = file_get_contents(resource_path('js/Components/Guest/GuestFooter.jsx'));
        $this->assertStringContainsString('href={route("cofinanced-projects")}', $footer);
        $this->assertStringContainsString('src={PRR_LOGOS.white}', $footer);

        foreach (['img/prr/barra-logos-cor.png', 'img/prr/barra-logos-branco.png', 'img/prr/cartaz-prr-fmb-connect-ai.pdf'] as $asset) {
            $this->assertFileExists(public_path($asset));
        }
        $this->assertStringStartsWith('%PDF', file_get_contents(public_path('img/prr/cartaz-prr-fmb-connect-ai.pdf'), false, null, 0, 4));
        [$width, $height] = getimagesize(public_path('img/prr/barra-logos-branco.png'));
        $this->assertSame([2000, 289], [$width, $height], 'the bar keeps the original 4925×711 proportion');
    }
}

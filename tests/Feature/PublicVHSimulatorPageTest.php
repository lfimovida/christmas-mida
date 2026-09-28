<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * LF-285 — smoke da página pública do simulador Vida Habitação.
 *
 * A impressão passou a ser feita por um componente próprio (PrintableVHResult)
 * ligado ao SimulatorVH; este teste garante que a página que o monta continua
 * a renderizar sem sessão, com o tipo `vh` e a flag pública, e que entrega ao
 * simulador os fracionamentos e as coberturas de que o resultado impresso vive.
 */
class PublicVHSimulatorPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_pagina_publica_do_simulador_vh_renderiza(): void
    {
        $this->get('/publico/simular/vida-habitacao')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Simulate/Index')
                ->where('type', 'vh')
                ->where('isPublic', true)
                ->has('paymentSplittings')
                ->has('coverages')
                ->has('defaultEuribor')
            );
    }
}

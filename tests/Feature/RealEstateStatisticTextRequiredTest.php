<?php

namespace Tests\Feature;

use App\Models\RealEstateStatistic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1819 — validação de 13/11 (ponto 18): «Adicionar Estatística» sem texto só
 * dizia «Ocorreu um erro ao criar a estatística». O servidor já recusava, mas
 * com «O campo "text" é obrigatório.» e o ecrã não lia o erro `text`. Agora a
 * mensagem diz «texto»; RealEstateSettings.jsx lê errors.text primeiro e
 * avisa antes de enviar quando o texto está vazio.
 */
class RealEstateStatisticTextRequiredTest extends TestCase
{
    use RefreshDatabase;

    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Role::findOrCreate('RealEstateAgent', 'web');
        $this->agent = User::factory()->create();
        $this->agent->assignRole('RealEstateAgent');
    }

    public function test_creating_without_text_says_the_text_is_missing_in_portuguese(): void
    {
        $this->actingAs($this->agent)
            ->post(route('admin.real-estate.statistics.store'), ['text' => '', 'order' => 1])
            ->assertSessionHasErrors(['text' => 'O campo "texto" é obrigatório.']);

        $this->assertSame(0, RealEstateStatistic::count());
    }

    public function test_editing_to_empty_text_says_the_same(): void
    {
        $stat = RealEstateStatistic::create(['text' => 'Casas vendidas', 'order' => 1, 'is_active' => true]);

        $this->actingAs($this->agent)
            ->put(route('admin.real-estate.statistics.update', $stat->id), ['text' => '', 'order' => 1])
            ->assertSessionHasErrors(['text' => 'O campo "texto" é obrigatório.']);

        $this->assertSame('Casas vendidas', $stat->fresh()->text);
    }

    /** Anchor: with text the statistic is created, so the refusal above is about the text. */
    public function test_with_text_it_is_created(): void
    {
        $this->actingAs($this->agent)
            ->post(route('admin.real-estate.statistics.store'), ['text' => 'Casas vendidas', 'order' => 1])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, RealEstateStatistic::count());
    }
}

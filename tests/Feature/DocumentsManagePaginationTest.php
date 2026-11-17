<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100369 G8 — «Gerir Documentos» (/admin/documentos) punha os 2 051
 * documentos numa só página (1,2 MB de HTML). Agora: 25 por página, com
 * pesquisa por nome, no servidor.
 */
class DocumentsManagePaginationTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        Role::findOrCreate('AdministrativeCoordinator', 'web');
        $user = User::factory()->create();
        $user->assignRole('AdministrativeCoordinator');

        return $user;
    }

    private function seedDocuments(int $n, string $prefix): void
    {
        for ($i = 1; $i <= $n; $i++) {
            Document::create([
                'name' => sprintf('%s %03d.pdf', $prefix, $i),
                'path' => "documents/{$prefix}-{$i}.pdf",
                'size' => 1000,
            ]);
        }
    }

    public function test_the_list_is_paginated_at_25(): void
    {
        $this->seedDocuments(30, 'Manual');

        $this->actingAs($this->admin())->get(route('documents.manage'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Documents/Index')
                ->has('documents', 25)
                ->where('pagination.total', 30)
                ->where('pagination.last_page', 2));

        $this->get(route('documents.manage', ['page' => 2]))
            ->assertInertia(fn ($page) => $page->has('documents', 5)->where('pagination.current_page', 2));
    }

    public function test_search_filters_by_name(): void
    {
        $this->seedDocuments(3, 'Contrato');
        $this->seedDocuments(4, 'Tabela');

        $this->actingAs($this->admin())->get(route('documents.manage', ['q' => 'contrato']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('documents', 3)
                ->where('documents.0.name', fn ($name) => str_starts_with($name, 'Contrato'))
                ->where('filters.q', 'contrato'));

        // «%» é texto, não um curinga que devolve tudo.
        $this->get(route('documents.manage', ['q' => '%']))
            ->assertInertia(fn ($page) => $page->has('documents', 0));
    }
}

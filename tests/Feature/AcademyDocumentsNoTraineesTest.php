<?php

namespace Tests\Feature;

use App\Models\AcademyTrainer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100542 — /academy/documentos dava 500 com formadores ativos e nenhum
 * formando: getAcademyUsers fazia merge() de uma Eloquent\Collection vazia
 * com arrays (getKey() num array).
 */
class AcademyDocumentsNoTraineesTest extends TestCase
{
    use RefreshDatabase;

    public function test_documents_page_opens_with_active_trainers_and_no_trainees(): void
    {
        foreach (['CEO', 'Trainer'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $trainerUser = User::factory()->create(['name' => 'Formadora Teste']);
        $trainerUser->assignRole('Trainer');
        // Atribuir o papel pode já criar o registo de formador: garantir só que está ativo.
        AcademyTrainer::updateOrCreate(['user_id' => $trainerUser->id], ['is_active' => true]);
        $this->assertSame(0, \App\Models\AcademyTrainee::count());

        $ceo = User::factory()->create();
        $ceo->assignRole('CEO');

        $this->actingAs($ceo)->get(route('academy.documents.index'))->assertOk();
    }
}

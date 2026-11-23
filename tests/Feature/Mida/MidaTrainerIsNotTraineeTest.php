<?php

namespace Tests\Feature\Mida;

use App\Models\User;
use App\Services\Mida\MidaSystemPrompt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-100930 — quality round 6 (DEV conv 912, 913, 915, 919): every process
 * question from designer+formador (Trainer) got the trainee's reason, «fica
 * disponível depois de concluir a formação e de ser convertido em consultor».
 * The sentence was in the Academia block that every role receives.
 */
class MidaTrainerIsNotTraineeTest extends TestCase
{
    use RefreshDatabase;

    private const TRAINEE_PATH = 'convertido em consultor. ';

    private function userWith(string ...$roles): User
    {
        $user = User::factory()->create();
        foreach ($roles as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
            $user->assignRole($role);
        }

        return $user->fresh();
    }

    public function test_the_trainer_is_told_they_teach_not_the_trainee_path(): void
    {
        $prompt = MidaSystemPrompt::build($this->userWith('Trainer'), []);

        $this->assertStringNotContainsString(self::TRAINEE_PATH, $prompt);
        $this->assertStringContainsString('O utilizador é FORMADOR', $prompt);
    }

    public function test_the_trainee_keeps_the_trainee_path(): void
    {
        $prompt = MidaSystemPrompt::build($this->userWith('Trainee'), []);

        $this->assertStringContainsString(self::TRAINEE_PATH, $prompt);
        $this->assertStringNotContainsString('O utilizador é FORMADOR', $prompt);
    }

    public function test_other_roles_get_neither_line(): void
    {
        $prompt = MidaSystemPrompt::build($this->userWith('Consultant'), []);

        $this->assertStringNotContainsString(self::TRAINEE_PATH, $prompt);
        $this->assertStringNotContainsString('O utilizador é FORMADOR', $prompt);
    }
}

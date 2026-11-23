<?php

namespace Tests\Feature\NeedsYou;

use App\Models\AcademyCandidate;
use App\Models\AcademyTrainee;
use App\Models\PostTrainingFormSubmission;
use App\Models\PostTrainingQuestionSet;
use App\Models\PostTrainingQuestionSetVersion;
use App\Models\User;

/**
 * §6 — #15 post_training_call_due (sem a parte «Marcar cria uma tarefa»: PR-2).
 */
class PostTrainingCallDueProviderTest extends NeedsYouTestCase
{
    private function trainee(User $supervisor, int $endedDaysAgo, string $name): User
    {
        $user = $this->user('Consultant', ['supervisor_id' => $supervisor->id, 'name' => $name]);
        $candidate = AcademyCandidate::create([
            'nome_completo' => $name, 'email' => $user->email, 'contacto' => '910000000',
            'cargo_pretendido' => 'Consultor', 'status' => 'registered',
        ]);
        AcademyTrainee::create([
            'candidate_id' => $candidate->id, 'user_id' => $user->id,
            'registration_date' => now()->subDays(60)->toDateString(),
            'training_end_date' => now()->subDays($endedDaysAgo)->toDateString(),
            'status' => 'completed',
        ]);

        return $user;
    }

    private function submissionFor(User $trainee, User $admin): void
    {
        $set = PostTrainingQuestionSet::create(['type' => 'academy', 'name' => 'Pós-formação', 'is_active' => true, 'created_by' => $admin->id]);
        $version = PostTrainingQuestionSetVersion::create(['question_set_id' => $set->id, 'version_number' => 1, 'is_active' => true, 'created_by' => $admin->id]);
        PostTrainingFormSubmission::create([
            'question_set_version_id' => $version->id, 'user_id' => $trainee->id, 'sent_by' => $admin->id,
            'sent_at' => now(), 'status' => 'sent',
        ]);
    }

    public function test_admin_sees_everyone_in_the_window_and_a_director_only_his_structure(): void
    {
        $admin = $this->user('AcademyDirector');
        $tdX = $this->user('TeamDirector');
        $tdY = $this->user('TeamDirector');

        $t1 = $this->trainee($tdX, 10, 'Sara Teixeira');
        $t2 = $this->trainee($tdY, 25, 'Bruno Lima');
        $this->trainee($tdY, 40, 'Fora da Janela');

        $group = $this->group($admin, 'post_training_call_due');
        $this->assertNotNull($group);
        $this->assertSame(2, $group->count);
        $this->assertEqualsCanonicalizing([$t1->id, $t2->id], array_map(fn ($i) => $i->subjectId, $group->items));
        $sara = collect($group->items)->firstWhere('subjectId', $t1->id);
        $this->assertSame('Sara Teixeira · chamada dos 30 dias', $sara->title);
        $this->assertSame('Faltam 20 dias para fechar a janela.', $sara->subtitle);
        $this->assertSame('Marcar', $sara->actionLabel);
        $this->assertSame(route('post-training-followup.record.create'), $sara->url);

        $groupY = $this->group($tdY, 'post_training_call_due');
        $this->assertSame([$t2->id], array_map(fn ($i) => $i->subjectId, $groupY->items), 'O DE Y não vê a T1 do DE X.');
        $this->assertSame(route('post-training-followup.index'), $groupY->items[0]->url);

        $this->assertNoItem($this->user('Consultant'), 'post_training_call_due');
        $this->assertNoItem($this->user('FinancialDirector'), 'post_training_call_due');
    }

    public function test_a_submission_removes_the_person(): void
    {
        $admin = $this->user('AcademyDirector');
        $td = $this->user('TeamDirector');
        $t1 = $this->trainee($td, 10, 'Sara Teixeira');

        $this->assertSame(1, $this->group($admin, 'post_training_call_due')?->count);
        $this->submissionFor($t1, $admin);
        $this->assertNoItem($admin, 'post_training_call_due', 'O formulário já foi enviado.');
        $this->assertNoItem($td, 'post_training_call_due');
    }
}

<?php

namespace App\Services\NeedsYou\Providers;

use App\Models\AcademyTrainee;
use App\Models\PostTrainingFormSubmission;
use App\Models\User;
use App\Services\NeedsYou\NeedsYouGroup;
use App\Services\NeedsYou\NeedsYouItem;
use App\Support\PostTrainingFollowupAccess;

/**
 * #15 «{nome} · chamada dos 30 dias» → Marcar (administração da pós-formação:
 * toda a gente; superiores comerciais: só a sua estrutura). Pessoas dos papéis
 * acompanhados cujo training_end_date está na janela dos 30 dias
 * (PostTrainingFollowupController::index) e sem submissão de formulário.
 *
 * v1 (PR-1): o botão do administrador abre o registo da chamada; o do
 * superior abre a lista. «Marcar» a criar uma tarefa de chamada é o PR-2.
 */
final class PostTrainingCallDueProvider extends AbstractProvider
{
    public function key(): string
    {
        return 'post_training_call_due';
    }

    public function label(): string
    {
        return 'Chamadas dos 30 dias por fazer';
    }

    public function priority(): int
    {
        return 45;
    }

    public function appliesTo(User $user): bool
    {
        return PostTrainingFollowupAccess::allows($user);
    }

    public function collect(User $user, int $limit): NeedsYouGroup
    {
        $subordinates = PostTrainingFollowupAccess::subordinateIds($user);
        if ($subordinates === []) {
            return $this->empty();
        }

        $today = $this->now()->startOfDay();
        $windowStart = $today->copy()->subDays(PostTrainingFollowupAccess::WINDOW_DAYS);

        $endDate = AcademyTrainee::query()
            ->select('training_end_date')
            ->whereColumn('academy_trainees.user_id', 'users.id')
            ->orderByDesc('academy_trainees.id')
            ->limit(1);

        $query = User::query()
            ->whereHas('roles', fn ($q) => $q->whereIn('name', PostTrainingFollowupAccess::FOLLOWED_ROLES))
            ->whereHas('academyTrainee', function ($q) use ($today, $windowStart) {
                $q->whereNotNull('training_end_date')
                    ->where('training_end_date', '<=', $today->toDateString())
                    ->where('training_end_date', '>=', $windowStart->toDateString());
            })
            ->whereNotIn('users.id', PostTrainingFormSubmission::query()->select('user_id'));

        if ($subordinates !== null) {
            $query->whereIn('users.id', $subordinates);
        }

        $count = (int) (clone $query)->count();
        if ($count < 1) {
            return $this->empty();
        }

        $rows = $query->select(['users.id', 'users.name'])
            ->selectSub($endDate, 'training_end_date')
            ->orderBy('training_end_date')->orderBy('users.id')
            ->limit($limit)
            ->get();

        $admin = PostTrainingFollowupAccess::administers($user);
        $url = $admin ? route('post-training-followup.record.create') : route('post-training-followup.index');

        $items = $rows->map(function ($person) use ($url, $today) {
            $end = $this->carbon($person->training_end_date);
            $left = $end === null ? 0 : max(0, PostTrainingFollowupAccess::WINDOW_DAYS - (int) $end->startOfDay()->diffInDays($today));

            return new NeedsYouItem(
                key: $this->key(),
                title: $person->name . ' · chamada dos 30 dias',
                subtitle: $left < 1 ? 'A janela fecha hoje.' : 'Faltam ' . $this->plural($left, 'dia', 'dias') . ' para fechar a janela.',
                actionLabel: 'Marcar',
                url: $url,
                dueAt: $end?->copy()->addDays(PostTrainingFollowupAccess::WINDOW_DAYS),
                severity: $left <= 5 ? NeedsYouItem::SEVERITY_LATE : NeedsYouItem::SEVERITY_NORMAL,
                subjectType: 'person',
                subjectId: (int) $person->id,
            );
        })->all();

        return $this->group($count, $items, route('post-training-followup.index'));
    }
}

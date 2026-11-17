<?php

namespace App\Services\NeedsYou\Providers;

use App\Http\Controllers\LeadController;
use App\Models\User;
use App\Services\NeedsYou\NeedsYouGroup;
use App\Services\NeedsYou\NeedsYouItem;
use App\Services\NeedsYou\Support\Thresholds;
use App\Support\HomepageNavigationAccess;

/**
 * #2 «{nome} · lead nova no centro» → Apanhar (quem tem o Centro de Leads e
 * NÃO distribui; quem distribui recebe #3). As leads do centro e as de
 * ninguém, abertas, da mais antiga para a mais recente. As leads sem dono são
 * visíveis a toda a gente menos ao Formando (Lead::visibleTo). Sem zona: não existe campo.
 */
final class LeadInCentreProvider extends AbstractProvider
{
    public function key(): string
    {
        return 'lead_in_centre';
    }

    public function label(): string
    {
        return 'Leads novas no centro';
    }

    public function priority(): int
    {
        return 20;
    }

    public function appliesTo(User $user): bool
    {
        return HomepageNavigationAccess::leadCentre($user) && ! LeadController::distributes($user);
    }

    public function collect(User $user, int $limit): NeedsYouGroup
    {
        // LF-100640: o mesmo âmbito que a lista de leads (o Formando não vê nenhuma
        // lead real, mesmo acumulado com outro papel). Uma só query a mais, não por item.
        $query = LeadsUnowned24hProvider::unownedQuery()->visibleTo($user);
        $count = (int) (clone $query)->count();
        if ($count < 1) {
            return $this->empty();
        }

        $rows = $query->orderByRaw('COALESCE(leads.resgatada_at, leads.created_at) asc')
            ->orderBy('leads.id')
            ->limit($limit)
            ->get(['leads.id', 'leads.name', 'leads.interest', 'leads.resgatada_at', 'leads.created_at']);

        $items = $rows->map(function ($lead) {
            $since = $lead->resgatada_at ?? $lead->created_at;
            $hours = $this->hoursSince($since);
            $waiting = $hours < 1 ? 'acabou de chegar' : 'ninguém a apanhou há ' . $hours . ' h';
            $interest = trim((string) $lead->interest) !== '' ? LeadController::interestLabel($lead->interest) . ' · ' : '';

            return new NeedsYouItem(
                key: $this->key(),
                title: $lead->name . ' · lead nova no centro',
                subtitle: $interest . $waiting,
                actionLabel: 'Apanhar',
                url: route('leads.show', $lead->id),
                dueAt: $this->carbon($since),
                severity: $hours >= Thresholds::LEAD_UNOWNED_HOURS ? NeedsYouItem::SEVERITY_LATE : NeedsYouItem::SEVERITY_NORMAL,
                subjectType: 'lead',
                subjectId: (int) $lead->id,
            );
        })->all();

        return $this->group($count, $items, route('leads.index', ['origin' => 'centro_lf']));
    }
}

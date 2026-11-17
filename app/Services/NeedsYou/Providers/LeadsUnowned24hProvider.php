<?php

namespace App\Services\NeedsYou\Providers;

use App\Http\Controllers\LeadController;
use App\Models\Lead;
use App\Models\User;
use App\Services\NeedsYou\NeedsYouGroup;
use App\Services\NeedsYou\NeedsYouItem;
use App\Services\NeedsYou\Support\Thresholds;
use Illuminate\Database\Eloquent\Builder;

/**
 * #3 «{N} leads sem dono há mais de 24 h» (quem distribui leads). As leads do
 * centro (scopeAvailableInPool) e as de ninguém (scopeUnowned), abertas, com
 * idade COALESCE(resgatada_at, created_at) acima de Thresholds::LEAD_UNOWNED_HOURS.
 * As leads sem dono são visíveis a toda a gente (Lead::visibleTo), por isso não
 * há recorte por estrutura.
 */
final class LeadsUnowned24hProvider extends AbstractProvider
{
    public function key(): string
    {
        return 'leads_unowned_24h';
    }

    public function label(): string
    {
        return 'Leads sem dono há mais de 24 h';
    }

    public function priority(): int
    {
        return 10;
    }

    public function mode(): string
    {
        return self::MODE_AGGREGATE;
    }

    public function appliesTo(User $user): bool
    {
        return LeadController::distributes($user);
    }

    /** As leads que ninguém apanhou (partilhado com #2). */
    public static function unownedQuery(): Builder
    {
        return Lead::query()->open()
            ->where(fn ($q) => $q->availableInPool()->orWhere(fn ($r) => $r->unowned()));
    }

    public function collect(User $user, int $limit): NeedsYouGroup
    {
        $cutoff = $this->now()->subHours(Thresholds::LEAD_UNOWNED_HOURS)->utc();
        $count = (int) self::unownedQuery()
            ->whereRaw('COALESCE(leads.resgatada_at, leads.created_at) < ?', [$cutoff->toDateTimeString()])
            ->count();

        if ($count < 1) {
            return $this->empty();
        }

        return $this->single(new NeedsYouItem(
            key: $this->key(),
            title: $this->plural($count, 'lead sem dono', 'leads sem dono') . ' há mais de ' . Thresholds::LEAD_UNOWNED_HOURS . ' h',
            subtitle: 'Ninguém as apanhou no centro.',
            actionLabel: 'Distribuir',
            url: route('leads.index', ['origin' => 'centro_lf']),
            severity: NeedsYouItem::SEVERITY_LATE,
            subjectType: 'lead_pool',
            subjectId: 0,
        ), $count);
    }
}

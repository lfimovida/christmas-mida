<?php

namespace Database\Factories;

use App\Models\BusinessSector;
use App\Models\Proposal;
use App\Models\ProposalStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Proposal::factory() — the piece that was missing from database/factories/.
 *
 * Its absence was not cosmetic: four ProcessReassignmentTest tests errored with
 * `Class "Database\Factories\ProposalFactory" not found` BEFORE reaching a
 * single assertion, so the authorisation check in
 * test_consultant_cannot_access_reassignment_api (assertForbidden) had never
 * once executed (LF-100136 / LF-100150).
 *
 * Two foreign keys make this less trivial than the usual factory:
 * proposals.business_sector_id and proposals.proposal_status_id are both NOT
 * NULL and both constrained. A test that only cares about "a proposal in sector
 * 2" should not have to hand-seed a sector and a status first, so the factory
 * materialises whatever the chosen sector needs — honouring the id the caller
 * passed in, since the sector id IS the meaning here (1 = Seguros,
 * 2 = Financiamentos) and the rest of the suite hard-codes those two ids.
 */
class ProposalFactory extends Factory
{
    protected $model = Proposal::class;

    /** Insurance = 1, Financiamentos (crédito) = 2 — the ids the app assumes. */
    private const SECTOR_NAMES = [
        1 => ['name' => 'Seguros', 'slug' => 'insurances'],
        2 => ['name' => 'Financiamentos', 'slug' => 'fundings'],
    ];

    public function definition(): array
    {
        return [
            'business_sector_id' => 2,

            // Resolved after business_sector_id so it follows the caller's
            // override: a status belonging to another sector would be a
            // nonsense row that the sector-scoped queries then filter out.
            'proposal_status_id' => fn (array $attributes) => self::ensureStatus(
                (int) ($attributes['business_sector_id'] ?? 2)
            ),

            'creator_id' => User::factory(),
            'stage'      => 'Novo',
            'priority'   => 'media',
        ];
    }

    /** A credit process (sector 2) — the funnel most of the suite exercises. */
    public function credit(): static
    {
        return $this->state(fn () => ['business_sector_id' => 2]);
    }

    /** An insurance proposal (sector 1). */
    public function insurance(): static
    {
        return $this->state(fn () => ['business_sector_id' => 1]);
    }

    /** Hand the process to a Gestor(a) de Crédito (LF-148 assignment model). */
    public function managedBy(User $creditManager): static
    {
        return $this->state(fn () => ['credit_manager_id' => $creditManager->id]);
    }

    public function stage(string $stage): static
    {
        return $this->state(fn () => ['stage' => $stage]);
    }

    /**
     * Make sure the sector row exists under the id the caller asked for.
     * firstOrCreate on the id (not the slug) because the id is what the
     * application code compares against.
     */
    private static function ensureSector(int $sectorId): int
    {
        $meta = self::SECTOR_NAMES[$sectorId] ?? [
            'name' => 'Setor ' . $sectorId,
            'slug' => 'setor-' . $sectorId,
        ];

        BusinessSector::firstOrCreate(['id' => $sectorId], $meta);

        return $sectorId;
    }

    /**
     * Reuse a status of that sector if the test already seeded one (so a
     * factory-made proposal lands in the same bucket as a hand-made one) and
     * only create the fallback when there is none.
     */
    private static function ensureStatus(int $sectorId): int
    {
        self::ensureSector($sectorId);

        $existing = ProposalStatus::where('business_sector_id', $sectorId)->orderBy('id')->first();
        if ($existing) {
            return $existing->id;
        }

        $slug = $sectorId === 2 ? 'funding-pending-validation' : 'insurance-pending-validation';

        $status = new ProposalStatus();
        $status->forceFill([
            'slug'               => $slug,
            'name'               => 'Pendente de Validação',
            'business_sector_id' => $sectorId,
        ])->save();

        return $status->id;
    }
}

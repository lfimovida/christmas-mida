<?php

namespace Tests\Feature\NeedsYou;

use App\Models\AccountHolder;
use App\Models\BusinessSector;
use App\Models\Document;
use App\Models\FundingProposal;
use App\Models\FundingRequiredDocument;
use App\Models\Proposal;
use App\Models\User;
use App\Services\NeedsYou\NeedsYouGroup;
use App\Services\NeedsYou\NeedsYouResult;
use App\Services\NeedsYou\NeedsYouService;
use App\Services\NeedsYou\Support\CreditSide;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * LF-1710 — o que todos os testes do motor «Precisa de ti» montam: os papéis,
 * os dois setores, a flag ligada, e atalhos para criar processos com titular.
 *
 * Cada teste de fornecedor tem um utilizador que NÃO pode ver o item: sem essa
 * segunda pessoa, as asserções passavam com o recorte apagado.
 */
abstract class NeedsYouTestCase extends TestCase
{
    use RefreshDatabase;

    public const ROLES = [
        'CEO', 'SuperAdmin', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector', 'Coordinator',
        'NationalCoordinator', 'NorthCoordinator', 'SouthCoordinator', 'OperationsDirector',
        'FinancialDirector', 'AdministrativeCoordinator', 'MarketingDirector', 'CreditManager',
        'CreditTeamManager', 'AcademyDirector', 'Trainer', 'Trainee', 'Inactive', 'RealEstateAgent',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::ROLES as $role) {
            Role::findOrCreate($role, 'web');
        }
        BusinessSector::firstOrCreate(['id' => 1], ['name' => 'Seguros', 'slug' => 'insurances']);
        BusinessSector::firstOrCreate(['id' => 2], ['name' => 'Financiamentos', 'slug' => 'fundings']);

        config(['features.needs_you' => true]);
        CreditSide::forgetMemo();
    }

    protected function user(string $role, array $attributes = []): User
    {
        $user = User::factory()->create(array_merge(['can_access_insurance' => true], $attributes));
        $user->assignRole($role);

        return $user->fresh();
    }

    protected function service(): NeedsYouService
    {
        return app(NeedsYouService::class);
    }

    protected function needsYou(User $user, ?array $only = null): NeedsYouResult
    {
        return $this->service()->for($user, $only);
    }

    /** @return list<string> */
    protected function keys(User $user): array
    {
        return $this->needsYou($user)->keys();
    }

    protected function group(User $user, string $key): ?NeedsYouGroup
    {
        return $this->needsYou($user, [$key])->group($key);
    }

    protected function assertNoItem(User $user, string $key, string $because = ''): void
    {
        $this->assertNull($this->group($user, $key), trim("{$key} devia estar ausente. {$because}"));
    }

    /** Um processo de crédito, com 1.º titular quando $holder é dado. */
    protected function creditProcess(array $attributes = [], ?string $holder = null): Proposal
    {
        $proposal = Proposal::factory()->credit()->create($attributes);
        if ($holder !== null) {
            $this->holder($proposal, $holder);
        }

        return $proposal->fresh();
    }

    protected function holder(Proposal $proposal, string $name, bool $first = true, ?string $financingType = null, ?string $company = null): AccountHolder
    {
        $details = FundingProposal::firstOrCreate(
            ['proposal_id' => $proposal->id],
            ['requested_capital' => 150000, 'financing_type' => $financingType]
        );
        if ($company !== null) {
            $details->forceFill(['financing_type' => $financingType, 'company_name' => $company])->save();
        }

        return AccountHolder::forceCreate([
            'funding_proposal_id' => $details->id,
            'name' => $name,
            'birth_date' => '1980-01-01',
            'email' => 'titular' . $proposal->id . '@invalid.example',
            'phone_number' => '910000000',
            'first_holder' => $first,
        ]);
    }

    /** Um documento de slot por validar (ou do imóvel, que não conta). */
    protected function pendingDocument(Proposal $proposal, bool $propertySlot = false): Document
    {
        $slot = FundingRequiredDocument::firstOrCreate(
            ['financing_type' => $propertySlot ? FundingRequiredDocument::PROPERTY_LIST_TYPE : 'Nova Aquisição', 'title' => $propertySlot ? 'Caderneta predial' : 'Recibo de vencimento'],
            ['order' => 1, 'is_required' => true, 'is_per_holder' => ! $propertySlot, 'kind' => $propertySlot ? FundingRequiredDocument::KIND_PROPERTY : 'analise']
        );

        return Document::create([
            'proposal_id' => $proposal->id,
            'funding_required_document_id' => $slot->id,
            'review_status' => 'pending',
            'name' => 'documento.pdf',
        ]);
    }

    /** Escreve colunas sem passar pelos hooks do modelo (como um UPDATE à mão em produção). */
    protected function rawUpdate(string $table, int $id, array $values): void
    {
        DB::table($table)->where('id', $id)->update($values);
    }

    protected function countQueries(callable $run): int
    {
        $n = 0;
        DB::listen(function () use (&$n): void {
            $n++;
        });
        $run();

        // Não há DB::forgetListeners: cada chamada regista o seu closure com o
        // seu contador, e os anteriores continuam a contar para variáveis que
        // já ninguém lê.
        return $n;
    }
}

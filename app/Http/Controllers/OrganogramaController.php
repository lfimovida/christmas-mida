<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\OrganogramaAccess;
use App\Support\VisibilityScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class OrganogramaController extends Controller
{
    /**
     * Roles allowed to restructure the hierarchy (drag & drop supervisor changes).
     * Kept consistent with staff management: the roles that can edit ANY user's
     * supervisor there (i.e. the staff.access roles without team-scoping). The
     * organograma drag reparents globally, so the two team-scoped roles
     * (TeamDirector / JuniorDistrictDirector) are intentionally excluded.
     */
    private const EDIT_ROLES = [
        'CEO',
        'OperationsDirector',
        'NationalCoordinator',
        'AdministrativeCoordinator',
        'FinancialDirector',
    ];

    public function index()
    {
        // LF-100195 — só os papéis que gerem a equipa leem o organograma. A
        // lista é a de OrganogramaAccess, a mesma que desenha o cartão
        // (routeAccess.organograma) e o mapa da Mida. 404, como as outras
        // páginas que um papel não tem (ProcessManagementController).
        abort_unless(OrganogramaAccess::allows(Auth::user()), 404);

        // LF-100309 / LF-100323 — o DE, o DDJ, o Consultor e o Formando (por
        // omissão) só veem a própria estrutura e o superior direto. Decidido
        // pela definição de backoffice, não aqui.
        // LF-100195 (revisão): só um papel que lê o organograma alarga o
        // âmbito — um Consultor que também seja Super Gestor de Crédito não
        // passa a ver a rede (o mesmo cuidado dos candidatos, revisão #384).
        $ownStructure = VisibilityScope::restrictsToOwnStructure(Auth::user(), OrganogramaAccess::roles());

        $data = $ownStructure
            ? $this->buildOwnStructureTree(Auth::user())
            : $this->buildTree();

        return Inertia::render('Organograma/Index', [
            'tree' => $data['tree'],
            'unlinked' => $data['unlinked'],
            'scope' => $ownStructure ? VisibilityScope::OWN_STRUCTURE : VisibilityScope::WHOLE_NETWORK,
            'canEdit' => in_array(Auth::user()->getRoleNames()->first(), self::EDIT_ROLES),
        ]);
    }

    /**
     * Reassign a user's supervisor (drag & drop). CEO/SuperAdmin only.
     * Guards against self-assignment and cycles (a supervisor cannot be moved
     * under one of its own subordinates).
     */
    public function updateSupervisor(Request $request, User $user)
    {
        $role = Auth::user()->getRoleNames()->first();
        if (!in_array($role, self::EDIT_ROLES)) {
            abort(403, 'Apenas o CEO ou Super Admin podem reestruturar a hierarquia.');
        }

        $validated = $request->validate([
            'supervisor_id' => ['required', 'integer', 'exists:users,id'],
        ]);
        $newSupervisorId = (int) $validated['supervisor_id'];

        // LF-1380 (revisão) — quem a definição «âmbito de visibilidade por
        // cargo» restringe à própria estrutura (hoje, entre os EDIT_ROLES, só o
        // Diretor de Operações pode estar nesse caso) só reestrutura DENTRO da
        // estrutura que o organograma lhe mostra: a pessoa movida e o novo
        // superior têm de ser ele próprio ou alguém abaixo dele. Sem isto podia
        // puxar para baixo de si um DE de outra estrutura por um PATCH à mão e
        // desfazer a restrição que o limita — esconder o nó não é recusar.
        $viewer = Auth::user();
        if (VisibilityScope::restrictsToOwnStructure($viewer, OrganogramaAccess::roles())) {
            $allowed = $this->collectDescendantIds($viewer->id);
            $allowed[] = $viewer->id;

            if (!in_array($user->id, $allowed, true) || !in_array($newSupervisorId, $allowed, true)) {
                abort(403, 'Só pode reestruturar a sua própria estrutura.');
            }
        }

        // LF-1506 (revisão) — o Coordenador Nacional muda cargos só na sua rede
        // (StaffController). Sem isto, puxava qualquer pessoa para baixo de si
        // e a «rede» deixava de ser um limite. Só reestrutura dentro da sua
        // subárvore, e liga a ela quem não tem supervisor (a lista «Sem
        // supervisor»), desde que essa pessoa tenha um cargo abaixo do dele:
        // nunca o CEO nem outra raiz de nível igual ou acima.
        if ($viewer->hasRole('NationalCoordinator') && !$viewer->hasAnyRole(['CEO', 'SuperAdmin'])) {
            $network = $this->collectDescendantIds($viewer->id);
            $movedIsOrphan = $user->supervisor_id === null;
            // Nível pelo cargo mais alto de cada um (StaffController::highestRank).
            $viewerRank = StaffController::highestRank($viewer);
            $movedRank = StaffController::highestRank($user);

            $movedInReach = (in_array($user->id, $network, true) || $movedIsOrphan) && $movedRank > $viewerRank;
            $targetInReach = $newSupervisorId === $viewer->id || in_array($newSupervisorId, $network, true);

            if (!$movedInReach || !$targetInReach) {
                abort(403, 'Só pode reestruturar a sua própria rede.');
            }
        }

        if ($newSupervisorId === $user->id) {
            return back()->withErrors(['supervisor_id' => 'Um utilizador não pode ser supervisor de si próprio.']);
        }

        // Prevent cycles: the new supervisor cannot sit inside the user's own subtree.
        if (in_array($newSupervisorId, $this->collectDescendantIds($user->id), true)) {
            return back()->withErrors(['supervisor_id' => 'Não é possível: criaria um ciclo na hierarquia.']);
        }

        $user->supervisor_id = $newSupervisorId;
        $user->save();

        return back()->with('success', 'Supervisor atualizado com sucesso.');
    }

    /**
     * All user IDs that descend (directly or indirectly) from the given user.
     */
    private function collectDescendantIds(int $rootId): array
    {
        $childrenByParent = [];
        foreach (User::select('id', 'supervisor_id')->get() as $u) {
            $childrenByParent[$u->supervisor_id][] = $u->id;
        }

        $descendants = [];
        $stack = [$rootId];
        while ($stack) {
            $current = array_pop($stack);
            foreach ($childrenByParent[$current] ?? [] as $childId) {
                if (!in_array($childId, $descendants, true)) {
                    $descendants[] = $childId;
                    $stack[] = $childId;
                }
            }
        }

        return $descendants;
    }

    /** Os utilizadores que o organograma desenha: todos menos os inativos. */
    private function activeUsers()
    {
        return User::with('roles')
            ->whereDoesntHave('roles', fn($q) => $q->where('name', 'Inactive'))
            ->get();
    }

    private function node(User $u): array
    {
        return [
            'id' => $u->id,
            'name' => $u->name,
            'role' => $u->getRoleNames()->first() ?? 'N/A',
            'agent_code' => $u->agent_code,
            'photo' => $u->photo,
            'supervisor_id' => $u->supervisor_id,
            'children' => [],
        ];
    }

    /**
     * LF-100309 — o organograma de quem vê só a própria estrutura: o superior
     * direto no topo, o próprio por baixo dele e toda a sua subárvore
     * (`supervisor_id`). Os colegas do mesmo nível (os outros subordinados do
     * superior) e o resto da rede não entram, nem a lista «sem supervisor».
     *
     * A subárvore é percorrida com um conjunto de «já vistos»: `supervisor_id`
     * pode ter ciclos, e um ciclo não pode pendurar o pedido nem duplicar
     * pessoas (o mesmo cuidado de DashboardController::subtreeByRoot()).
     */
    private function buildOwnStructureTree(User $viewer): array
    {
        $users = $this->activeUsers()->keyBy('id');

        if (!$users->has($viewer->id)) {
            return ['tree' => [], 'unlinked' => []];
        }

        // LF-100323 — o pai de cada pessoa é o primeiro superior ATIVO acima
        // dela: um supervisor inativo não desenha caixa, mas a pessoa ativa por
        // baixo dele continua na estrutura de quem está acima (antes o ramo
        // era cortado e ela desaparecia do organograma restrito).
        $parentOf = $this->activeParents($users);

        $childrenOf = [];
        foreach ($parentOf as $id => $parentId) {
            if ($parentId !== null) {
                $childrenOf[$parentId][] = $id;
            }
        }

        $seen = [];
        $build = function (int $id) use (&$build, &$seen, $users, $childrenOf): array {
            $seen[$id] = true;
            $node = $this->node($users[$id]);
            foreach ($childrenOf[$id] ?? [] as $childId) {
                if (!isset($seen[$childId])) {
                    $node['children'][] = $build($childId);
                }
            }

            return $node;
        };

        $viewerNode = $build($viewer->id);

        $supervisorId = $parentOf[$viewer->id] ?? null;
        if ($supervisorId && !isset($seen[$supervisorId])) {
            $root = $this->node($users[$supervisorId]);
            $root['children'][] = $viewerNode;
        } else {
            $root = $viewerNode;
        }

        $tree = [$root];
        $this->sortChildren($tree);

        return ['tree' => $tree, 'unlinked' => []];
    }

    /**
     * LF-100323 — para cada utilizador ativo, o primeiro superior ativo na
     * cadeia de `supervisor_id`, saltando os inativos (e quem já não existe).
     * null quando não há nenhum. A subida guarda os já visitados: um ciclo só
     * de inativos não pode pendurar o pedido.
     *
     * @return array<int, int|null>
     */
    private function activeParents($activeUsers): array
    {
        $supervisorOf = User::query()->pluck('supervisor_id', 'id')->all();

        $parentOf = [];
        foreach ($activeUsers as $u) {
            $visited = [$u->id => true];
            $current = $u->supervisor_id;
            $parent = null;
            while ($current && !isset($visited[$current])) {
                if ($activeUsers->has($current)) {
                    $parent = (int) $current;
                    break;
                }
                $visited[$current] = true;
                $current = $supervisorOf[$current] ?? null;
            }
            $parentOf[$u->id] = $parent;
        }

        return $parentOf;
    }

    private function buildTree()
    {
        $users = $this->activeUsers();

        $mapped = [];
        foreach ($users as $u) {
            $mapped[$u->id] = $this->node($u);
        }

        // Build parent-child relationships
        $roots = [];
        $linked = [];
        foreach ($mapped as $id => &$node) {
            if ($node['supervisor_id'] && isset($mapped[$node['supervisor_id']])) {
                $mapped[$node['supervisor_id']]['children'][] = &$node;
                $linked[$id] = true;
            }
        }
        unset($node);

        // Mark nodes that have children as linked too
        foreach ($mapped as $id => &$node) {
            if (!empty($node['children'])) {
                $linked[$id] = true;
            }
        }
        unset($node);

        // Roots = linked users whose supervisor is not in the set (or null)
        // These are the top of the hierarchy chains
        foreach ($mapped as $id => $node) {
            if (isset($linked[$id]) && (!$node['supervisor_id'] || !isset($mapped[$node['supervisor_id']]))) {
                $roots[] = $mapped[$id];
            }
        }

        // Unlinked = users not part of any hierarchy chain
        $unlinked = [];
        foreach ($mapped as $id => $node) {
            if (!isset($linked[$id])) {
                $unlinked[] = [
                    'id' => $node['id'],
                    'name' => $node['name'],
                    'role' => $node['role'],
                    'agent_code' => $node['agent_code'],
                ];
            }
        }

        $this->sortChildren($roots);
        usort($unlinked, fn($a, $b) => strcmp($a['name'], $b['name']));

        return [
            'tree' => array_values($roots),
            'unlinked' => $unlinked,
        ];
    }

    private function sortChildren(array &$nodes)
    {
        // Sort by role priority first, then name
        $rolePriority = [
            'CEO' => 0, 'OperationsDirector' => 1, 'FinancialDirector' => 2,
            'NationalCoordinator' => 3, 'Coordinator' => 4,
            'JuniorDistrictDirector' => 5, 'TeamDirector' => 6,
            'Consultant' => 7, 'Trainee' => 8,
        ];
        usort($nodes, function($a, $b) use ($rolePriority) {
            $pa = $rolePriority[$a['role']] ?? 9;
            $pb = $rolePriority[$b['role']] ?? 9;
            return $pa !== $pb ? $pa - $pb : strcmp($a['name'], $b['name']);
        });
        foreach ($nodes as &$node) {
            if (!empty($node['children'])) {
                $this->sortChildren($node['children']);
            }
        }
    }
}

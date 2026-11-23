<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\OrganogramaAccess;
use App\Support\SupervisionHistory;
use App\Support\VisibilityScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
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
    private const EDIT_ROLES = OrganogramaAccess::EDIT_ROLES;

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
        $this->assertCanRestructure();

        $validated = $request->validate([
            'supervisor_id' => ['required', 'integer', 'exists:users,id'],
        ]);
        $newSupervisorId = (int) $validated['supervisor_id'];

        $refusal = $this->moveRefusal(Auth::user(), $user, $newSupervisorId);
        if ($refusal !== null) {
            [$status, $message] = $refusal;
            if ($status === 403) {
                abort(403, $message);
            }

            return back()->withErrors(['supervisor_id' => $message]);
        }

        // LF-1394 — com a linha em `supervisions`, como a ficha: sem ela a
        // ProductionStructure continuava a pôr a pessoa no superior antigo.
        SupervisionHistory::assign($user, $newSupervisorId);

        return back()->with('success', 'Supervisor atualizado com sucesso.');
    }

    /**
     * LF-1394 — mover várias pessoas (uma equipa inteira, por exemplo) para o
     * mesmo superior. Cada pessoa passa pelas MESMAS regras do arrastar de uma
     * só (moveRefusal) e cada uma leva o seu ramo, como no arrastar.
     *
     * Tudo ou nada: valida o lote inteiro antes de escrever (o DEV tem tabelas
     * MyISAM, onde a transação não desfaz) e só depois grava, numa transação.
     * `dry_run` devolve o relatório sem gravar (o ecrã mostra-o para
     * confirmar). JSON { message, rows: [{id, name, ok, error, changes}] };
     * 422 quando alguma linha falha, sem nada gravado.
     */
    public function bulkUpdateSupervisor(Request $request)
    {
        $this->assertCanRestructure();

        $validated = $request->validate([
            'user_ids' => ['required', 'array', 'min:1', 'max:' . StaffController::BULK_MAX],
            'user_ids.*' => ['required', 'integer', 'distinct'],
            'supervisor_id' => ['required', 'integer', 'exists:users,id'],
            'dry_run' => ['sometimes', 'boolean'],
        ]);
        $newSupervisorId = (int) $validated['supervisor_id'];
        $ids = array_map('intval', $validated['user_ids']);
        $viewer = Auth::user();

        if (in_array($newSupervisorId, $ids, true)) {
            throw ValidationException::withMessages([
                'supervisor_id' => 'O supervisor novo não pode estar entre as pessoas selecionadas.',
            ]);
        }

        $newSupervisor = User::find($newSupervisorId);
        $users = User::with('supervisor')->whereIn('id', $ids)->get()->keyBy('id');
        $ownStructure = VisibilityScope::restrictsToOwnStructure($viewer, OrganogramaAccess::roles());
        $visible = $ownStructure ? array_merge($this->collectDescendantIds($viewer->id), [$viewer->id]) : null;

        $rows = [];
        foreach ($ids as $id) {
            $user = $users->get($id);
            $row = ['id' => $id, 'name' => null, 'ok' => true, 'error' => null, 'changes' => [], 'warnings' => []];

            // Sem IDOR: quem não existe e quem está fora da estrutura que este
            // papel vê recebem a mesma frase, sem o nome.
            if (!$user || ($visible !== null && !in_array($id, $visible, true))) {
                $rows[] = ['ok' => false, 'error' => self::OUT_OF_REACH] + $row;
                continue;
            }
            $row['name'] = $user->name;

            $refusal = $this->moveRefusal($viewer, $user, $newSupervisorId);
            if ($refusal !== null) {
                $rows[] = ['ok' => false, 'error' => $refusal[1]] + $row;
                continue;
            }

            if ((int) $user->supervisor_id === $newSupervisorId) {
                $row['warnings'][] = 'Sem alterações: já está com este supervisor.';
            } else {
                $row['changes'][] = sprintf(
                    'Supervisor: %s → %s',
                    $user->supervisor?->name ?? 'Sem supervisor',
                    $newSupervisor->name
                );
            }

            $rows[] = $row;
        }

        $failed = collect($rows)->where('ok', false)->count();
        if ($failed > 0) {
            return response()->json([
                'message' => $failed === 1
                    ? '1 pessoa não pode ser movida. Nada foi gravado.'
                    : sprintf('%d pessoas não podem ser movidas. Nada foi gravado.', $failed),
                'rows' => $rows,
            ], 422);
        }

        $toMove = collect($rows)->filter(fn ($r) => $r['changes'] !== [])->pluck('id')->all();

        if ($request->boolean('dry_run')) {
            return response()->json([
                'message' => sprintf('%d de %d pessoas vão mudar de supervisor.', count($toMove), count($rows)),
                'rows' => $rows,
            ]);
        }

        DB::transaction(function () use ($toMove, $newSupervisorId) {
            foreach ($toMove as $id) {
                SupervisionHistory::assign(User::findOrFail($id), $newSupervisorId);
            }
        });

        Log::info('LF-1394: organograma, mudança de supervisor em massa', [
            'by' => $viewer->id,
            'user_ids' => $toMove,
            'supervisor_id' => $newSupervisorId,
        ]);

        return response()->json([
            'message' => count($toMove) === 1
                ? '1 pessoa mudou de supervisor.'
                : sprintf('%d pessoas mudaram de supervisor.', count($toMove)),
            'rows' => $rows,
        ]);
    }

    private const OUT_OF_REACH = 'Pessoa não encontrada ou fora do seu alcance.';

    private function assertCanRestructure(): void
    {
        $role = Auth::user()->getRoleNames()->first();
        if (!in_array($role, self::EDIT_ROLES)) {
            abort(403, 'Apenas o CEO ou Super Admin podem reestruturar a hierarquia.');
        }
    }

    /**
     * Porque é que $viewer NÃO pode pôr $user debaixo de $newSupervisorId:
     * [403, frase] para o que é de permissão, [422, frase] para o que é de
     * dados (ele próprio, ciclo). null quando pode. É a regra do arrastar de
     * uma pessoa; o lote chama-a pessoa a pessoa.
     *
     * @return array{0:int,1:string}|null
     */
    private function moveRefusal(User $viewer, User $user, int $newSupervisorId): ?array
    {
        // LF-1380 (revisão) — quem a definição «âmbito de visibilidade por
        // cargo» restringe à própria estrutura (hoje, entre os EDIT_ROLES, só o
        // Diretor de Operações pode estar nesse caso) só reestrutura DENTRO da
        // estrutura que o organograma lhe mostra: a pessoa movida e o novo
        // superior têm de ser ele próprio ou alguém abaixo dele. Sem isto podia
        // puxar para baixo de si um DE de outra estrutura por um PATCH à mão e
        // desfazer a restrição que o limita — esconder o nó não é recusar.
        if (VisibilityScope::restrictsToOwnStructure($viewer, OrganogramaAccess::roles())) {
            $allowed = $this->collectDescendantIds($viewer->id);
            $allowed[] = $viewer->id;

            if (!in_array($user->id, $allowed, true) || !in_array($newSupervisorId, $allowed, true)) {
                return [403, 'Só pode reestruturar a sua própria estrutura.'];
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
                return [403, 'Só pode reestruturar a sua própria rede.'];
            }
        }

        if ($newSupervisorId === $user->id) {
            return [422, 'Um utilizador não pode ser supervisor de si próprio.'];
        }

        // Prevent cycles: the new supervisor cannot sit inside the user's own subtree.
        if (in_array($newSupervisorId, $this->collectDescendantIds($user->id), true)) {
            return [422, 'Não é possível: criaria um ciclo na hierarquia.'];
        }

        return null;
    }

    /**
     * All user IDs that descend (directly or indirectly) from the given user.
     */
    private function collectDescendantIds(int $rootId): array
    {
        return SupervisionHistory::descendantIds($rootId);
    }

    /** Os utilizadores que o organograma desenha: todos menos os inativos. */
    private function activeUsers()
    {
        // LF-1710: o conjunto vive em OrganogramaAccess, partilhado com o motor
        // «Precisa de ti» (a contagem «sem supervisor» é sobre o mesmo).
        return OrganogramaAccess::activeUsersQuery()->with('roles')->get();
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

        // LF-1687 — o topo da hierarquia (CEO) é raiz mesmo sem ninguém ativo
        // abaixo: ninguém está acima dele, logo nunca está «Sem supervisor».
        // A mesma regra que UsersWithoutSupervisorProvider aplica em SQL.
        foreach ($users as $u) {
            if ($u->hasAnyRole(OrganogramaAccess::HIERARCHY_ROOT_ROLES)) {
                $linked[$u->id] = true;
            }
        }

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

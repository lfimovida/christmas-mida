<?php

namespace App\Http\Controllers;

use App\Models\User;
use Inertia\Inertia;

class OrganogramaController extends Controller
{
    public function index()
    {
        $data = $this->buildTree();

        return Inertia::render('Organograma/Index', [
            'tree' => $data['tree'],
            'unlinked' => $data['unlinked'],
        ]);
    }

    private function buildTree()
    {
        $users = User::with('roles')
            ->whereDoesntHave('roles', fn($q) => $q->where('name', 'Inactive'))
            ->get();

        $mapped = [];
        foreach ($users as $u) {
            $mapped[$u->id] = [
                'id' => $u->id,
                'name' => $u->name,
                'role' => $u->getRoleNames()->first() ?? 'N/A',
                'agent_code' => $u->agent_code,
                'photo' => $u->photo,
                'supervisor_id' => $u->supervisor_id,
                'children' => [],
            ];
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

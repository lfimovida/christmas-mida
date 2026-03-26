<?php

namespace App\Http\Controllers;

use App\Models\User;
use Inertia\Inertia;

class OrganogramaController extends Controller
{
    public function index()
    {
        $tree = $this->buildTree();

        return Inertia::render('Organograma/Index', [
            'tree' => $tree,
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

        $roots = [];
        foreach ($mapped as $id => &$node) {
            if ($node['supervisor_id'] && isset($mapped[$node['supervisor_id']])) {
                $mapped[$node['supervisor_id']]['children'][] = &$node;
            } else {
                $roots[] = &$node;
            }
        }
        unset($node);

        // Sort children by name at each level
        $this->sortChildren($roots);

        return array_values($roots);
    }

    private function sortChildren(array &$nodes)
    {
        usort($nodes, fn($a, $b) => strcmp($a['name'], $b['name']));
        foreach ($nodes as &$node) {
            if (!empty($node['children'])) {
                $this->sortChildren($node['children']);
            }
        }
    }
}

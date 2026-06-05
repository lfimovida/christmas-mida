<?php

namespace App\Http\Controllers;

use App\Models\AcademyModule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class AcademyModulesController extends Controller
{
    public function index(Request $request)
    {
        $user = Auth::user();
        $isAcademyDirector = $user->hasRole('AcademyDirector') || $user->hasRole(['CEO', 'SuperAdmin']);

        $query = AcademyModule::query();

        // Filter by tipo if provided (filled() ignores null/empty values)
        if ($request->filled('tipo')) {
            $query->where('tipo', $request->tipo);
        }

        // Filter by estado (default: only active modules; archived ones are hidden)
        $estado = $request->get('estado', 'ativos');
        if ($estado === 'ativos') {
            $query->where('is_active', true);
        } elseif ($estado === 'arquivados') {
            $query->where('is_active', false);
        }
        // 'todos' => no filter

        $modules = $query->orderBy('ordem')->get();

        return Inertia::render('Academy/Modules/Index', [
            'modules' => $modules,
            'isAcademyDirector' => $isAcademyDirector,
            'filters' => array_merge($request->only(['tipo']), ['estado' => $estado]),
        ]);
    }

    public function create()
    {
        return Inertia::render('Academy/Modules/Create');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'nome' => 'required|string|max:255',
            'tipo' => 'required|in:consultor,diretor_equipa,diretor_distrito',
            'descricao' => 'nullable|string',
            'ordem' => 'required|integer|min:0',
            'is_active' => 'boolean',
        ]);

        AcademyModule::create($validated);

        return redirect()->route('academy.modules.index')->with('success', 'Módulo criado com sucesso.');
    }

    public function edit($id)
    {
        $module = AcademyModule::findOrFail($id);

        return Inertia::render('Academy/Modules/Edit', [
            'module' => $module,
        ]);
    }

    public function update(Request $request, $id)
    {
        $module = AcademyModule::findOrFail($id);

        $validated = $request->validate([
            'nome' => 'required|string|max:255',
            'tipo' => 'required|in:consultor,diretor_equipa,diretor_distrito',
            'descricao' => 'nullable|string',
            'ordem' => 'required|integer|min:0',
            'is_active' => 'boolean',
        ]);

        $module->update($validated);

        return redirect()->route('academy.modules.index')->with('success', 'Módulo atualizado com sucesso.');
    }

    /**
     * Toggle module archive status (archive/unarchive)
     */
    public function toggleArchive($id)
    {
        $module = AcademyModule::findOrFail($id);

        // Toggle the is_active status (is_active = false means archived)
        $module->update([
            'is_active' => !$module->is_active,
        ]);

        $message = $module->is_active
            ? 'Módulo desarquivado com sucesso.'
            : 'Módulo arquivado com sucesso.';

        return redirect()->back()->with('success', $message);
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\AcademyModule;
use Illuminate\Http\Request;
use Inertia\Inertia;

class AcademyModulesController extends Controller
{
    public function index()
    {
        $modules = AcademyModule::orderBy('ordem')->get();

        return Inertia::render('Academy/Modules/Index', [
            'modules' => $modules,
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
            'descricao' => 'nullable|string',
            'ordem' => 'required|integer|min:0',
            'is_active' => 'boolean',
        ]);

        $module->update($validated);

        return redirect()->route('academy.modules.index')->with('success', 'Módulo atualizado com sucesso.');
    }
}

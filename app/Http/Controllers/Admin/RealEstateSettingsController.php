<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\RealEstateSetting;
use App\Models\RealEstateStatistic;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class RealEstateSettingsController extends Controller
{
    /**
     * Display settings page
     */
    public function index()
    {
        $settings = RealEstateSetting::getSettings();
        $statistics = RealEstateStatistic::orderBy('order')->get()->map(function ($stat) {
            return [
                'id' => $stat->id,
                'image_path' => $stat->image_path,
                'text' => $stat->text,
                'order' => $stat->order,
                'is_active' => $stat->is_active,
            ];
        });

        return Inertia::render('Admin/RealEstateSettings', [
            'settings' => [
                'is_simplified_mode' => $settings->is_simplified_mode,
                'hero_text' => $settings->hero_text,
            ],
            'statistics' => $statistics,
        ]);
    }

    /**
     * Update settings
     */
    public function update(Request $request)
    {
        $validated = $request->validate([
            'is_simplified_mode' => 'required|boolean',
            'hero_text' => 'required|string|max:500',
        ]);

        $settings = RealEstateSetting::getSettings();
        $settings->update($validated);

        return redirect()->back()->with('success', 'Configurações atualizadas com sucesso.');
    }

    /**
     * Display statistics management
     */
    public function statistics()
    {
        $statistics = RealEstateStatistic::orderBy('order')->get();

        return Inertia::render('Admin/RealEstateSettings', [
            'statistics' => $statistics,
        ]);
    }

    /**
     * LF-1819 — nomes dos campos nas mensagens de validação: sem isto, uma
     * estatística sem texto dizia «O campo "text" é obrigatório.» e o ecrã só
     * mostrava o erro genérico.
     */
    private const STATISTIC_ATTRIBUTES = ['text' => 'texto', 'image' => 'imagem', 'order' => 'ordem'];

    /**
     * Store a new statistic
     */
    public function storeStatistic(Request $request)
    {
        $validated = $request->validate([
            'text' => 'required|string|max:255',
            'image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:16384',
            'order' => 'required|integer|min:1',
            'is_active' => 'boolean',
        ], [], self::STATISTIC_ATTRIBUTES);

        $statisticData = [
            'text' => $validated['text'],
            'order' => $validated['order'],
            'is_active' => $validated['is_active'] ?? true,
        ];

        if ($request->hasFile('image')) {
            $path = $request->file('image')->store('real-estate-statistics', 'public');
            $statisticData['image_path'] = Storage::url($path);
        }

        RealEstateStatistic::create($statisticData);

        return redirect()->back()->with('success', 'Estatística criada com sucesso.');
    }

    /**
     * Update a statistic
     */
    public function updateStatistic(Request $request, $id)
    {
        $statistic = RealEstateStatistic::findOrFail($id);

        $validated = $request->validate([
            'text' => 'required|string|max:255',
            'image' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:16384',
            'order' => 'required|integer|min:1',
            'is_active' => 'boolean',
        ], [], self::STATISTIC_ATTRIBUTES);

        $statisticData = [
            'text' => $validated['text'],
            'order' => $validated['order'],
            'is_active' => $validated['is_active'] ?? true,
        ];

        if ($request->hasFile('image')) {
            // Delete old image if exists
            if ($statistic->image_path) {
                $oldPath = str_replace('/storage/', '', $statistic->image_path);
                Storage::disk('public')->delete($oldPath);
            }
            $path = $request->file('image')->store('real-estate-statistics', 'public');
            $statisticData['image_path'] = Storage::url($path);
        }

        $statistic->update($statisticData);

        return redirect()->back()->with('success', 'Estatística atualizada com sucesso.');
    }

    /**
     * Delete a statistic
     */
    public function destroyStatistic($id)
    {
        $statistic = RealEstateStatistic::findOrFail($id);

        // Delete image if exists
        if ($statistic->image_path) {
            $path = str_replace('/storage/', '', $statistic->image_path);
            Storage::disk('public')->delete($path);
        }

        $statistic->delete();

        return redirect()->back()->with('success', 'Estatística eliminada com sucesso.');
    }
}

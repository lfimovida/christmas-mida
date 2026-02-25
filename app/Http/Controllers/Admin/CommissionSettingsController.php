<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CommissionSetting;
use App\Models\CommissionSettingAudit;
use App\Models\InsuranceType;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

class CommissionSettingsController extends Controller
{
    private function checkAccess(): void
    {
        $user = Auth::user();
        if (!$user || !$user->hasAnyRole(['CEO', 'SuperAdmin', 'FinancialDirector'])) {
            abort(403, 'Apenas CEO e Diretor Financeiro têm acesso a esta página.');
        }
    }

    public function index()
    {
        $this->checkAccess();

        $settings = CommissionSetting::all()->groupBy('category')->map(function ($items) {
            return $items->map(function ($item) {
                return [
                    'id' => $item->id,
                    'category' => $item->category,
                    'role' => $item->role,
                    'insurance_type_slug' => $item->insurance_type_slug,
                    'setting_key' => $item->setting_key,
                    'setting_value' => $item->setting_value,
                    'value_type' => $item->value_type,
                ];
            });
        });

        $insuranceTypes = InsuranceType::all(['id', 'name', 'slug', 'acronym']);

        $commissionRoles = [
            'Consultant', 'TeamDirector', 'JuniorDistrictDirector',
            'NationalCoordinator', 'OperationsDirector',
        ];

        return Inertia::render('Admin/CommissionSettings', [
            'settings' => $settings,
            'insuranceTypes' => $insuranceTypes,
            'commissionRoles' => $commissionRoles,
        ]);
    }

    public function history(Request $request)
    {
        $this->checkAccess();

        $query = CommissionSettingAudit::with(['setting', 'user'])
            ->orderBy('created_at', 'desc');

        if ($category = $request->query('category')) {
            $query->whereHas('setting', fn($q) => $q->where('category', $category));
        }

        if ($role = $request->query('role')) {
            $query->whereHas('setting', fn($q) => $q->where('role', $role));
        }

        $audits = $query->paginate(30)->withQueryString();

        $audits->through(function ($audit) {
            return [
                'id' => $audit->id,
                'created_at' => $audit->created_at,
                'user_name' => $audit->user?->name ?? 'Sistema',
                'category' => $audit->setting?->category,
                'role' => $audit->setting?->role,
                'insurance_type_slug' => $audit->setting?->insurance_type_slug,
                'setting_key' => $audit->setting?->setting_key,
                'old_value' => $audit->old_value,
                'new_value' => $audit->new_value,
                'change_reason' => $audit->change_reason,
            ];
        });

        return Inertia::render('Admin/CommissionSettingsHistory', [
            'audits' => $audits,
            'filters' => [
                'category' => $request->query('category', ''),
                'role' => $request->query('role', ''),
            ],
        ]);
    }

    public function update(Request $request)
    {
        $this->checkAccess();

        $request->validate([
            'changes' => 'required|array',
            'changes.*.id' => 'required|integer|exists:commission_settings,id',
            'changes.*.setting_value' => 'required|string',
            'change_reason' => 'nullable|string|max:500',
        ]);

        $userId = Auth::id();
        $reason = $request->input('change_reason');
        $updated = 0;

        DB::beginTransaction();
        try {
            foreach ($request->input('changes') as $change) {
                $setting = CommissionSetting::findOrFail($change['id']);
                $oldValue = $setting->setting_value;
                $newValue = $change['setting_value'];

                if ($oldValue === $newValue) {
                    continue;
                }

                $setting->update([
                    'setting_value' => $newValue,
                    'updated_by' => $userId,
                ]);

                CommissionSettingAudit::create([
                    'commission_setting_id' => $setting->id,
                    'old_value' => $oldValue,
                    'new_value' => $newValue,
                    'changed_by' => $userId,
                    'change_reason' => $reason,
                    'created_at' => now(),
                ]);

                $updated++;
            }

            DB::commit();

            return back()->with('success', "Configurações atualizadas com sucesso ({$updated} alterações).");
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Failed to update commission settings: ' . $e->getMessage());
            return back()->with('error', 'Erro ao atualizar configurações.');
        }
    }
}

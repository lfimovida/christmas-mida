<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CommissionSetting;
use App\Models\CommissionSettingAudit;
use App\Models\InsuranceType;
use App\Models\User;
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

        $settings = CommissionSetting::with('user:id,name')->get()->groupBy('category')->map(function ($items) {
            return $items->map(function ($item) {
                return [
                    'id' => $item->id,
                    'category' => $item->category,
                    'role' => $item->role,
                    // Only set on per-user exception rows; null = general setting.
                    'user_id' => $item->user_id,
                    'user_name' => $item->user?->name,
                    'insurance_type_slug' => $item->insurance_type_slug,
                    'setting_key' => $item->setting_key,
                    'setting_value' => $item->setting_value,
                    'value_type' => $item->value_type,
                ];
            })->values();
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
            // Candidates for a per-process fee exception.
            'creditManagers' => User::role('CreditTeamManager')
                ->orderBy('name')
                ->get(['id', 'name']),
        ]);
    }

    public function history(Request $request)
    {
        $this->checkAccess();

        $query = CommissionSettingAudit::with(['setting.user:id,name', 'user'])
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
                // Present when the audited row is a per-user exception.
                'target_user_name' => $audit->setting?->user?->name,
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
            // "present|nullable" and not "required": an empty value is how a
            // per-user exception is cleared without deleting the row (and its
            // audits). ConvertEmptyStringsToNull turns that "" into null before
            // validation runs, hence nullable.
            'changes.*.setting_value' => 'present|nullable|string',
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
                $newValue = $change['setting_value'] ?? '';

                if ($oldValue === $newValue) {
                    continue;
                }

                // Only per-user exception rows may be emptied — a blank general
                // setting would silently zero the rate for the whole role.
                if (trim($newValue) === '' && $setting->user_id === null) {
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

    /**
     * Create (or re-activate) a per-GC exception to the credit_gc_process_fee
     * rate. Editing and clearing an existing exception go through update()
     * like any other setting.
     */
    public function storeCreditGcException(Request $request)
    {
        $this->checkAccess();

        $validated = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
            // Decimal fraction, e.g. "0.004" for 0,4%.
            'percentage' => 'required|numeric|min:0|max:1',
            'change_reason' => 'nullable|string|max:500',
        ]);

        $user = User::findOrFail($validated['user_id']);
        if (!$user->hasRole('CreditTeamManager')) {
            return back()->with('error', 'Só é possível definir exceções para Gestoras de Crédito.');
        }

        CommissionSetting::setCreditGcProcessFeeException(
            $user,
            (string) $validated['percentage'],
            Auth::id(),
            $validated['change_reason'] ?? null
        );

        return back()->with('success', "Exceção definida para {$user->name}.");
    }
}

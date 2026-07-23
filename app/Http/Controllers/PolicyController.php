<?php

namespace App\Http\Controllers;

use App\Models\Policy;
use App\Models\PolicyStatus;
use App\Models\PolicyStatusHistory;
use App\Models\PolicyPriceHistory;
use App\Models\CommissionPolicy;
use App\Models\ProposalStatusHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redirect;
use Carbon\Carbon;

class PolicyController extends Controller
{
    public function __invoke(Request $request)
    {
        // If an ID is provided, redirect to the proposal review page if policy has a proposal
        if ($request->has('id')) {
            $policy = Policy::with(['proposal', 'policyStatus', 'insuranceType', 'user'])
                ->find($request->id);
            
            if ($policy && $policy->proposal_id) {
                // Redirect to proposal review page to see both proposal and policy details
                return Redirect::route('proposal.review-insurance-specific', ['id' => $policy->proposal_id]);
            } elseif ($policy) {
                // If policy exists but has no proposal, redirect to proposal review page anyway
                // The page will show policy info
                return Redirect::route('proposal.review');
            }
        }
        
        // Default: redirect to proposal review page (consolidated view)
        return Redirect::route('proposal.review');
    }

    /**
     * Delete policy (CEO only)
     */
    public function delete($id)
    {
        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();
        
        // Only CEO can delete
        if ($user_role !== 'CEO') {
            abort(403, 'Only CEO can delete policies');
        }

        try {
            DB::beginTransaction();

            $policy = Policy::with('proposal')->findOrFail($id);
            $policyNumber = $policy->number; // Store before deletion

            // #region agent log
            file_put_contents('c:\Repos\lf-seguros-web\.cursor\debug.log', json_encode(['sessionId'=>'debug-session','runId'=>'run1','hypothesisId'=>'E','location'=>'PolicyController.php:55','message'=>'Before payments access','data'=>['policy_id'=>$policy->id,'has_method'=>method_exists($policy, 'payments')],'timestamp'=>time()*1000])."\n", FILE_APPEND);
            // #endregion
            // Delete related policy payments (cascade)
            try {
                $paymentsRelation = $policy->payments();
                // #region agent log
                file_put_contents('c:\Repos\lf-seguros-web\.cursor\debug.log', json_encode(['sessionId'=>'debug-session','runId'=>'run1','hypothesisId'=>'E','location'=>'PolicyController.php:58','message'=>'payments relation result','data'=>['is_null'=>is_null($paymentsRelation),'type'=>gettype($paymentsRelation)],'timestamp'=>time()*1000])."\n", FILE_APPEND);
                // #endregion
                if ($paymentsRelation !== null) {
                    $paymentsRelation->delete();
                } else {
                    // If relationship doesn't exist, try direct query
                    \App\Models\PolicyPayment::where('policy_id', $policy->id)->delete();
                }
            } catch (\Exception $e) {
                // #region agent log
                file_put_contents('c:\Repos\lf-seguros-web\.cursor\debug.log', json_encode(['sessionId'=>'debug-session','runId'=>'run1','hypothesisId'=>'E','location'=>'PolicyController.php:64','message'=>'payments error','data'=>['error'=>$e->getMessage(),'trace'=>$e->getTraceAsString()],'timestamp'=>time()*1000])."\n", FILE_APPEND);
                // #endregion
                // If relationship doesn't exist, try direct query
                \App\Models\PolicyPayment::where('policy_id', $policy->id)->delete();
            }

            // Delete commission policies if they exist
            \App\Models\CommissionPolicy::where('policy_number', $policyNumber)->delete();

            // Delete the policy
            $policy->delete();

            DB::commit();

            Log::info('Policy deleted by CEO', [
                'policy_id' => $id,
                'policy_number' => $policyNumber,
                'deleted_by' => $user->id,
            ]);

            if (request()->header('X-Inertia')) {
                return redirect()->route('proposal.review')->with('success', 'Apólice eliminada com sucesso.');
            }

            return response()->json([
                'success' => true,
                'message' => 'Policy deleted successfully',
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error deleting policy: ' . $e->getMessage(), [
                'policy_id' => $id,
                'user_id' => $user->id,
            ]);

            if (request()->header('X-Inertia')) {
                return redirect()->back()->withErrors(['error' => 'Erro ao eliminar apólice: ' . $e->getMessage()]);
            }

            return response()->json([
                'success' => false,
                'message' => 'Failed to delete policy: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Cancel policy (AdministrativeCoordinator and CEO only)
     */
    public function cancel($id)
    {
        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();
        
        // Only AdministrativeCoordinator and CEO can cancel
        if (!in_array($user_role, ['AdministrativeCoordinator', 'CEO'])) {
            abort(403, 'Only administrative coordinators and CEO can cancel policies');
        }

        try {
            DB::beginTransaction();

            $policy = Policy::with('proposal')->findOrFail($id);

            // Check if policy is already cancelled
            if ($policy->cancel_date) {
                if (request()->header('X-Inertia')) {
                    return redirect()->back()->withErrors(['error' => 'A apólice já está cancelada.']);
                }
                return response()->json([
                    'success' => false,
                    'message' => 'Policy is already cancelled',
                ], 400);
            }

            // Set cancel_date to current date
            $policy->update([
                'cancel_date' => Carbon::now(),
                'is_reactivated' => false, // Reset if it was previously reactivated
            ]);

            // Record policy status history
            PolicyStatusHistory::create([
                'policy_id' => $policy->id,
                'status' => 'cancelled',
                'effective_date' => Carbon::now()->toDateString(),
                'changed_by' => $user->id,
            ]);

            // Update policy status to cancelled if status exists
            $cancelledStatus = PolicyStatus::where('slug', 'cancelled')->first();
            if ($cancelledStatus) {
                $policy->update(['policy_status_id' => $cancelledStatus->id]);
            }

            // Create status history entry for the associated proposal
            if ($policy->proposal_id) {
                $proposal = $policy->proposal()->with('status')->first();
                if ($proposal && $proposal->status) {
                    $proposal->proposalStatusHistory()->save(ProposalStatusHistory::make([
                        'proposal_status_id' => $proposal->status->id,
                        'user_id' => $user->id,
                        'description' => "Apólice {$policy->number} cancelada. Data de cancelamento: " . Carbon::now()->format('d/m/Y H:i:s')
                    ]));
                }
            }

            DB::commit();

            Log::info('Policy cancelled', [
                'policy_id' => $id,
                'policy_number' => $policy->number,
                'cancelled_by' => $user->id,
                'user_role' => $user_role,
                'cancel_date' => $policy->cancel_date,
            ]);

            // Notify consultant + Admin + CEO of the status change (best effort, excludes the actor)
            try {
                \App\Services\EmailNotificationService::send(
                    'policy_status_changed',
                    [
                        'policy_number' => $policy->number,
                        'proposal_number' => $policy->proposal?->number,
                        'agent_name' => $policy->user?->name,
                        'old_status' => 'Ativa',
                        'new_status' => 'Cancelada',
                    ],
                    $policy,
                    null,
                    $user->id
                );
            } catch (\Exception $e) {
                Log::warning('Failed to send policy status changed (cancel) notification: ' . $e->getMessage());
            }

            if (request()->header('X-Inertia')) {
                return redirect()->back()->with('success', 'Apólice cancelada com sucesso.');
            }

            return response()->json([
                'success' => true,
                'message' => 'Policy cancelled successfully',
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error cancelling policy: ' . $e->getMessage(), [
                'policy_id' => $id,
                'user_id' => $user->id,
            ]);

            if (request()->header('X-Inertia')) {
                return redirect()->back()->withErrors(['error' => 'Erro ao cancelar apólice: ' . $e->getMessage()]);
            }

            return response()->json([
                'success' => false,
                'message' => 'Failed to cancel policy: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Reactivate policy (AdministrativeCoordinator and CEO only)
     */
    public function reactivate($id)
    {
        $user = Auth::user();
        $user_role = $user->getRoleNames()->first();
        
        // Only AdministrativeCoordinator and CEO can reactivate
        if (!in_array($user_role, ['AdministrativeCoordinator', 'CEO'])) {
            abort(403, 'Only administrative coordinators and CEO can reactivate policies');
        }

        try {
            DB::beginTransaction();

            $policy = Policy::with('proposal')->findOrFail($id);

            // Check if policy is cancelled
            if (!$policy->cancel_date) {
                if (request()->header('X-Inertia')) {
                    return redirect()->back()->withErrors(['error' => 'A apólice não está cancelada.']);
                }
                return response()->json([
                    'success' => false,
                    'message' => 'Policy is not cancelled',
                ], 400);
            }

            // Check if policy was previously included in commissions
            $wasInCommissions = CommissionPolicy::where('policy_number', $policy->number)
                ->where('status', 'A') // Active status
                ->exists();

            // Clear cancel_date
            $policy->update([
                'cancel_date' => null,
                'is_reactivated' => $wasInCommissions, // Legacy flag — kept for backwards compat
            ]);

            // Record policy status history
            PolicyStatusHistory::create([
                'policy_id' => $policy->id,
                'status' => 'reactivated',
                'effective_date' => Carbon::now()->toDateString(),
                'changed_by' => $user->id,
                'notes' => $wasInCommissions
                    ? 'Reativada — comissão 1º ano já paga, elegível para carteira com catch-up'
                    : 'Reativada — sem comissão anterior',
            ]);

            // Update policy status to active
            $activeStatus = PolicyStatus::where('slug', 'active')->first();
            if ($activeStatus) {
                $policy->update(['policy_status_id' => $activeStatus->id]);
            }

            // Create status history entry for the associated proposal
            if ($policy->proposal_id) {
                $proposal = $policy->proposal()->with('status')->first();
                if ($proposal && $proposal->status) {
                    $reactivatedNote = "Apólice {$policy->number} reativada. Data de reativação: " . Carbon::now()->format('d/m/Y H:i:s');
                    if ($wasInCommissions) {
                        $reactivatedNote .= " (Comissão 1º ano já paga — elegível para carteira)";
                    }
                    $proposal->proposalStatusHistory()->save(ProposalStatusHistory::make([
                        'proposal_status_id' => $proposal->status->id,
                        'user_id' => $user->id,
                        'description' => $reactivatedNote
                    ]));
                }
            }

            DB::commit();

            Log::info('Policy reactivated', [
                'policy_id' => $id,
                'policy_number' => $policy->number,
                'reactivated_by' => $user->id,
                'user_role' => $user_role,
                'was_in_commissions' => $wasInCommissions,
                'is_reactivated' => $policy->is_reactivated,
            ]);

            // Notify consultant + Admin + CEO of the status change (best effort, excludes the actor)
            try {
                \App\Services\EmailNotificationService::send(
                    'policy_status_changed',
                    [
                        'policy_number' => $policy->number,
                        'proposal_number' => $policy->proposal?->number,
                        'agent_name' => $policy->user?->name,
                        'old_status' => 'Cancelada',
                        'new_status' => 'Reativada',
                    ],
                    $policy,
                    null,
                    $user->id
                );
            } catch (\Exception $e) {
                Log::warning('Failed to send policy status changed (reactivate) notification: ' . $e->getMessage());
            }

            if (request()->header('X-Inertia')) {
                return redirect()->back()->with('success', 'Apólice reativada com sucesso.');
            }

            return response()->json([
                'success' => true,
                'message' => 'Policy reactivated successfully',
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error reactivating policy: ' . $e->getMessage(), [
                'policy_id' => $id,
                'user_id' => $user->id,
            ]);

            if (request()->header('X-Inertia')) {
                return redirect()->back()->withErrors(['error' => 'Erro ao reativar apólice: ' . $e->getMessage()]);
            }

            return response()->json([
                'success' => false,
                'message' => 'Failed to reactivate policy: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Rename a policy's number. Used to fix typos imported from the carteira
     * Excel or to apply RVS-issued renumbering. Cascades the new value to
     * `commission_policies.policy_number` and `import_conflicts.policy_number`
     * (the two places that reference policy numbers by string), and writes
     * an audit row to `policy_number_changes`.
     *
     * Restricted to CEO and AdministrativeCoordinator — same trust band as
     * Liliana's other corrective work (NIF fixes, opening balances, etc.).
     */
    public function update(Request $request, $id)
    {
        $user = Auth::user();
        $userRole = $user->getRoleNames()->first();
        if (!in_array($userRole, ['CEO', 'AdministrativeCoordinator'], true)) {
            abort(403, 'Apenas CEO ou Coordenador Administrativo podem editar o número da apólice.');
        }

        $validated = $request->validate([
            'number' => [
                'required',
                'string',
                'max:255',
                \Illuminate\Validation\Rule::unique('policies', 'number')->ignore($id),
            ],
            'reason' => 'nullable|string|max:500',
        ], [
            'number.required' => 'O número da apólice é obrigatório.',
            'number.unique'   => 'Já existe uma apólice com esse número.',
        ]);

        $policy = Policy::findOrFail($id);
        $oldNumber = (string) $policy->number;
        $newNumber = trim($validated['number']);

        if ($oldNumber === $newNumber) {
            return Redirect::back()->with('success', 'Número da apólice mantido (sem alterações).');
        }

        try {
            DB::beginTransaction();

            $policy->number = $newNumber;
            $policy->save();

            CommissionPolicy::where('policy_number', $oldNumber)->update(['policy_number' => $newNumber]);
            DB::table('import_conflicts')->where('policy_number', $oldNumber)->update(['policy_number' => $newNumber]);

            DB::table('policy_number_changes')->insert([
                'policy_id'           => $policy->id,
                'old_number'          => $oldNumber,
                'new_number'          => $newNumber,
                'changed_by_user_id'  => $user->id,
                'reason'              => $validated['reason'] ?? null,
                'created_at'          => now(),
                'updated_at'          => now(),
            ]);

            DB::commit();

            Log::info('Policy number renamed', [
                'policy_id'   => $policy->id,
                'old_number'  => $oldNumber,
                'new_number'  => $newNumber,
                'changed_by'  => $user->id,
            ]);

            return Redirect::back()->with('success', "Apólice {$oldNumber} renumerada para {$newNumber}.");
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Policy number rename failed: ' . $e->getMessage(), [
                'policy_id' => $id,
                'old_number' => $oldNumber,
                'new_number' => $newNumber,
                'trace' => $e->getTraceAsString(),
            ]);
            return Redirect::back()->withErrors(['number' => 'Falha ao renumerar a apólice. Tente novamente.']);
        }
    }

    /**
     * Edit a policy's API values (base + complementary). CEO / AdministrativeCoordinator
     * only. The change is snapshotted in policy_price_history so period-accurate
     * pricing keeps working.
     */
    public function updateApi(Request $request, $id)
    {
        $user = Auth::user();
        $userRole = $user->getRoleNames()->first();
        if (!in_array($userRole, ['CEO', 'AdministrativeCoordinator'], true)) {
            abort(403, 'Apenas CEO ou Coordenador Administrativo podem editar o API da apólice.');
        }

        $validated = $request->validate([
            'base_api' => 'required|numeric|min:0',
            'complementary_api' => 'nullable|numeric|min:0',
        ], [
            'base_api.required' => 'O API Base é obrigatório.',
            'base_api.numeric'  => 'O API Base tem de ser um número.',
        ]);

        $policy = Policy::findOrFail($id);
        $newBase = round((float) $validated['base_api'], 4);
        $newComp = round((float) ($validated['complementary_api'] ?? 0), 4);
        $oldBase = (float) $policy->base_api;
        $oldComp = (float) $policy->complementary_api;

        if ($oldBase === $newBase && $oldComp === $newComp) {
            return Redirect::back()->with('success', 'API mantido (sem alterações).');
        }

        try {
            DB::beginTransaction();

            // Seed the ORIGINAL value as the first history entry the first time the
            // API is edited — so the history shows the starting point, not just the
            // post-edit values. Uses the policy start date (or creation) as the
            // effective date so it sorts before the new value.
            if (!PolicyPriceHistory::where('policy_id', $policy->id)->exists()) {
                PolicyPriceHistory::create([
                    'policy_id'         => $policy->id,
                    'base_api'          => $oldBase,
                    'complementary_api' => $oldComp,
                    'effective_date'    => \Illuminate\Support\Carbon::parse($policy->start_date ?? $policy->created_at ?? now())->format('Y-m-d'),
                    'source'            => 'original',
                ]);
            }

            // Snapshot the new value in the price history before mutating the policy.
            PolicyPriceHistory::recordIfChanged($policy, $newBase, $newComp, 'manual-edit');

            $policy->base_api = $newBase;
            $policy->complementary_api = $newComp;
            $policy->save();

            DB::commit();

            Log::info('Policy API edited', [
                'policy_id'  => $policy->id,
                'old'        => ['base' => $oldBase, 'complementary' => $oldComp],
                'new'        => ['base' => $newBase, 'complementary' => $newComp],
                'changed_by' => $user->id,
            ]);

            return Redirect::back()->with('success', 'API da apólice atualizado.');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Policy API edit failed: ' . $e->getMessage(), [
                'policy_id' => $id,
                'trace' => $e->getTraceAsString(),
            ]);
            return Redirect::back()->withErrors(['base_api' => 'Falha ao atualizar o API. Tente novamente.']);
        }
    }
}

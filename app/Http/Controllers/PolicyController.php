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
use App\Support\CommissionMonthLock;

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
            abort(403, 'Apenas o CEO pode eliminar apólices.');
        }

        try {
            DB::beginTransaction();

            $policy = Policy::with('proposal')->findOrFail($id);
            $policyNumber = $policy->number; // Store before deletion

            // Delete related policy payments (cascade)
            try {
                $paymentsRelation = $policy->payments();
                if ($paymentsRelation !== null) {
                    $paymentsRelation->delete();
                } else {
                    // If relationship doesn't exist, try direct query
                    \App\Models\PolicyPayment::where('policy_id', $policy->id)->delete();
                }
            } catch (\Exception $e) {
                // If relationship doesn't exist, try direct query
                \App\Models\PolicyPayment::where('policy_id', $policy->id)->delete();
            }

            // Delete commission policies if they exist — excepto as de meses
            // pagos, que são o histórico do que foi pago (LF-100434).
            CommissionMonthLock::deleteOpenCommissionPolicies((string) $policyNumber, ['entry' => 'PolicyController::delete', 'user_id' => $user->id]);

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

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException|\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            // LF-100206: um id que não existe (ou que não é de seguros) é 404 para quem
            // pede JSON — o catch genérico abaixo transformava-o em HTTP 500.
            DB::rollBack();

            // Revisão E2: o ecrã de revisão apaga por Inertia, e um 404 é renderizado
            // como PÁGINA (Errors/Private404), o que trocava o ecrã todo e não corria
            // nem o onSuccess nem o onError. Para o Inertia vai-se para a lista com
            // a mensagem em pt-PT (o porquê de não ser back() está logo abaixo).
            if (request()->header('X-Inertia')) {
                // Revisão: back() NÃO serve aqui. O único chamador é a própria página
                // do registo, por isso voltar atrás é voltar ao detalhe do que acabou
                // de se tentar apagar — que faz findOrFail e devolve o Private404,
                // renderizado fora do middleware do Inertia e sem props (ver o
                // comentário no bootstrap/app.php): o aviso era consumido sem nunca
                // aparecer e o utilizador ficava num 404 mudo. Vai para a lista, como
                // o caminho de sucesso já fazia, e leva a mensagem no flash.
                return redirect()->route('proposal.review')
                    ->with('error', 'Esta apólice já não existe.')
                    ->withErrors(['message' => 'Esta apólice já não existe.', 'error' => 'Esta apólice já não existe.']);
            }

            throw $e;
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
            abort(403, 'Apenas os Coordenadores Administrativos e o CEO podem cancelar apólices.');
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
            abort(403, 'Apenas os Coordenadores Administrativos e o CEO podem reativar apólices.');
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

            // Delegate the state change + side effects to the shared service so
            // the manual action and the RVS sync command reactivate identically.
            app(\App\Services\PolicyReactivationService::class)->reactivate($policy, $user, '');

            DB::commit();

            Log::info('Policy reactivated', [
                'policy_id' => $id,
                'policy_number' => $policy->number,
                'reactivated_by' => $user->id,
                'user_role' => $user_role,
                'is_reactivated' => $policy->fresh()->is_reactivated,
            ]);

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

            // Renumera o detalhe de TODOS os meses, pagos incluídos, de propósito
            // (LF-100434): `policy_number` é o único elo entre a apólice e o
            // histórico de comissões — as devoluções da reactivação (LF-150,
            // BaseCommissionCalculator::reversalsForReactivatedPolicies) e o
            // PolicyReactivationService procuram pelo número ACTUAL. Deixar os
            // meses pagos no número antigo perdia o dinheiro devido ao agente.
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

<?php

namespace App\Http\Controllers;

use App\Models\Policy;
use App\Models\PolicyStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redirect;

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

            $policy = Policy::findOrFail($id);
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
}

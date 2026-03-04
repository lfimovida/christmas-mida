<?php

namespace App\Http\Controllers;

use App\Models\CancellationDebtBalance;
use App\Models\Commission;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CancellationDebtController extends Controller
{
    public function __construct()
    {
        // Defense-in-depth: enforce role check inside the controller in addition to route middleware.
        $this->middleware('role:CEO|FinancialDirector');
    }

    /**
     * Return the current debt and retention fund summary for an agent.
     */
    public function summary(User $user)
    {
        $debtBalance = CancellationDebtBalance::latestBalanceFor($user->id);
        $retentionFund = Commission::where('user_id', $user->id)->sum('retention_fund');
        $ledger = CancellationDebtBalance::where('user_id', $user->id)
            ->with('performedBy:id,name')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return response()->json([
            'user_id' => $user->id,
            'user_name' => $user->name,
            'debt_balance' => round((float) $debtBalance, 2),
            'retention_fund' => round((float) $retentionFund, 2),
            'ledger' => $ledger,
        ]);
    }

    /**
     * Perform a manual debt recovery from the retention fund.
     * Authorized only for CEO and FinancialDirector.
     *
     * DESIGN NOTE: This endpoint only records a ledger entry in cancellation_debt_balances.
     * It does NOT debit the commissions.retention_fund column. The retention fund displayed
     * in the UI reflects the gross accumulated retention fund across all commissions.
     * Actual fund settlement happens offline (payments, reconciliation). The ledger entry
     * here serves as the accounting record of intent, not a DB debit of the fund column.
     */
    public function recover(Request $request, User $user)
    {
        $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        $amount = (float) $request->amount;
        $performedBy = Auth::id();
        $performedByName = Auth::user()->name;
        $description = $request->description ?? 'Abate manual do fundo de retenção';

        return DB::transaction(function () use ($user, $amount, $performedBy, $performedByName, $description) {
            // Lock the latest row to prevent concurrent recoveries from over-debiting.
            $latest = CancellationDebtBalance::where('user_id', $user->id)
                ->lockForUpdate()
                ->orderByDesc('id')
                ->first();

            $currentDebt = $latest ? (float) $latest->balance_after : 0.0;

            if ($amount > $currentDebt) {
                return response()->json([
                    'success' => false,
                    'message' => 'O valor a abater não pode ser superior ao saldo de dívida atual (' . number_format($currentDebt, 2, ',', '.') . '€).',
                ], 422);
            }

            $newBalance = max(0.0, $currentDebt - $amount);

            CancellationDebtBalance::create([
                'user_id' => $user->id,
                'entry_type' => 'manual_recovery',
                'amount' => -$amount, // negative = debt recovered
                'balance_after' => $newBalance,
                'description' => $description,
                'commission_id' => null,
                'performed_by' => $performedBy,
            ]);

            Log::info("Manual debt recovery for user {$user->name} (ID: {$user->id}): -{$amount}€ by {$performedByName}, balance now {$newBalance}€");

            return response()->json([
                'success' => true,
                'message' => 'Dívida abatida com sucesso.',
                'debt_balance' => $newBalance,
            ]);
        });
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\CancellationDebtBalance;
use App\Models\Commission;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

class CancellationDebtController extends Controller
{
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

    /**
     * Inertia page for viewing and managing a user's cancellation debt.
     */
    public function page(User $user)
    {
        $debtBalance = CancellationDebtBalance::latestBalanceFor($user->id);
        $retentionFund = Commission::where('user_id', $user->id)->sum('retention_fund');
        $ledger = CancellationDebtBalance::where('user_id', $user->id)
            ->with('performedBy:id,name')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return Inertia::render('Comissoes/CancellationDebt', [
            'agent' => ['id' => $user->id, 'name' => $user->name],
            'debt_balance' => round((float) $debtBalance, 2),
            'retention_fund' => round((float) $retentionFund, 2),
            'ledger' => $ledger,
        ]);
    }

    /**
     * Inertia page for uploading a cancellation debt CSV from Real Vida Seguros.
     */
    public function importPage()
    {
        return Inertia::render('Comissoes/CancellationDebtImport', [
            'result' => session('import_result'),
        ]);
    }

    /**
     * Process an uploaded cancellation debt CSV.
     */
    public function importCsv(Request $request)
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:4096'],
            'force' => ['nullable', 'boolean'],
        ]);

        $force = (bool) $request->input('force', false);
        $path = $request->file('file')->getRealPath();

        $rows = array_map('str_getcsv', file($path));
        $headers = array_shift($rows);
        // Strip UTF-8 BOM from first header column (Excel exports)
        if (!empty($headers)) {
            $headers[0] = ltrim($headers[0], "\xEF\xBB\xBF");
        }

        $imported = 0;
        $skipped = 0;
        $duplicates = 0;
        $warnings = [];

        DB::transaction(function () use ($rows, $headers, $force, &$imported, &$skipped, &$duplicates, &$warnings) {
            foreach ($rows as $index => $row) {
                $lineNumber = $index + 2;

                if (count($row) !== count($headers)) {
                    $warnings[] = "Linha {$lineNumber}: número de colunas incorreto — ignorada";
                    $skipped++;
                    continue;
                }

                $data = array_combine($headers, $row);

                $agentCode = trim($data['agent_code'] ?? $data['codigo_agente'] ?? '');
                $amount = (float) str_replace(',', '.', trim($data['amount'] ?? $data['valor'] ?? 0));
                $description = trim($data['description'] ?? $data['descricao'] ?? 'Dívida histórica importada');

                if (empty($agentCode) || $amount <= 0) {
                    $warnings[] = "Linha {$lineNumber}: agent_code ou valor inválido — ignorada";
                    $skipped++;
                    continue;
                }

                $user = User::where('agent_code', $agentCode)->first();
                if (!$user) {
                    $warnings[] = "Linha {$lineNumber}: agente '{$agentCode}' não encontrado — ignorado";
                    $skipped++;
                    continue;
                }

                $alreadyExists = CancellationDebtBalance::where('user_id', $user->id)
                    ->where('entry_type', 'imported')
                    ->where('amount', $amount)
                    ->where('description', $description)
                    ->exists();

                if ($alreadyExists && !$force) {
                    $warnings[] = "Linha {$lineNumber}: entrada duplicada para {$user->name} — ignorada";
                    $duplicates++;
                    continue;
                }

                $latestEntry = CancellationDebtBalance::where('user_id', $user->id)
                    ->lockForUpdate()
                    ->orderByDesc('id')
                    ->first();
                $currentBalance = $latestEntry ? (float) $latestEntry->balance_after : 0.0;
                $newBalance = $currentBalance + $amount;

                CancellationDebtBalance::create([
                    'user_id' => $user->id,
                    'entry_type' => 'imported',
                    'amount' => $amount,
                    'balance_after' => $newBalance,
                    'description' => $description,
                    'commission_id' => null,
                    'performed_by' => Auth::id(),
                ]);

                Log::info("Web import cancellation debt: {$amount}€ for {$user->name} (ID: {$user->id}), balance now {$newBalance}€");
                $imported++;
            }
        });

        return redirect()->route('cancellation-debt.import')
            ->with('import_result', compact('imported', 'skipped', 'duplicates', 'warnings'));
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\CancellationDebtBalance;
use App\Models\Commission;
use App\Models\User;
use App\Support\RetentionFund;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

class CancellationDebtController extends Controller
{
    /**
     * Slugs of the commission statuses that still owe the agent money. A
     * commission sits in `pending-receipt` from generation until the agent
     * uploads the recibo, then in `pending-payment` until finance transfers —
     * both are money the company still has to pay out. `paid` is settled and
     * `cancelled` is written off, so neither counts as outstanding.
     */
    private const OUTSTANDING_STATUS_SLUGS = ['pending-receipt', 'pending-payment'];

    /**
     * Month-by-month commission history for one agent (LF-274): what they were
     * owed, what the cancellations took off it, and whether it has been paid.
     *
     * Returns [history rows (newest first), total still owed by the company].
     */
    private function commissionHistoryFor(User $user): array
    {
        $commissions = Commission::where('user_id', $user->id)
            ->with(['commissionStatus:id,name,slug', 'adjustments'])
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->get();

        $history = $commissions->map(function (Commission $c) {
            // "Total Líquido" is the stored net plus the manual acertos, the
            // same definition the receipt, the PDF and ComissoesController use.
            // Reading net_amount alone understates what the agent is owed
            // wherever finance booked an adjustment.
            $adjustments = (float) $c->adjustments->sum('amount');

            return [
                'commission_id' => $c->id,
                'month' => $c->month,
                'year' => $c->year,
                'gross_commission' => round((float) $c->gross_commission, 2),
                'retention_fund' => round((float) $c->retention_fund, 2),
                'commission_refund_total' => round((float) $c->commission_refund_total, 2),
                'cancellation_debt_created' => round((float) $c->cancellation_debt_created, 2),
                'cancellation_debt_deducted' => round((float) $c->cancellation_debt_deducted, 2),
                'adjustments_total' => round($adjustments, 2),
                // What the agent actually has to receive for that month, after
                // the retention fund, any cancelled-policy debt amortization
                // and the manual acertos.
                'net_amount' => round((float) $c->net_amount + $adjustments, 2),
                'status_slug' => $c->commissionStatus?->slug,
                'status_name' => $c->commissionStatus?->name ?? 'Desconhecido',
                'is_outstanding' => in_array($c->commissionStatus?->slug, self::OUTSTANDING_STATUS_SLUGS, true),
            ];
        })->values();

        $totalReceivable = round((float) $history->where('is_outstanding', true)->sum('net_amount'), 2);

        return [$history, $totalReceivable];
    }

    /**
     * Return the current debt and retention fund summary for an agent.
     */
    public function summary(User $user)
    {
        $debtBalance = CancellationDebtBalance::latestBalanceFor($user->id);
        $openingRetention = (float) ($user->opening_retention_fund ?? 0);
        $retentionFund = RetentionFund::forUser($user);
        $ledger = CancellationDebtBalance::where('user_id', $user->id)
            ->with('performedBy:id,name')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        // Opening debt is the latest `imported` entry amount (if any)
        $openingDebt = self::openingDebtFor($user->id);

        [$commissionHistory, $totalReceivable] = $this->commissionHistoryFor($user);

        return response()->json([
            'user_id' => $user->id,
            'user_name' => $user->name,
            'debt_balance' => round((float) $debtBalance, 2),
            'retention_fund' => round((float) $retentionFund, 2),
            'opening_debt' => round($openingDebt, 2),
            'opening_credit' => self::openingCreditFor($user->id),
            'opening_retention_fund' => round($openingRetention, 2),
            'total_receivable' => $totalReceivable,
            'commission_history' => $commissionHistory,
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
     * Update the opening balances for both dívida and fundo de retenção for a user.
     * CEO and FinancialDirector only. Lets Francisco / Liliana correct the imported
     * values when Liliana's workbook has errors or edge cases (like the Rui Anes vs
     * Rui Enes code-272 collision).
     *
     * For opening_debt: we replace the latest `imported` ledger entry with the new
     * amount and recalculate the running balance chain. If no `imported` entry
     * exists yet, we create one.
     *
     * For opening_retention: we update `users.opening_retention_fund` directly.
     */
    public function updateOpeningBalances(Request $request, User $user)
    {
        $request->validate([
            'opening_debt' => ['nullable', 'numeric', 'min:0'],
            'opening_retention' => ['nullable', 'numeric', 'min:0'],
        ]);

        $newOpeningDebt = $request->has('opening_debt') ? (float) $request->opening_debt : null;
        $newOpeningRetention = $request->has('opening_retention') ? (float) $request->opening_retention : null;

        return DB::transaction(function () use ($user, $newOpeningDebt, $newOpeningRetention) {
            $changes = [];

            // --- DÍVIDA opening ---
            if ($newOpeningDebt !== null) {
                // LF-100722 — só a DÍVIDA (imported > 0). Um imported negativo é
                // o crédito do consultor (LF-1651, «Comissões a guardar»): este
                // editor nunca o apaga nem o reescreve como dívida.
                $importedEntry = CancellationDebtBalance::where('user_id', $user->id)
                    ->where('entry_type', 'imported')
                    ->where('amount', '>', 0)
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->first();

                $oldAmount = $importedEntry ? (float) $importedEntry->amount : 0.0;

                if ($newOpeningDebt > 0) {
                    if ($importedEntry) {
                        $importedEntry->amount = $newOpeningDebt;
                        $importedEntry->description = sprintf(
                            'Saldo inicial editado manualmente: %.2f€ (anterior %.2f€)',
                            $newOpeningDebt,
                            $oldAmount
                        );
                        $importedEntry->save();
                    } else {
                        // No imported entry — create one. New entries go at the end of the
                        // chain; recalculateBalancesFor will fix balance_after afterwards.
                        CancellationDebtBalance::create([
                            'user_id' => $user->id,
                            'entry_type' => 'imported',
                            'amount' => $newOpeningDebt,
                            'balance_after' => $newOpeningDebt, // placeholder, recalculated below
                            'description' => sprintf('Saldo inicial criado manualmente: %.2f€', $newOpeningDebt),
                            'commission_id' => null,
                            'performed_by' => Auth::id(),
                        ]);
                    }
                } elseif ($importedEntry) {
                    // Remove the entry entirely if setting to 0.
                    $importedEntry->delete();
                }

                CancellationDebtBalance::recalculateBalancesFor($user->id);
                $changes['opening_debt'] = $newOpeningDebt;
                Log::info("Manual opening debt update for user {$user->id}: {$oldAmount}€ → {$newOpeningDebt}€ by " . Auth::user()->name);
            }

            // --- RETENTION FUND opening ---
            if ($newOpeningRetention !== null) {
                $oldRetention = (float) ($user->opening_retention_fund ?? 0);
                $user->opening_retention_fund = $newOpeningRetention;
                $user->save();
                $changes['opening_retention'] = $newOpeningRetention;
                Log::info("Manual opening retention fund update for user {$user->id}: {$oldRetention}€ → {$newOpeningRetention}€ by " . Auth::user()->name);
            }

            // Return fresh state so the UI can update without a full reload.
            $debtBalance = CancellationDebtBalance::latestBalanceFor($user->id);
            $retentionTotal = RetentionFund::forUser($user->fresh());
            $openingDebt = self::openingDebtFor($user->id);

            return response()->json([
                'success' => true,
                'message' => 'Saldos iniciais atualizados com sucesso.',
                'opening_debt' => round($openingDebt, 2),
                'opening_credit' => self::openingCreditFor($user->id),
                'opening_retention_fund' => round((float) $user->opening_retention_fund, 2),
                'debt_balance' => round((float) $debtBalance, 2),
                'retention_fund' => round($retentionTotal, 2),
            ]);
        });
    }

    /**
     * LF-100722 — the opening DEBT is the latest `imported` entry with a positive
     * amount. A negative `imported` entry is an opening CREDIT (the company owes
     * the consultant, LF-1651) and is reported apart, read-only.
     */
    private static function openingDebtFor(int $userId): float
    {
        return (float) (CancellationDebtBalance::where('user_id', $userId)
            ->where('entry_type', 'imported')
            ->where('amount', '>', 0)
            ->orderByDesc('id')
            ->value('amount') ?? 0);
    }

    /** The opening credit, as a positive amount owed to the consultant. */
    private static function openingCreditFor(int $userId): float
    {
        return round(-(float) CancellationDebtBalance::where('user_id', $userId)
            ->where('entry_type', 'imported')
            ->where('amount', '<', 0)
            ->sum('amount'), 2);
    }

    /**
     * Inertia page for viewing and managing a user's cancellation debt.
     */
    public function page(User $user)
    {
        $debtBalance = CancellationDebtBalance::latestBalanceFor($user->id);
        $openingRetention = (float) ($user->opening_retention_fund ?? 0);
        $retentionFund = RetentionFund::forUser($user);
        $ledger = CancellationDebtBalance::where('user_id', $user->id)
            ->with('performedBy:id,name')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $openingDebt = self::openingDebtFor($user->id);

        [$commissionHistory, $totalReceivable] = $this->commissionHistoryFor($user);

        return Inertia::render('Comissoes/CancellationDebt', [
            'agent' => ['id' => $user->id, 'name' => $user->name],
            'debt_balance' => round((float) $debtBalance, 2),
            'retention_fund' => round((float) $retentionFund, 2),
            'opening_debt' => round($openingDebt, 2),
            'opening_credit' => self::openingCreditFor($user->id),
            'opening_retention_fund' => round($openingRetention, 2),
            'total_receivable' => $totalReceivable,
            'commission_history' => $commissionHistory,
            'ledger' => $ledger,
            // LF-1140 — the agent's receipts in «em processo de anulação» and
            // «recibos anulados», with the Multibanco reference Real Vida
            // issued, so finance can pass it on. CEO/FD-only route group.
            'mb_receipts' => \App\Support\PolicyMbReceipts::forOwner($user->id),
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

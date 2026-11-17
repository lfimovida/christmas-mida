<?php

namespace App\Http\Controllers;

use App\Models\SalaryPayment;
use App\Models\User;
use App\Services\DocumentStorageService;
use App\Support\PayFlags;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use ZipArchive;

class SalaryPaymentController extends Controller
{
    /**
     * List salary payments with filters
     */
    public function index(Request $request)
    {
        // Only financial role can access
        $user = Auth::user();
        if (!$user->hasAnyRole(['FinancialDirector', 'CEO'])) {
            abort(403, 'Apenas a Direção Financeira e o CEO podem aceder aos pagamentos de salários.');
        }

        $validated = $request->validate([
            'user_id' => 'nullable|exists:users,id',
            'month' => 'nullable|integer|min:1|max:12',
            'year' => 'nullable|integer|min:2000|max:2100',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'is_paid' => 'nullable|boolean',
        ]);

        $query = SalaryPayment::with(['user', 'receiptDocument', 'paidBy', 'createdBy']);

        // Filter by user
        if (isset($validated['user_id'])) {
            $query->where('user_id', $validated['user_id']);
        }

        // Filter by month/year
        if (isset($validated['month'])) {
            $query->where('month', $validated['month']);
        }
        if (isset($validated['year'])) {
            $query->where('year', $validated['year']);
        }

        // Filter by date range
        if (isset($validated['start_date']) || isset($validated['end_date'])) {
            $query->dateRange(
                $validated['start_date'] ?? '2000-01-01',
                $validated['end_date'] ?? '2100-12-31'
            );
        }

        // Filter by payment status
        if (isset($validated['is_paid'])) {
            $query->where('is_paid', $validated['is_paid']);
        }

        $salaryPayments = $query->orderBy('year', 'desc')
            ->orderBy('month', 'desc')
            ->orderBy('created_at', 'desc')
            ->paginate(50);

        // Transform the paginated data to ensure receipt information is included
        $transformedData = $salaryPayments->getCollection()->map(function ($payment) {
            return [
                'id' => $payment->id,
                'user_id' => $payment->user_id,
                'month' => $payment->month,
                'year' => $payment->year,
                'amount' => (float) $payment->amount,
                'is_paid' => $payment->is_paid,
                'paid_at' => $payment->paid_at,
                'notes' => $payment->notes,
                'has_receipt' => $payment->hasReceipt(),
                'receipt_document' => $payment->receiptDocument ? [
                    'id' => $payment->receiptDocument->id,
                    'name' => $payment->receiptDocument->name,
                ] : null,
                'created_at' => $payment->created_at,
                'updated_at' => $payment->updated_at,
            ];
        });

        return response()->json([
            'data' => $transformedData,
            'current_page' => $salaryPayments->currentPage(),
            'last_page' => $salaryPayments->lastPage(),
            'per_page' => $salaryPayments->perPage(),
            'total' => $salaryPayments->total(),
        ]);
    }

    /**
     * Create salary payment record
     */
    public function store(Request $request)
    {
        // Only financial role can create
        $user = Auth::user();
        if (!$user->hasAnyRole(['FinancialDirector', 'CEO'])) {
            abort(403, 'Apenas a Direção Financeira e o CEO podem criar pagamentos de salários.');
        }

        $validated = $request->validate([
            'user_id' => 'required|exists:users,id',
            'month' => 'required|integer|min:1|max:12',
            'year' => 'required|integer|min:2000|max:2100',
            'amount' => 'required|numeric|min:0.01',
            'notes' => 'nullable|string|max:1000',
        ], [
            'user_id.required' => 'Utilizador é obrigatório',
            'user_id.exists' => 'Utilizador não encontrado',
            'month.required' => 'Mês é obrigatório',
            'month.integer' => 'Mês deve ser um número entre 1 e 12',
            'month.min' => 'Mês deve ser entre 1 e 12',
            'month.max' => 'Mês deve ser entre 1 e 12',
            'year.required' => 'Ano é obrigatório',
            'amount.required' => 'Valor é obrigatório',
            'amount.numeric' => 'Valor deve ser um número',
            'amount.min' => 'Valor deve ser maior que zero',
        ]);

        // LF-1393 — só se lança salário a quem tem «recebe salário» ligado
        // nesse mês. Os lançamentos que já existem não mudam.
        $target = User::findOrFail($validated['user_id']);
        if (!PayFlags::receivesSalary($target, (int) $validated['year'], (int) $validated['month'])) {
            return response()->json([
                'success' => false,
                'message' => "{$target->name} não recebe salário em {$validated['month']}/{$validated['year']} («recebe salário» desligado na ficha).",
            ], 422);
        }

        try {
            DB::beginTransaction();

            // Check if salary payment already exists for this user/month/year
            $existing = SalaryPayment::where('user_id', $validated['user_id'])
                ->where('month', $validated['month'])
                ->where('year', $validated['year'])
                ->first();

            if ($existing) {
                return response()->json([
                    'success' => false,
                    'message' => 'Já existe um pagamento de salário para este utilizador no mês/ano especificado',
                ], 400);
            }

            $salaryPayment = SalaryPayment::create([
                'user_id' => $validated['user_id'],
                'month' => $validated['month'],
                'year' => $validated['year'],
                'amount' => $validated['amount'],
                'notes' => $validated['notes'] ?? null,
                'created_by' => $user->id,
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Pagamento de salário criado com sucesso',
                'salary_payment' => $salaryPayment->load(['user', 'createdBy']),
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error creating salary payment: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'Erro ao criar pagamento de salário: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Upload receipt for salary payment
     */
    public function uploadReceipt(Request $request, $salary)
    {
        // Only financial role can upload
        $user = Auth::user();
        if (!$user->hasAnyRole(['FinancialDirector', 'CEO'])) {
            abort(403, 'Apenas a Direção Financeira e o CEO podem carregar recibos de salário.');
        }

        // Manually resolve the salary payment
        $salaryPayment = SalaryPayment::find($salary);
        if (!$salaryPayment) {
            abort(404, 'Salary payment not found');
        }

        $validated = $request->validate([
            'file' => [
                'required',
                'file',
                'mimes:pdf,jpg,jpeg,png',
                'max:16384', // 16MB max
            ],
            'amount' => 'required|numeric|min:0.01', // Amount is REQUIRED when uploading receipt
        ], [
            'file.required' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'file.file' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'file.mimes' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'file.max' => 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            'amount.required' => 'Valor é obrigatório ao carregar recibo',
            'amount.numeric' => 'Valor deve ser um número',
            'amount.min' => 'Valor deve ser maior que zero',
        ]);

        try {
            DB::beginTransaction();

            // Update amount if provided
            if (isset($validated['amount'])) {
                $salaryPayment->amount = $validated['amount'];
                $salaryPayment->save();
            }

            // Store encrypted document
            $document = DocumentStorageService::storeSalaryReceipt(
                $request->file('file'),
                $salaryPayment
            );

            // Update document_id directly on the model
            $salaryPayment->document_id = $document->id;
            $salaryPayment->save();

            DB::commit();

            // Reload with relationships
            $salaryPayment->refresh();
            $salaryPayment->load('receiptDocument');

            // Reload the salary payment with all relationships
            $salaryPayment->refresh();
            $salaryPayment->load('receiptDocument');

            return response()->json([
                'success' => true,
                'message' => 'Recibo de salário carregado com sucesso',
                'salary_payment' => [
                    'id' => $salaryPayment->id,
                    'has_receipt' => $salaryPayment->hasReceipt(),
                    'receipt_document' => $salaryPayment->receiptDocument ? [
                        'id' => $salaryPayment->receiptDocument->id,
                        'name' => $salaryPayment->receiptDocument->name,
                    ] : null,
                ],
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error uploading salary receipt: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'Erro ao carregar recibo: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * LF-286 — os pagamentos de salário do próprio utilizador interno.
     * Só user_id = utilizador autenticado: não há parâmetro que escolha outra pessoa.
     */
    public function myPayments()
    {
        $payments = SalaryPayment::with('receiptDocument')
            ->where('user_id', Auth::id())
            ->orderBy('year', 'desc')
            ->orderBy('month', 'desc')
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(fn ($payment) => [
                'id' => $payment->id,
                'month' => $payment->month,
                'year' => $payment->year,
                'amount' => (float) $payment->amount,
                'is_paid' => (bool) $payment->is_paid,
                'paid_at' => $payment->paid_at,
                'has_receipt' => $payment->hasReceipt(),
            ]);

        return response()->json(['data' => $payments]);
    }

    /**
     * LF-286 — o recibo de salário do próprio utilizador. Um pagamento de outra
     * pessoa responde 404, igual a um que não existe, para não confirmar ids.
     * As rotas da Direção Financeira (/api/salaries) não mudam.
     */
    public function downloadOwnReceipt($salary)
    {
        $salaryPayment = SalaryPayment::with('receiptDocument')
            ->where('user_id', Auth::id())
            ->find($salary);
        if (!$salaryPayment || !$salaryPayment->hasReceipt() || !$salaryPayment->receiptDocument) {
            abort(404, 'Recibo não encontrado');
        }

        try {
            $fileData = DocumentStorageService::getFileStream($salaryPayment->receiptDocument);
            // Sem aspas nem quebras de linha no cabeçalho.
            $fileName = str_replace(['"', "\r", "\n"], '', $salaryPayment->receiptDocument->name ?? '') ?: 'recibo.pdf';

            return response($fileData['contents'], 200)
                ->header('Content-Type', $fileData['mime_type'])
                ->header('Content-Disposition', 'attachment; filename="' . $fileName . '"');
        } catch (\Exception $e) {
            Log::error('Error downloading own salary receipt: ' . $e->getMessage());
            abort(500, 'Error downloading receipt');
        }
    }

    /**
     * View receipt (secure)
     */
    public function viewReceipt($salary)
    {
        // Only financial role and CEO can view
        $user = Auth::user();
        if (!$user->hasAnyRole(['FinancialDirector', 'CEO'])) {
            abort(403, 'Apenas a Direção Financeira e o CEO podem ver recibos de salário.');
        }

        // Manually resolve the salary payment with receipt document
        $salaryPayment = SalaryPayment::with('receiptDocument')->find($salary);
        if (!$salaryPayment) {
            abort(404, 'Salary payment not found');
        }

        if (!$salaryPayment->hasReceipt()) {
            abort(404, 'Receipt not found');
        }

        try {
            $fileData = DocumentStorageService::getFileStream($salaryPayment->receiptDocument);
            $fileName = $salaryPayment->receiptDocument->name ?? 'receipt.pdf';
            
            return response($fileData['contents'], 200)
                ->header('Content-Type', $fileData['mime_type'])
                ->header('Content-Disposition', 'inline; filename="' . $fileName . '"');
        } catch (\Exception $e) {
            Log::error('Error viewing salary receipt: ' . $e->getMessage());
            abort(500, 'Error loading receipt');
        }
    }

    /**
     * Download receipt (secure)
     */
    public function downloadReceipt($salary)
    {
        // Only financial role and CEO can download
        $user = Auth::user();
        if (!$user->hasAnyRole(['FinancialDirector', 'CEO'])) {
            abort(403, 'Apenas a Direção Financeira e o CEO podem descarregar recibos de salário.');
        }

        // Manually resolve the salary payment with receipt document
        $salaryPayment = SalaryPayment::with('receiptDocument')->find($salary);
        if (!$salaryPayment) {
            abort(404, 'Salary payment not found');
        }

        if (!$salaryPayment->hasReceipt()) {
            abort(404, 'Receipt not found');
        }

        try {
            $fileData = DocumentStorageService::getFileStream($salaryPayment->receiptDocument);
            $fileName = $salaryPayment->receiptDocument->name ?? 'receipt.pdf';
            
            return response($fileData['contents'], 200)
                ->header('Content-Type', $fileData['mime_type'])
                ->header('Content-Disposition', 'attachment; filename="' . $fileName . '"');
        } catch (\Exception $e) {
            Log::error('Error downloading salary receipt: ' . $e->getMessage());
            abort(500, 'Error downloading receipt');
        }
    }

    /**
     * Delete salary receipt
     */
    public function deleteReceipt($salary)
    {
        // Only financial role and CEO can delete
        $user = Auth::user();
        if (!$user->hasAnyRole(['FinancialDirector', 'CEO'])) {
            abort(403, 'Apenas a Direção Financeira e o CEO podem eliminar recibos de salário.');
        }

        // Manually resolve the salary payment
        $salaryPayment = SalaryPayment::find($salary);
        if (!$salaryPayment) {
            return response()->json([
                'success' => false,
                'message' => 'Salary payment not found',
            ], 404);
        }

        if (!$salaryPayment->hasReceipt()) {
            return response()->json([
                'success' => false,
                'message' => 'Receipt not found',
            ], 404);
        }

        try {
            DB::beginTransaction();

            // Delete document and file
            // LF-100724 — recusado pelo disco: não se apaga a referência e diz-se.
            if ($salaryPayment->document_id && $salaryPayment->receiptDocument
                && ! DocumentStorageService::deleteDocument($salaryPayment->receiptDocument)) {
                throw new \RuntimeException('Não foi possível apagar o ficheiro. Tente novamente; se voltar a acontecer, contacte o suporte.');
            }

            // Clear document reference
            $salaryPayment->update(['document_id' => null]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Recibo eliminado com sucesso',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error deleting salary receipt: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'Erro ao eliminar recibo: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Update salary payment
     */
    public function update(Request $request, SalaryPayment $salaryPayment)
    {
        // Only financial role can update
        $user = Auth::user();
        if (!$user->hasAnyRole(['FinancialDirector', 'CEO'])) {
            abort(403, 'Apenas a Direção Financeira e o CEO podem atualizar pagamentos de salários.');
        }

        $validated = $request->validate([
            'amount' => 'sometimes|numeric|min:0.01',
            'notes' => 'nullable|string|max:1000',
        ]);

        try {
            $salaryPayment->update($validated);

            return response()->json([
                'success' => true,
                'message' => 'Pagamento de salário atualizado com sucesso',
                'salary_payment' => $salaryPayment->fresh(['user', 'receiptDocument']),
            ]);
        } catch (\Exception $e) {
            Log::error('Error updating salary payment: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'Erro ao atualizar pagamento de salário: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Mark salary payment as paid
     */
    public function markPaid($salary)
    {
        // Only financial role can mark as paid
        $user = Auth::user();
        if (!$user->hasAnyRole(['FinancialDirector', 'CEO'])) {
            abort(403, 'Apenas a Direção Financeira e o CEO podem marcar pagamentos de salários como pagos.');
        }

        // Manually resolve the salary payment
        $salaryPayment = SalaryPayment::find($salary);
        if (!$salaryPayment) {
            return response()->json([
                'success' => false,
                'message' => 'Salary payment not found',
            ], 404);
        }

        try {
            $salaryPayment->markAsPaid($user->id);

            return response()->json([
                'success' => true,
                'message' => 'Pagamento de salário marcado como pago',
                'salary_payment' => $salaryPayment->fresh(['paidBy']),
            ]);
        } catch (\Exception $e) {
            Log::error('Error marking salary payment as paid: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'Erro ao marcar como pago: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Mark salary payment as unpaid
     */
    public function markUnpaid(SalaryPayment $salaryPayment)
    {
        // Only financial role can mark as unpaid
        $user = Auth::user();
        if (!$user->hasAnyRole(['FinancialDirector', 'CEO'])) {
            abort(403, 'Apenas a Direção Financeira e o CEO podem marcar pagamentos de salários como não pagos.');
        }

        try {
            $salaryPayment->markAsUnpaid();

            return response()->json([
                'success' => true,
                'message' => 'Pagamento de salário marcado como não pago',
                'salary_payment' => $salaryPayment->fresh(),
            ]);
        } catch (\Exception $e) {
            Log::error('Error marking salary payment as unpaid: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'Erro ao marcar como não pago: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Bulk mark salary payments as paid
     */
    public function bulkMarkPaid(Request $request)
    {
        // Only financial role can bulk mark as paid
        $user = Auth::user();
        if (!$user->hasAnyRole(['FinancialDirector', 'CEO'])) {
            abort(403, 'Apenas a Direção Financeira e o CEO podem marcar vários pagamentos de salários como pagos.');
        }

        $validated = $request->validate([
            'salary_payment_ids' => 'required|array',
            'salary_payment_ids.*' => 'exists:salary_payments,id',
        ]);

        try {
            DB::beginTransaction();

            $salaryPayments = SalaryPayment::whereIn('id', $validated['salary_payment_ids'])->get();

            $successCount = 0;
            foreach ($salaryPayments as $salaryPayment) {
                $salaryPayment->markAsPaid($user->id);
                $successCount++;
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => "{$successCount} pagamentos de salário marcados como pagos",
                'success_count' => $successCount,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error bulk marking salary payments as paid: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'Erro ao marcar pagamentos como pagos: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Export receipts as ZIP
     */
    public function exportReceipts(Request $request)
    {
        // Only financial role can export receipts
        $user = Auth::user();
        if (!$user->hasAnyRole(['FinancialDirector', 'CEO'])) {
            abort(403, 'Apenas a Direção Financeira e o CEO podem exportar recibos.');
        }

        $validated = $request->validate([
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'user_id' => 'nullable|exists:users,id',
            'is_paid' => 'nullable|boolean',
        ]);

        try {
            $query = SalaryPayment::with(['receiptDocument', 'user']);

            // Filter by date range
            if (isset($validated['start_date']) || isset($validated['end_date'])) {
                $startDate = $validated['start_date'] ?? '2000-01-01';
                $endDate = $validated['end_date'] ?? '2100-12-31';
                $query->dateRange($startDate, $endDate);
            }

            // Filter by user
            if (isset($validated['user_id'])) {
                $query->where('user_id', $validated['user_id']);
            }

            // Filter by payment status
            if (isset($validated['is_paid'])) {
                $query->where('is_paid', $validated['is_paid']);
            }

            // Only get payments with receipts
            $query->whereNotNull('document_id');

            $salaryPayments = $query->get();

            // Create ZIP file
            $zipPath = storage_path('app/temp/salary_receipts_' . now()->format('YmdHis') . '.zip');
            $zipDir = dirname($zipPath);
            if (!is_dir($zipDir)) {
                mkdir($zipDir, 0755, true);
            }

            $zip = new ZipArchive();
            if ($zip->open($zipPath, ZipArchive::CREATE) !== TRUE) {
                throw new \Exception('Cannot create ZIP file');
            }

            foreach ($salaryPayments as $salaryPayment) {
                if (!$salaryPayment->hasReceipt()) {
                    continue;
                }

                try {
                    $fileData = DocumentStorageService::getFileStream($salaryPayment->receiptDocument);
                    $fileName = sprintf(
                        '%s_%02d_%d_receipt.%s',
                        str_replace(' ', '_', $salaryPayment->user->name),
                        $salaryPayment->month,
                        $salaryPayment->year,
                        pathinfo($salaryPayment->receiptDocument->name, PATHINFO_EXTENSION) ?: 'pdf'
                    );
                    $zip->addFromString($fileName, $fileData['contents']);
                } catch (\Exception $e) {
                    Log::warning("Skipping receipt for salary payment {$salaryPayment->id}: " . $e->getMessage());
                }
            }

            $zip->close();

            return response()->download($zipPath)->deleteFileAfterSend(true);
        } catch (\Exception $e) {
            Log::error('Error exporting salary receipts: ' . $e->getMessage());
            abort(500, 'Error exporting receipts');
        }
    }
}

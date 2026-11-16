<?php

namespace App\Http\Controllers;

use App\Models\Commission;
use App\Models\CommissionReceipt;
use App\Models\CommissionStatus;
use App\Services\DocumentStorageService;
use App\Services\MockModeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

class CommissionReceiptController extends Controller
{
    /**
     * Check if user can access this commission
     */
    private function canAccessCommission(Commission $commission): bool
    {
        $user = Auth::guard('web')->user();
        
        if (!$user) {
            Log::warning('canAccessCommission: No authenticated user');
            return false;
        }
        
        // Ensure commission has user_id
        if (!$commission->user_id) {
            Log::warning('canAccessCommission: Commission has no user_id', [
                'commission_id' => $commission->id,
            ]);
            return false;
        }

        // Log for debugging
        Log::info('canAccessCommission check', [
            'user_id' => $user->id,
            'commission_id' => $commission->id,
            'commission_user_id' => $commission->user_id,
            'user_id_type' => gettype($user->id),
            'commission_user_id_type' => gettype($commission->user_id),
            'ids_match' => (int)$commission->user_id === (int)$user->id,
        ]);

        // Financial role and CEO can access all commissions
        if ($user->hasAnyRole(['FinancialDirector', 'CEO'])) {
            Log::info('canAccessCommission: FinancialDirector/CEO access granted');
            return true;
        }

        // User can access their own commissions (use loose comparison to handle type differences)
        if ((int)$commission->user_id === (int)$user->id) {
            Log::info('canAccessCommission: Own commission access granted');
            return true;
        }

        // Team directors and CreditTeamManager can see their team's commissions
        if ($user->hasAnyRole(['TeamDirector', 'JuniorDistrictDirector', 'Coordinator', 'NationalCoordinator', 'CEO', 'CreditTeamManager'])) {
            $teamMemberIds = $user->getTeamMembers()->pluck('id')->toArray();
            $hasAccess = in_array((int)$commission->user_id, array_map('intval', $teamMemberIds));
            Log::info('canAccessCommission: Team director check', [
                'team_member_ids' => $teamMemberIds,
                'has_access' => $hasAccess,
            ]);
            return $hasAccess;
        }

        Log::warning('canAccessCommission: Access denied', [
            'user_id' => $user->id,
            'commission_user_id' => $commission->user_id,
        ]);
        return false;
    }

    /**
     * Upload receipt for a commission
     * Accepts both integer IDs (for real commissions) and string IDs (for mock commissions)
     */
    public function upload(Request $request, $commissionId)
    {
        $user = Auth::guard('web')->user();
        $user_role = $user->getRoleNames()->first();
        
        // Check if this is a mock commission (for Trainee users)
        if (is_string($commissionId) && str_starts_with($commissionId, 'mock_commission_') && MockModeService::isMockModeEnabled() && $user_role == 'Trainee') {
            // Handle mock commission receipt upload
            $validated = $request->validate([
                'file' => [
                    'required',
                    'file',
                    'mimes:pdf,jpg,jpeg,png',
                    'max:16384', // 16MB max
                ],
            ], [
                'file.required' => 'É necessário selecionar um ficheiro.',
                'file.file' => 'O ficheiro não foi carregado corretamente. Tente novamente.',
                'file.mimes' => 'Tipo de ficheiro inválido. Use PDF, JPG ou PNG.',
                'file.max' => 'O ficheiro excede o tamanho máximo de 16MB.',
            ]);

            // Store mock receipt in session (don't store actual file)
            $receiptData = [
                'file_name' => $request->file('file')->getClientOriginalName(),
                'size' => $request->file('file')->getSize(),
                'mime_type' => $request->file('file')->getMimeType(),
                'user_id' => $user->id,
            ];

            MockModeService::storeMockCommissionReceipt($commissionId, $receiptData);

            return response()->json([
                'success' => true,
                'message' => 'Recibo (Modo de Treino) carregado com sucesso!',
                'is_mock' => true,
            ]);
        }

        // For real commissions, find the Commission model
        $commission = Commission::findOrFail($commissionId);
        
        // Ensure commission is fresh from database
        $commission->refresh();
        
        // Fail-safe: Ensure we're NOT in mock mode before database operations
        MockModeService::ensureNotMockMode();
        
        // Log for debugging
        Log::info('Commission receipt upload attempt', [
            'commission_id' => $commission->id,
            'commission_user_id' => $commission->user_id,
            'authenticated_user_id' => Auth::id(),
            'commission_exists' => $commission->exists,
        ]);
        
        // Check access
        if (!$this->canAccessCommission($commission)) {
            abort(403, 'Não tem permissão para aceder a esta comissão.');
        }

        // Only consultant can upload their own; financial and CEO can upload any
        if (!$user->hasAnyRole(['FinancialDirector', 'CEO']) && (int)$commission->user_id !== (int)$user->id) {
            abort(403, 'Só pode carregar recibos das suas próprias comissões.');
        }

        // Prevent editing receipt if commission is already paid
        if ($commission->isPaid()) {
            return response()->json([
                'success' => false,
                'message' => 'Não é possível editar o recibo de uma comissão já paga.',
            ], 400);
        }

        $validated = $request->validate([
            'file' => [
                'required',
                'file',
                'mimes:pdf,jpg,jpeg,png',
                'max:16384', // 16MB max
            ],
        ], [
            'file.required' => 'É necessário selecionar um ficheiro.',
            'file.file' => 'O ficheiro não foi carregado corretamente. Tente novamente.',
            'file.mimes' => 'Tipo de ficheiro inválido. Use PDF, JPG ou PNG.',
            'file.max' => 'O ficheiro excede o tamanho máximo de 16MB.',
        ]);

        try {
            DB::beginTransaction();

            // Check if receipt already exists and delete old document
            $existingReceipt = $commission->receipt;
            if ($existingReceipt && $existingReceipt->document_id) {
                DocumentStorageService::deleteDocument($existingReceipt->document);
            }

            // Store encrypted document
            $document = DocumentStorageService::storeCommissionReceipt(
                $request->file('file'),
                $commission
            );

            // Create or update commission receipt record
            $receipt = CommissionReceipt::updateOrCreate(
                ['commission_id' => $commission->id],
                [
                    'user_id' => $commission->user_id,
                    'document_id' => $document->id,
                    'file_name' => $request->file('file')->getClientOriginalName(),
                    'path' => $document->path,
                    'bucket' => 'private', // Private storage
                ]
            );

            // Update commission status from pending-receipt to pending-payment
            $pendingPaymentStatus = CommissionStatus::where('slug', 'pending-payment')->first();
            if ($pendingPaymentStatus && $commission->commissionStatus->slug === 'pending-receipt') {
                $oldStatus = $commission->commissionStatus;
                $commission->update(['commission_status_id' => $pendingPaymentStatus->id]);
                $commission->refresh();
                
                // Send commission status changed notification
                try {
                    \App\Services\EmailNotificationService::send('commission_status_changed', [
                        'commission_id' => $commission->id,
                        'old_status' => $oldStatus->name ?? null,
                        'new_status' => $pendingPaymentStatus->name,
                        'month' => $commission->month,
                        'year' => $commission->year,
                    ], $commission);
                } catch (\Exception $e) {
                    \Illuminate\Support\Facades\Log::warning('Failed to send commission status changed notification: ' . $e->getMessage());
                }
            }

            // LF-242: when the consultant inserts their own receipt, notify the
            // Direção Financeira (Liliana, role FinancialDirector) so she can follow
            // up on the payment. Only fires for the commission owner uploading — not
            // for a FinancialDirector/CEO managing someone else's receipt.
            if ((int) $commission->user_id === (int) $user->id) {
                try {
                    \App\Services\EmailNotificationService::send('commission_receipt_uploaded', [
                        'commission_id' => $commission->id,
                        'consultant_name' => $user->name,
                        'agent_code' => $user->agent_code,
                        'month' => $commission->month,
                        'year' => $commission->year,
                        'file_name' => $receipt->file_name,
                        // upload() is also the replace path, so the same email fires again
                        // when a consultant swaps a wrong PDF for the right one. Tell the
                        // Direção Financeira which of the two it is — two identical "Novo
                        // Recibo Inserido" subjects for one commission read as a duplicate.
                        'is_replacement' => $existingReceipt !== null,
                    ], $commission);
                } catch (\Exception $e) {
                    \Illuminate\Support\Facades\Log::warning('Failed to send commission receipt uploaded notification: ' . $e->getMessage());
                }
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Recibo carregado com sucesso',
                'receipt' => [
                    'id' => $receipt->id,
                    'has_receipt' => true,
                    'file_name' => $receipt->file_name,
                ],
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error uploading commission receipt: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'Erro ao carregar recibo: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * View receipt (secure)
     */
    public function view($commissionId)
    {
        $commission = Commission::findOrFail($commissionId);

        // Check access
        if (!$this->canAccessCommission($commission)) {
            abort(403, 'Não tem permissão para aceder a esta comissão.');
        }

        $receipt = $commission->receipt;
        if (!$receipt || !$receipt->document_id) {
            abort(404, 'Receipt not found');
        }

        try {
            $fileData = DocumentStorageService::getFileStream($receipt->document);
            
            return response($fileData['contents'], 200)
                ->header('Content-Type', $fileData['mime_type'])
                ->header('Content-Disposition', 'inline; filename="' . $receipt->file_name . '"');
        } catch (\Exception $e) {
            Log::error('Error viewing commission receipt: ' . $e->getMessage());
            abort(500, 'Error loading receipt');
        }
    }

    /**
     * Download receipt (secure)
     */
    public function download($commissionId)
    {
        $commission = Commission::findOrFail($commissionId);

        // Check access
        if (!$this->canAccessCommission($commission)) {
            abort(403, 'Não tem permissão para aceder a esta comissão.');
        }

        $receipt = $commission->receipt;
        if (!$receipt || !$receipt->document_id) {
            abort(404, 'Receipt not found');
        }

        try {
            $fileData = DocumentStorageService::getFileStream($receipt->document);
            
            return response($fileData['contents'], 200)
                ->header('Content-Type', $fileData['mime_type'])
                ->header('Content-Disposition', 'attachment; filename="' . $receipt->file_name . '"');
        } catch (\Exception $e) {
            Log::error('Error downloading commission receipt: ' . $e->getMessage());
            abort(500, 'Error downloading receipt');
        }
    }

    /**
     * Delete receipt
     */
    public function delete($commissionId)
    {
        $commission = Commission::findOrFail($commissionId);

        // Check access
        if (!$this->canAccessCommission($commission)) {
            abort(403, 'Não tem permissão para aceder a esta comissão.');
        }

        // LF-100679 — apagar tem a regra do upload(): o próprio, a Direção
        // Financeira ou o CEO. As chefias veem o recibo da equipa
        // (canAccessCommission) mas não o apagam.
        $user = Auth::guard('web')->user();
        if (!$user->hasAnyRole(['FinancialDirector', 'CEO']) && (int)$commission->user_id !== (int)$user->id) {
            abort(403, 'Só pode apagar recibos das suas próprias comissões.');
        }

        // LF-100421 — o recibo de uma comissão paga não se apaga: apagar
        // repunha «Pendente de Recibo» e, tirado o último recibo pago, o mês
        // deixava de estar fechado e podia ser regenerado. Mesma regra do
        // upload(). Para desfazer um pagamento há «Marcar como não paga»
        // (volta a «Pendente de Pagamento», com o recibo).
        if ($commission->isPaid()) {
            return response()->json([
                'success' => false,
                'message' => 'Não é possível apagar o recibo de uma comissão já paga.',
            ], 400);
        }

        $receipt = $commission->receipt;
        if (!$receipt) {
            return response()->json([
                'success' => false,
                'message' => 'Recibo não encontrado.',
            ], 404);
        }

        try {
            DB::beginTransaction();

            // Delete document and file
            // LF-100724 — um ficheiro que o disco recusa apagar desfaz tudo (o
            // estado da comissão não volta atrás com o recibo ainda lá).
            if ($receipt->document_id && $receipt->document
                && ! DocumentStorageService::deleteDocument($receipt->document)) {
                throw new \RuntimeException('Não foi possível apagar o ficheiro. Tente novamente; se voltar a acontecer, contacte o suporte.');
            }

            // Update commission status back to pending-receipt
            $pendingReceiptStatus = CommissionStatus::where('slug', 'pending-receipt')->first();
            if ($pendingReceiptStatus) {
                $oldStatus = $commission->commissionStatus;
                $commission->update(['commission_status_id' => $pendingReceiptStatus->id]);
                $commission->refresh();
                
                // Send commission status changed notification
                try {
                    \App\Services\EmailNotificationService::send('commission_status_changed', [
                        'commission_id' => $commission->id,
                        'old_status' => $oldStatus->name ?? null,
                        'new_status' => $pendingReceiptStatus->name,
                        'month' => $commission->month,
                        'year' => $commission->year,
                    ], $commission);
                } catch (\Exception $e) {
                    \Illuminate\Support\Facades\Log::warning('Failed to send commission status changed notification: ' . $e->getMessage());
                }
            }

            // Delete receipt record
            $receipt->delete();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Recibo eliminado com sucesso',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error deleting commission receipt: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'Erro ao eliminar recibo: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Mark commission as paid
     */
    public function markPaid(Request $request, $commissionId)
    {
        // LF-100159 — o cargo primeiro, o registo depois. Com o findOrFail à
        // frente, quem não tem permissão recebia 404 num id inexistente e 403
        // num existente: um oráculo de existência de comissões para qualquer
        // autenticado. A rota já traz `role:CEO|FinancialDirector`; isto
        // mantém a mesma ordem na defesa em profundidade.
        $user = Auth::guard('web')->user();
        if (!$user || !$user->hasAnyRole(['FinancialDirector', 'CEO'])) {
            abort(403, 'Apenas a Direção Financeira e o CEO podem marcar comissões como pagas.');
        }

        $commission = Commission::findOrFail($commissionId);

        // Check if receipt exists
        if (!$commission->hasReceipt()) {
            return response()->json([
                'success' => false,
                'message' => 'É necessário carregar o recibo antes de marcar como paga.',
            ], 400);
        }

        try {
            DB::beginTransaction();

            $paidStatus = CommissionStatus::where('slug', 'paid')->first();
            if (!$paidStatus) {
                throw new \Exception('Paid status not found');
            }

            // Update commission status
            $oldStatus = $commission->commissionStatus;
            $commission->update(['commission_status_id' => $paidStatus->id]);
            $commission->refresh();
            
            // Send commission status changed notification
            try {
                \App\Services\EmailNotificationService::send('commission_status_changed', [
                    'commission_id' => $commission->id,
                    'old_status' => $oldStatus->name ?? null,
                    'new_status' => $paidStatus->name,
                    'month' => $commission->month,
                    'year' => $commission->year,
                ], $commission);
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::warning('Failed to send commission status changed notification: ' . $e->getMessage());
            }

            // Update receipt payment status
            $receipt = $commission->receipt;
            if ($receipt) {
                $receipt->markAsPaid($user->id);
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Comissão marcada como paga',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error marking commission as paid: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'Erro ao marcar como paga: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Mark commission as unpaid
     */
    public function markUnpaid($commissionId)
    {
        // LF-100159 — cargo antes do registo, pela mesma razão que markPaid.
        $user = Auth::user();
        if (!$user || !$user->hasAnyRole(['FinancialDirector', 'CEO'])) {
            abort(403, 'Apenas a Direção Financeira e o CEO podem marcar comissões como não pagas.');
        }

        $commission = Commission::findOrFail($commissionId);

        try {
            DB::beginTransaction();

            $pendingPaymentStatus = CommissionStatus::where('slug', 'pending-payment')->first();
            if (!$pendingPaymentStatus) {
                throw new \Exception('Pending payment status not found');
            }

            // Update commission status
            $oldStatus = $commission->commissionStatus;
            $commission->update(['commission_status_id' => $pendingPaymentStatus->id]);
            $commission->refresh();
            
            // Send commission status changed notification
            try {
                \App\Services\EmailNotificationService::send('commission_status_changed', [
                    'commission_id' => $commission->id,
                    'old_status' => $oldStatus->name ?? null,
                    'new_status' => $pendingPaymentStatus->name,
                    'month' => $commission->month,
                    'year' => $commission->year,
                ], $commission);
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::warning('Failed to send commission status changed notification: ' . $e->getMessage());
            }

            // Update receipt payment status
            $receipt = $commission->receipt;
            if ($receipt) {
                $receipt->markAsUnpaid();
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Comissão marcada como não paga',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error marking commission as unpaid: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'Erro ao marcar como não paga: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Bulk mark commissions as paid
     */
    public function bulkMarkPaid(Request $request)
    {
        // Only financial role can bulk mark as paid
        $user = Auth::user();
        if (!$user->hasAnyRole(['FinancialDirector', 'CEO'])) {
            abort(403, 'Apenas a Direção Financeira e o CEO podem marcar várias comissões como pagas.');
        }

        $validated = $request->validate([
            'commission_ids' => 'required|array',
            'commission_ids.*' => 'exists:commissions,id',
        ]);

        try {
            DB::beginTransaction();

            $paidStatus = CommissionStatus::where('slug', 'paid')->first();
            if (!$paidStatus) {
                throw new \Exception('Paid status not found');
            }

            // LF-100957 — commissionStatus is read below for the status email;
            // without eager-loading it, preventLazyLoading (on outside
            // production) threw on the second commission and the whole batch
            // rolled back with a 500.
            $commissions = Commission::whereIn('id', $validated['commission_ids'])
                ->with(['receipt', 'commissionStatus'])
                ->get();

            $successCount = 0;
            $failedCount = 0;

            foreach ($commissions as $commission) {
                // Check if receipt exists
                if (!$commission->hasReceipt()) {
                    $failedCount++;
                    continue;
                }

                // Update commission status
                $oldStatus = $commission->commissionStatus;
                $commission->update(['commission_status_id' => $paidStatus->id]);
                $commission->refresh();
                
                // Send commission status changed notification
                try {
                    \App\Services\EmailNotificationService::send('commission_status_changed', [
                        'commission_id' => $commission->id,
                        'old_status' => $oldStatus->name ?? null,
                        'new_status' => $paidStatus->name,
                        'month' => $commission->month,
                        'year' => $commission->year,
                    ], $commission);
                } catch (\Exception $e) {
                    \Illuminate\Support\Facades\Log::warning('Failed to send commission status changed notification: ' . $e->getMessage());
                }

                // Update receipt payment status
                if ($commission->receipt) {
                    $commission->receipt->markAsPaid($user->id);
                }

                $successCount++;
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => "{$successCount} comissões marcadas como pagas",
                'success_count' => $successCount,
                'failed_count' => $failedCount,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error bulk marking commissions as paid: ' . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'message' => 'Erro ao marcar comissões como pagas: ' . $e->getMessage(),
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
            'receipt_status' => 'nullable|in:with_receipt,without_receipt',
            'payment_status' => 'nullable|in:paid,unpaid',
        ]);

        try {
            $query = Commission::with(['receipt.document', 'user']);

            // Filter by date range
            if (isset($validated['start_date']) || isset($validated['end_date'])) {
                $query->where(function ($q) use ($validated) {
                    if (isset($validated['start_date'])) {
                        $q->whereRaw("STR_TO_DATE(CONCAT(year, '-', month, '-01'), '%Y-%m-%d') >= ?", [$validated['start_date']]);
                    }
                    if (isset($validated['end_date'])) {
                        $q->whereRaw("STR_TO_DATE(CONCAT(year, '-', month, '-01'), '%Y-%m-%d') <= ?", [$validated['end_date']]);
                    }
                });
            }

            // Filter by user
            if (isset($validated['user_id'])) {
                $query->where('user_id', $validated['user_id']);
            }

            // Filter by receipt status
            if ($validated['receipt_status'] === 'with_receipt') {
                $query->has('receipt');
            } elseif ($validated['receipt_status'] === 'without_receipt') {
                $query->doesntHave('receipt');
            }

            // Filter by payment status
            if (isset($validated['payment_status'])) {
                $statusSlug = $validated['payment_status'] === 'paid' ? 'paid' : 'pending-payment';
                $status = CommissionStatus::where('slug', $statusSlug)->first();
                if ($status) {
                    $query->where('commission_status_id', $status->id);
                }
            }

            $commissions = $query->get();

            // Create ZIP file
            $zipPath = storage_path('app/temp/receipts_' . now()->format('YmdHis') . '.zip');
            $zipDir = dirname($zipPath);
            if (!is_dir($zipDir)) {
                mkdir($zipDir, 0755, true);
            }

            $zip = new ZipArchive();
            if ($zip->open($zipPath, ZipArchive::CREATE) !== TRUE) {
                throw new \Exception('Cannot create ZIP file');
            }

            foreach ($commissions as $commission) {
                if (!$commission->receipt || !$commission->receipt->document_id || !$commission->receipt->document) {
                    continue;
                }

                try {
                    $fileData = DocumentStorageService::getFileStream($commission->receipt->document);
                    
                    // Get file extension from file_name or document name, fallback to pdf
                    $extension = 'pdf';
                    if ($commission->receipt->file_name) {
                        $ext = pathinfo($commission->receipt->file_name, PATHINFO_EXTENSION);
                        if ($ext) {
                            $extension = strtolower($ext);
                        }
                    } elseif ($commission->receipt->document && $commission->receipt->document->name) {
                        $ext = pathinfo($commission->receipt->document->name, PATHINFO_EXTENSION);
                        if ($ext) {
                            $extension = strtolower($ext);
                        }
                    }
                    
                    $fileName = sprintf(
                        '%s_%02d_%d_receipt.%s',
                        str_replace(' ', '_', $commission->user->name ?? 'unknown'),
                        $commission->month,
                        $commission->year,
                        $extension
                    );
                    $zip->addFromString($fileName, $fileData['contents']);
                } catch (\Exception $e) {
                    Log::warning("Skipping receipt for commission {$commission->id}: " . $e->getMessage());
                    continue;
                }
            }

            $zip->close();

            return response()->download($zipPath)->deleteFileAfterSend(true);
        } catch (\Exception $e) {
            Log::error('Error exporting receipts: ' . $e->getMessage());
            abort(500, 'Error exporting receipts');
        }
    }
}

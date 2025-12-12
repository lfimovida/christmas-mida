import { useState, useEffect } from 'react';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import DateRangeFilter from '@/Components/Comissoes/DateRangeFilter';
import SalaryReceiptUploader from './SalaryReceiptUploader';
import { formatarCurrency } from '@/lib/format-currency';
import { Calendar, Download, CheckCircle2, AlertCircle, Plus } from 'lucide-react';
import { handleToast } from '@/Components/toast';
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogFooter } from '@/Components/ui/dialog';
import { apiUrl } from '@/utils/apiUrl';

const getMonthName = (month) => {
    const months = [
        'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho',
        'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'
    ];
    return months[month - 1] || month;
};

const getStatus = (isPaid, hasReceipt) => {
    if (isPaid) {
        return 'paid';
    }
    if (hasReceipt) {
        return 'pending-payment';
    }
    return 'pending-receipt';
};

const translateStatus = (status) => {
    switch (status) {
        case 'pending-receipt': return 'Recibo Pendente';
        case 'pending-payment': return 'Pagamento Pendente';
        case 'paid': return 'Pago';
        default: return status;
    }
};

const getStatusColor = (isPaid, hasReceipt) => {
    if (isPaid) {
        return 'bg-green-50 border-green-200'; // Green for paid
    }
    if (hasReceipt) {
        return 'bg-yellow-50 border-yellow-200'; // Yellow for pending payment (has receipt)
    }
    return 'bg-red-50 border-red-200'; // Red for pending receipt (no receipt)
};

const getStatusBadgeColor = (status) => {
    switch (status) {
        case 'pending-receipt':
            return 'bg-red-200 text-red-700';
        case 'pending-payment':
            return 'bg-yellow-200 text-yellow-700';
        case 'paid':
            return 'bg-green-200 text-green-700';
        default:
            return 'bg-gray-200 text-gray-700';
    }
};

export default function SalaryPaymentList({ userId, userName }) {
    const [salaryPayments, setSalaryPayments] = useState([]);
    const [loading, setLoading] = useState(true);
    const [filters, setFilters] = useState({
        start_date: '',
        end_date: '',
        is_paid: '',
    });
    const [isExporting, setIsExporting] = useState(false);
    const [showCreateDialog, setShowCreateDialog] = useState(false);
    const [showConfirmPaidDialog, setShowConfirmPaidDialog] = useState(false);
    const [paymentToMarkPaid, setPaymentToMarkPaid] = useState(null);
    const [createForm, setCreateForm] = useState({
        month: new Date().getMonth() + 1,
        year: new Date().getFullYear(),
        amount: '',
        notes: '',
    });

    useEffect(() => {
        loadSalaryPayments();
    }, [userId, filters]);

    const loadSalaryPayments = async () => {
        setLoading(true);
        try {
            const params = new URLSearchParams();
            params.append('user_id', userId);
            if (filters.start_date) params.append('start_date', filters.start_date);
            if (filters.end_date) params.append('end_date', filters.end_date);
            if (filters.is_paid !== '') params.append('is_paid', filters.is_paid);

            const response = await fetch(apiUrl(`/api/salaries?${params.toString()}`), {
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json',
                },
            });
            const data = await response.json();
            
            // Handle paginated response
            if (data.data) {
                setSalaryPayments(Array.isArray(data.data) ? data.data : []);
            } else if (Array.isArray(data)) {
                setSalaryPayments(data);
            }
        } catch (error) {
            handleToast({
                message: 'Erro ao carregar pagamentos de salário',
                type: 'error',
            });
        } finally {
            setLoading(false);
        }
    };

    const handleCreateSalaryPayment = async () => {
        if (!createForm.amount || parseFloat(createForm.amount) <= 0) {
            handleToast({
                message: 'Valor é obrigatório e deve ser maior que zero',
                type: 'error',
            });
            return;
        }

        try {
            const response = await fetch(apiUrl('/api/salaries'), {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content'),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({
                    user_id: userId,
                    month: createForm.month,
                    year: createForm.year,
                    amount: parseFloat(createForm.amount || 0),
                    notes: createForm.notes,
                }),
            });

            const result = await response.json();

            if (result.success) {
                handleToast({
                    message: 'Pagamento de salário criado com sucesso',
                    type: 'success',
                });
                setShowCreateDialog(false);
                setCreateForm({
                    month: new Date().getMonth() + 1,
                    year: new Date().getFullYear(),
                    amount: '',
                    notes: '',
                });
                loadSalaryPayments();
            } else {
                throw new Error(result.message || 'Erro ao criar pagamento de salário');
            }
        } catch (error) {
            handleToast({
                message: error.message || 'Erro ao criar pagamento de salário',
                type: 'error',
            });
        }
    };

    const handleExportReceipts = async () => {
        setIsExporting(true);
        try {
            const params = new URLSearchParams();
            params.append('user_id', userId);
            if (filters.start_date) params.append('start_date', filters.start_date);
            if (filters.end_date) params.append('end_date', filters.end_date);
            if (filters.is_paid !== '') params.append('is_paid', filters.is_paid);

            // Use GET request for export
            const url = apiUrl(`/api/salaries/export-receipts?${params.toString()}`);
            window.open(url, '_blank');
            
            handleToast({
                message: 'Exportação iniciada',
                type: 'success',
            });
        } catch (error) {
            handleToast({
                message: 'Erro ao exportar recibos',
                type: 'error',
            });
        } finally {
            setIsExporting(false);
        }
    };

    const handleMarkPaidClick = (payment) => {
        setPaymentToMarkPaid(payment);
        setShowConfirmPaidDialog(true);
    };

    const handleMarkPaid = async () => {
        if (!paymentToMarkPaid) return;

        try {
            const response = await fetch(apiUrl(`/api/salaries/${paymentToMarkPaid.id}/mark-paid`), {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content'),
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json',
                },
            });

            const result = await response.json();

            if (result.success) {
                handleToast({
                    message: 'Pagamento marcado como pago',
                    type: 'success',
                });
                setShowConfirmPaidDialog(false);
                setPaymentToMarkPaid(null);
                // Force reload to get fresh data
                await loadSalaryPayments();
            } else {
                throw new Error(result.message || 'Erro ao marcar como pago');
            }
        } catch (error) {
            handleToast({
                message: error.message || 'Erro ao marcar como pago',
                type: 'error',
            });
        }
    };

    const filteredPayments = salaryPayments;

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <h2 className="text-2xl font-bold text-primary">Pagamentos de Salário - {userName}</h2>
                <div className="flex gap-2">
                    <Button
                        onClick={() => setShowCreateDialog(true)}
                        className="bg-accent hover:bg-accent-hover text-white"
                    >
                        <Plus size={16} className="mr-2" />
                        Novo Pagamento
                    </Button>
                    <Button
                        onClick={handleExportReceipts}
                        disabled={isExporting}
                        variant="outline"
                        className="flex items-center gap-2"
                    >
                        <Download size={16} />
                        {isExporting ? 'A exportar...' : 'Exportar Recibos'}
                    </Button>
                </div>
            </div>

            {/* Filters */}
            <Card>
                <CardContent className="p-4">
                    <div className="space-y-4">
                        <DateRangeFilter
                            onFilterChange={(dates) => setFilters({ ...filters, ...dates })}
                            initialStartDate={filters.start_date}
                            initialEndDate={filters.end_date}
                        />
                        <div>
                            <label className="block text-sm font-medium mb-2">Estado do Pagamento</label>
                            <select
                                value={filters.is_paid}
                                onChange={(e) => setFilters({ ...filters, is_paid: e.target.value })}
                                className="w-full border rounded-lg px-3 py-2"
                            >
                                <option value="">Todos</option>
                                <option value="true">Pagos</option>
                                <option value="false">Não Pagos</option>
                            </select>
                        </div>
                    </div>
                </CardContent>
            </Card>

            {/* Salary Payments List */}
            {loading ? (
                <Card>
                    <CardContent className="p-12 text-center">
                        <p className="text-slate-600">A carregar...</p>
                    </CardContent>
                </Card>
            ) : filteredPayments.length === 0 ? (
                <Card>
                    <CardContent className="p-12 text-center">
                        <Calendar size={64} className="text-slate-400 mx-auto mb-4" />
                        <p className="text-slate-600">Nenhum pagamento de salário encontrado</p>
                    </CardContent>
                </Card>
            ) : (
                <div className="space-y-4">
                    {filteredPayments.map((payment) => (
                        <Card
                            key={payment.id}
                            className={`border-2 ${getStatusColor(payment.is_paid, payment.has_receipt)}`}
                        >
                            <CardContent className="p-6">
                                <div className="flex items-start justify-between mb-4">
                                    <div>
                                        <h3 className="text-lg font-bold">
                                            {getMonthName(payment.month)} / {payment.year}
                                        </h3>
                                        <div className="flex items-center gap-2 mt-2">
                                            <span className={`text-xs font-medium px-3 py-1 rounded-full ${getStatusBadgeColor(getStatus(payment.is_paid, payment.has_receipt))}`}>
                                                {getStatus(payment.is_paid, payment.has_receipt) === 'paid' && (
                                                    <CheckCircle2 size={12} className="inline mr-1" />
                                                )}
                                                {(getStatus(payment.is_paid, payment.has_receipt) === 'pending-receipt' || getStatus(payment.is_paid, payment.has_receipt) === 'pending-payment') && (
                                                    <AlertCircle size={12} className="inline mr-1" />
                                                )}
                                                {translateStatus(getStatus(payment.is_paid, payment.has_receipt))}
                                            </span>
                                        </div>
                                    </div>
                                    <div className="text-right">
                                        <p className="text-sm text-gray-600">Valor</p>
                                        <p className="text-lg font-bold text-green-600">
                                            {formatarCurrency(parseFloat(payment.amount || 0).toFixed(2))}
                                        </p>
                                    </div>
                                </div>

                                {/* Notes Section - More visible when notes exist */}
                                {payment.notes && payment.notes.trim() ? (
                                    <div className="mb-4 p-3 bg-blue-50 border border-blue-200 rounded-lg">
                                        <label className="block text-sm font-semibold text-blue-900 mb-1">Notas</label>
                                        <p className="text-sm text-blue-800 whitespace-pre-wrap mb-2">{payment.notes}</p>
                                        <details className="mt-2">
                                            <summary className="text-xs text-blue-600 cursor-pointer hover:text-blue-800">
                                                Editar notas
                                            </summary>
                                            <textarea
                                                value={payment.notes}
                                                onChange={async (e) => {
                                                    try {
                                                        const response = await fetch(apiUrl(`/api/salaries/${payment.id}`), {
                                                            method: 'PUT',
                                                            headers: {
                                                                'Content-Type': 'application/json',
                                                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content'),
                                                                'X-Requested-With': 'XMLHttpRequest',
                                                            },
                                                            body: JSON.stringify({
                                                                notes: e.target.value,
                                                            }),
                                                        });
                                                        const result = await response.json();
                                                        if (result.success) {
                                                            loadSalaryPayments();
                                                        } else {
                                                            throw new Error(result.message);
                                                        }
                                                    } catch (error) {
                                                        handleToast({
                                                            message: error.message || 'Erro ao atualizar notas',
                                                            type: 'error',
                                                        });
                                                    }
                                                }}
                                                className="w-full border rounded-lg px-3 py-2 text-sm mt-2"
                                                rows={3}
                                                placeholder="Adicionar notas..."
                                            />
                                        </details>
                                    </div>
                                ) : (
                                    <div className="mb-4">
                                        <label className="block text-sm font-medium text-gray-600 mb-1">Notas</label>
                                        <textarea
                                            value={payment.notes || ''}
                                            onChange={async (e) => {
                                                try {
                                                    const response = await fetch(apiUrl(`/api/salaries/${payment.id}`), {
                                                        method: 'PUT',
                                                        headers: {
                                                            'Content-Type': 'application/json',
                                                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content'),
                                                            'X-Requested-With': 'XMLHttpRequest',
                                                        },
                                                        body: JSON.stringify({
                                                            notes: e.target.value,
                                                        }),
                                                    });
                                                    const result = await response.json();
                                                    if (result.success) {
                                                        loadSalaryPayments();
                                                    } else {
                                                        throw new Error(result.message);
                                                    }
                                                } catch (error) {
                                                    handleToast({
                                                        message: error.message || 'Erro ao atualizar notas',
                                                        type: 'error',
                                                    });
                                                }
                                            }}
                                            className="w-full border rounded-lg px-3 py-2 text-sm"
                                            rows={2}
                                            placeholder="Adicionar notas..."
                                        />
                                    </div>
                                )}

                                <div className="mt-4">
                                    <SalaryReceiptUploader
                                        salaryPaymentId={payment.id}
                                        hasReceipt={payment.has_receipt}
                                        receiptFileName={payment.receipt_document?.name}
                                        amount={payment.amount}
                                        onUploadSuccess={() => loadSalaryPayments()}
                                        onDeleteSuccess={() => loadSalaryPayments()}
                                    />
                                </div>

                                {payment.has_receipt && !payment.is_paid && (
                                    <div className="mt-4">
                                        <Button
                                            onClick={() => handleMarkPaidClick(payment)}
                                            className="bg-green-600 hover:bg-green-700 text-white"
                                        >
                                            Marcar como Pago
                                        </Button>
                                    </div>
                                )}
                            </CardContent>
                        </Card>
                    ))}
                </div>
            )}

            {/* Create Salary Payment Dialog */}
            <Dialog open={showCreateDialog} onOpenChange={setShowCreateDialog}>
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>Criar Pagamento de Salário</DialogTitle>
                    </DialogHeader>
                    <div className="space-y-4 py-4">
                        <div>
                            <label className="block text-sm font-medium mb-2">Mês</label>
                            <select
                                value={createForm.month}
                                onChange={(e) => setCreateForm({ ...createForm, month: parseInt(e.target.value) })}
                                className="w-full border rounded-lg px-3 py-2"
                            >
                                {Array.from({ length: 12 }, (_, i) => i + 1).map(month => (
                                    <option key={month} value={month}>
                                        {getMonthName(month)}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <label className="block text-sm font-medium mb-2">Ano</label>
                            <input
                                type="number"
                                value={createForm.year}
                                onChange={(e) => setCreateForm({ ...createForm, year: parseInt(e.target.value) })}
                                className="w-full border rounded-lg px-3 py-2"
                                min="2000"
                                max="2100"
                            />
                        </div>
                        <div>
                            <label className="block text-sm font-medium mb-2">
                                Valor <span className="text-red-500">*</span>
                            </label>
                            <input
                                type="number"
                                step="0.01"
                                min="0"
                                value={createForm.amount}
                                onChange={(e) => {
                                    const value = e.target.value;
                                    setCreateForm({ ...createForm, amount: value });
                                }}
                                onBlur={(e) => {
                                    const value = e.target.value;
                                    if (value && !isNaN(value) && value !== '') {
                                        const num = parseFloat(value);
                                        setCreateForm({ ...createForm, amount: num.toFixed(2) });
                                    }
                                }}
                                className="w-full border rounded-lg px-3 py-2"
                                placeholder="0.00"
                                required
                            />
                            <p className="text-xs text-gray-500 mt-1">O valor será formatado com 2 casas decimais</p>
                        </div>
                        <div>
                            <label className="block text-sm font-medium mb-2">Notas</label>
                            <textarea
                                value={createForm.notes}
                                onChange={(e) => setCreateForm({ ...createForm, notes: e.target.value })}
                                className="w-full border rounded-lg px-3 py-2"
                                rows={3}
                                placeholder="Notas opcionais..."
                            />
                        </div>
                    </div>
                    <DialogFooter>
                        <Button
                            variant="outline"
                            onClick={() => setShowCreateDialog(false)}
                        >
                            Cancelar
                        </Button>
                        <Button
                            onClick={handleCreateSalaryPayment}
                            className="bg-accent hover:bg-accent-hover text-white"
                        >
                            Criar
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Confirm Mark as Paid Dialog */}
            <Dialog open={showConfirmPaidDialog} onOpenChange={setShowConfirmPaidDialog}>
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>Confirmar Pagamento</DialogTitle>
                    </DialogHeader>
                    <div className="py-4">
                        <p className="text-sm text-gray-600 mb-4">
                            Tem a certeza que deseja marcar este pagamento como pago?
                        </p>
                        {paymentToMarkPaid && (
                            <div className="bg-gray-50 p-4 rounded-lg space-y-2">
                                <div className="flex justify-between">
                                    <span className="text-sm text-gray-600">Período:</span>
                                    <span className="text-sm font-semibold">
                                        {getMonthName(paymentToMarkPaid.month)} / {paymentToMarkPaid.year}
                                    </span>
                                </div>
                                <div className="flex justify-between">
                                    <span className="text-sm text-gray-600">Valor:</span>
                                    <span className="text-sm font-semibold text-green-600">
                                        {formatarCurrency(parseFloat(paymentToMarkPaid.amount || 0).toFixed(2))}
                                    </span>
                                </div>
                            </div>
                        )}
                    </div>
                    <DialogFooter>
                        <Button
                            variant="outline"
                            onClick={() => {
                                setShowConfirmPaidDialog(false);
                                setPaymentToMarkPaid(null);
                            }}
                        >
                            Cancelar
                        </Button>
                        <Button
                            onClick={handleMarkPaid}
                            className="bg-green-600 hover:bg-green-700 text-white"
                        >
                            Confirmar
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}


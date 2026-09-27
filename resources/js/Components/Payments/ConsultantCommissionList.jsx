import { useState, useEffect } from 'react';
import { router } from '@inertiajs/react';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import DateRangeFilter from '@/Components/Comissoes/DateRangeFilter';
import ReceiptUploader from '@/Components/Comissoes/ReceiptUploader';
import { formatarCurrency } from '@/lib/format-currency';
import { Calendar, Download, X } from 'lucide-react';
import { handleToast } from '@/Components/toast';
import { apiUrl } from '@/Utils/apiUrl';

const getMonthName = (month) => {
    const months = [
        'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho',
        'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'
    ];
    return months[month - 1] || month;
};

const translateStatus = (status) => {
    switch (status) {
        case 'pending-receipt': return 'Pendente de Recibo';
        case 'pending-payment': return 'Pendente de Pagamento';
        case 'paid': return 'Pago';
        default: return status;
    }
};

const getStatusColor = (status) => {
    switch (status) {
        case 'pending-receipt':
            return 'bg-red-50 border-red-200'; // Red for pending receipt
        case 'pending-payment':
            return 'bg-yellow-50 border-yellow-200'; // Yellow for pending payment
        case 'paid':
            return 'bg-green-50 border-green-200'; // Green for paid
        default:
            return 'bg-gray-50 border-gray-200';
    }
};

export default function ConsultantCommissionList({ userId, userName }) {
    const [commissions, setCommissions] = useState([]);
    const [loading, setLoading] = useState(true);
    const [filters, setFilters] = useState({
        start_date: '',
        end_date: '',
        receipt_status: '',
    });
    const [isExporting, setIsExporting] = useState(false);

    useEffect(() => {
        loadCommissions();
    }, [userId, filters]);

    const loadCommissions = async () => {
        setLoading(true);
        try {
            const params = new URLSearchParams();
            params.append('user_id', userId);
            if (filters.start_date) params.append('start_date', filters.start_date);
            if (filters.end_date) params.append('end_date', filters.end_date);
            if (filters.receipt_status) params.append('receipt_status', filters.receipt_status);

            // Use Inertia get to fetch commissions data
            // Include 'users' and 'filters' to ensure dropdown works correctly
            // Use route helper to ensure correct base path handling
            router.get(route('commissions.financial'), Object.fromEntries(params), {
                preserveState: true,
                preserveScroll: true,
                only: ['commissions', 'users', 'filters'],
                onSuccess: (page) => {
                    if (page.props.commissions) {
                        setCommissions(page.props.commissions);
                    }
                },
            });
        } catch (error) {
            handleToast({
                message: 'Erro ao carregar comissões',
                type: 'error',
            });
        } finally {
            setLoading(false);
        }
    };

    const handleExportReceipts = async () => {
        setIsExporting(true);
        try {
            const params = new URLSearchParams();
            params.append('user_id', userId);
            if (filters.start_date) params.append('start_date', filters.start_date);
            if (filters.end_date) params.append('end_date', filters.end_date);

            const url = apiUrl(`/api/commissions/export-receipts?${params.toString()}`);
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

    const filteredCommissions = commissions.filter(commission => {
        if (filters.receipt_status === 'with_receipt' && !commission.has_receipt) return false;
        if (filters.receipt_status === 'without_receipt' && commission.has_receipt) return false;
        return true;
    });

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <h2 className="text-2xl font-bold text-primary">Comissões de {userName}</h2>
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
                            <label className="block text-sm font-medium mb-2">Estado do Recibo</label>
                            <select
                                value={filters.receipt_status}
                                onChange={(e) => setFilters({ ...filters, receipt_status: e.target.value })}
                                className="w-full border rounded-lg px-3 py-2"
                            >
                                <option value="">Todos</option>
                                <option value="with_receipt">Com Recibo</option>
                                <option value="without_receipt">Sem Recibo</option>
                            </select>
                        </div>
                    </div>
                </CardContent>
            </Card>

            {/* Commissions List */}
            {loading ? (
                <Card>
                    <CardContent className="p-12 text-center">
                        <p className="text-slate-600">A carregar...</p>
                    </CardContent>
                </Card>
            ) : filteredCommissions.length === 0 ? (
                <Card>
                    <CardContent className="p-12 text-center">
                        <Calendar size={64} className="text-neutral-600 mx-auto mb-4" />
                        <p className="text-slate-600">Nenhuma comissão encontrada</p>
                    </CardContent>
                </Card>
            ) : (
                <div className="space-y-4">
                    {filteredCommissions.map((commission) => (
                        <Card
                            key={commission.id}
                            className={`border-2 ${getStatusColor(commission.status)}`}
                        >
                            <CardContent className="p-6">
                                <div className="flex items-start justify-between mb-4">
                                    <div>
                                        <h3 className="text-lg font-bold">
                                            {getMonthName(commission.month)} / {commission.year}
                                        </h3>
                                        <p className="text-sm text-gray-600">
                                            {translateStatus(commission.status)}
                                        </p>
                                    </div>
                                    <div className="text-right">
                                        <p className="text-sm text-gray-600">Valor Líquido</p>
                                        <p className="text-lg font-bold text-green-700">
                                            {formatarCurrency(commission.net_amount)}
                                        </p>
                                    </div>
                                </div>

                                <div className="grid grid-cols-3 gap-4 mb-4">
                                    <div>
                                        <p className="text-xs text-gray-600">Total API</p>
                                        <p className="font-medium">{formatarCurrency(commission.total_api)}</p>
                                    </div>
                                    <div>
                                        <p className="text-xs text-gray-600">Comissão Bruta</p>
                                        <p className="font-medium">{formatarCurrency(commission.gross_commission)}</p>
                                    </div>
                                    <div>
                                        <p className="text-xs text-gray-600">Fundo Retenção</p>
                                        <p className="font-medium">{formatarCurrency(commission.retention_fund)}</p>
                                    </div>
                                </div>

                                <ReceiptUploader
                                    commissionId={commission.id}
                                    hasReceipt={commission.has_receipt}
                                    receiptFileName={commission.receipt_file_name}
                                    isPaid={commission.status === 'paid'}
                                />
                            </CardContent>
                        </Card>
                    ))}
                </div>
            )}
        </div>
    );
}


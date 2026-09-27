import { useState, useMemo } from 'react';
import { router } from '@inertiajs/react';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import DateRangeFilter from './DateRangeFilter';
import { ViewMoreCommission } from './viewMoreCommission';
import { formatarCurrency } from '@/lib/format-currency';
import { 
    Calendar, 
    CheckCircle2, 
    AlertCircle, 
    FileText,
    Search,
    Filter,
    TrendingUp,
    DollarSign,
    Receipt,
    Percent
} from 'lucide-react';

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
            return 'bg-red-50 border-red-200';
        case 'pending-payment':
            return 'bg-yellow-50 border-yellow-200';
        case 'paid':
            return 'bg-green-50 border-green-200';
        default:
            return 'bg-gray-50 border-gray-200';
    }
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

export default function CEODebugCommissionList({
    commissions = { data: [] },
    users = [],
    aggregatedTotals = {},
    initialFilters = {}
}) {
    // Support both paginated (object with data) and legacy (array) format
    const paginatedData = Array.isArray(commissions) ? commissions : (commissions.data || []);
    const pagination = Array.isArray(commissions) ? null : commissions;

    const [filters, setFilters] = useState({
        user_id: initialFilters.user_id ? String(initialFilters.user_id) : '',
        start_date: initialFilters.start_date || '',
        end_date: initialFilters.end_date || '',
        search: initialFilters.search || '',
    });

    // With server-side pagination, filtering is done on the backend
    const filteredCommissions = paginatedData;

    const handleFilterChange = (newFilters) => {
        const updatedFilters = { ...filters, ...newFilters };
        setFilters(updatedFilters);

        // Send filters to backend (server-side filtering + pagination)
        router.get(route('commissions.test'), updatedFilters, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    return (
        <div className="space-y-6">
            {/* Quick Actions */}
            <div className="flex justify-end">
                <a href={route('cancellation-debt.import')}>
                    <Button variant="outline" size="sm" className="text-orange-700 border-orange-300 hover:bg-orange-50" title="Dívida, fundo de retenção e total a receber" aria-label="Gestão de cancelados: dívida, fundo de retenção e total a receber">
                        <AlertCircle size={14} className="mr-1" />
                        Importar Dívida de Cancelados
                    </Button>
                </a>
            </div>

            {/* Summary Cards */}
            {aggregatedTotals && Object.keys(aggregatedTotals).length > 0 && (
                <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
                    <Card className="border-0 shadow-xl rounded-3xl bg-gradient-to-br from-blue-50 to-blue-100">
                        <CardContent className="p-6">
                            <div className="flex items-center justify-between">
                                <div>
                                    <p className="text-sm text-blue-600 font-medium">Total Comissões</p>
                                    <p className="text-2xl font-bold text-blue-900 mt-1">
                                        {aggregatedTotals.total_commissions || 0}
                                    </p>
                                </div>
                                <TrendingUp className="text-blue-500" size={32} />
                            </div>
                        </CardContent>
                    </Card>

                    <Card className="border-0 shadow-xl rounded-3xl bg-gradient-to-br from-green-50 to-green-100">
                        <CardContent className="p-6">
                            <div className="flex items-center justify-between">
                                <div>
                                    <p className="text-sm text-green-700 font-medium">Comissão Líquida Total</p>
                                    <p className="text-2xl font-bold text-green-900 mt-1">
                                        {formatarCurrency(aggregatedTotals.total_net_amount || 0)}
                                    </p>
                                </div>
                                <DollarSign className="text-green-500" size={32} />
                            </div>
                        </CardContent>
                    </Card>

                    <Card className="border-0 shadow-xl rounded-3xl bg-gradient-to-br from-purple-50 to-purple-100">
                        <CardContent className="p-6">
                            <div className="flex items-center justify-between">
                                <div>
                                    <p className="text-sm text-purple-600 font-medium">Comissão Bruta Total</p>
                                    <p className="text-2xl font-bold text-purple-900 mt-1">
                                        {formatarCurrency(aggregatedTotals.total_gross_commission || 0)}
                                    </p>
                                </div>
                                <Receipt className="text-purple-500" size={32} />
                            </div>
                        </CardContent>
                    </Card>

                    <Card className="border-0 shadow-xl rounded-3xl bg-gradient-to-br from-orange-50 to-orange-100">
                        <CardContent className="p-6">
                            <div className="flex items-center justify-between">
                                <div>
                                    <p className="text-sm text-orange-700 font-medium">Total API</p>
                                    <p className="text-2xl font-bold text-orange-900 mt-1">
                                        {formatarCurrency(aggregatedTotals.total_api || 0)}
                                    </p>
                                </div>
                                <Percent className="text-orange-500" size={32} />
                            </div>
                        </CardContent>
                    </Card>
                </div>
            )}

            {/* Additional Summary Cards */}
            {aggregatedTotals && Object.keys(aggregatedTotals).length > 0 && (
                <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <Card className="border-0 shadow-xl rounded-3xl">
                        <CardContent className="p-4">
                            <p className="text-sm text-gray-600">Fundo de Retenção Total</p>
                            <p className="text-lg font-bold text-gray-900">
                                {formatarCurrency(aggregatedTotals.total_retention_fund || 0)}
                            </p>
                        </CardContent>
                    </Card>

                    <Card className="border-0 shadow-xl rounded-3xl">
                        <CardContent className="p-4">
                            <p className="text-sm text-gray-600">Total Cobrado</p>
                            <p className="text-lg font-bold text-gray-900">
                                {formatarCurrency(aggregatedTotals.total_charged || 0)}
                            </p>
                        </CardContent>
                    </Card>

                    <Card className="border-0 shadow-xl rounded-3xl">
                        <CardContent className="p-4">
                            <p className="text-sm text-gray-600">Reembolso Total</p>
                            <p className="text-lg font-bold text-red-600">
                                {formatarCurrency(aggregatedTotals.total_commission_refund || 0)}
                            </p>
                        </CardContent>
                    </Card>
                </div>
            )}

            {/* Filters */}
            <Card className="border-0 shadow-xl rounded-3xl">
                <CardContent className="p-6">
                    <div className="space-y-4">
                        <div className="flex items-center gap-2">
                            <Filter className="text-primary" size={20} />
                            <h2 className="text-lg font-bold text-primary">Filtros</h2>
                        </div>

                        {/* Search */}
                        <div className="relative">
                            <Search className="absolute left-3 top-1/2 transform -translate-y-1/2 text-neutral-600" size={18} />
                            <input
                                type="text"
                                placeholder="Pesquisar por nome, email ou mês/ano..."
                                value={filters.search}
                                onChange={(e) => {
                                    const val = e.target.value;
                                    setFilters({ ...filters, search: val });
                                    // Debounce: send to backend after 500ms of no typing
                                    clearTimeout(window._searchTimeout);
                                    window._searchTimeout = setTimeout(() => {
                                        handleFilterChange({ search: val });
                                    }, 500);
                                }}
                                className="w-full pl-10 pr-4 py-2 border rounded-lg"
                            />
                        </div>

                        {/* User Filter */}
                        <div>
                            <label className="block text-sm font-medium mb-2">Utilizador</label>
                            <select
                                value={filters.user_id ? String(filters.user_id) : ''}
                                onChange={(e) => handleFilterChange({ user_id: e.target.value })}
                                className="w-full border rounded-lg px-3 py-2"
                            >
                                <option value="">Todos</option>
                                {users.map(user => (
                                    <option key={user.id} value={String(user.id)}>
                                        {user.name} ({user.role})
                                    </option>
                                ))}
                            </select>
                        </div>

                        {/* Date Range */}
                        <div>
                            <label className="block text-sm font-medium mb-2">Período</label>
                            <DateRangeFilter
                                onFilterChange={(dates) => handleFilterChange(dates)}
                                initialStartDate={filters.start_date}
                                initialEndDate={filters.end_date}
                            />
                        </div>
                    </div>
                </CardContent>
            </Card>

            {/* Commissions List */}
            <div className="space-y-4">
                {filteredCommissions.length === 0 ? (
                    <Card className="border-0 shadow-xl rounded-3xl">
                        <CardContent className="p-12 text-center">
                            <Calendar size={64} className="text-neutral-600 mx-auto mb-4" />
                            <p className="text-slate-600">Nenhuma comissão encontrada</p>
                        </CardContent>
                    </Card>
                ) : (
                    filteredCommissions.map((commission) => (
                        <Card
                            key={commission.id}
                            className={`border-2 shadow-xl rounded-3xl ${getStatusColor(commission.status)}`}
                        >
                            <CardContent className="p-6">
                                <div className="flex items-start gap-4">
                                    {/* Commission Info */}
                                    <div className="flex-1">
                                        <div className="flex items-center justify-between mb-4">
                                            <div>
                                                <h3 className="text-lg font-bold text-primary">
                                                    {commission.user_name}
                                                </h3>
                                                <p className="text-sm text-gray-600">{commission.user_email}</p>
                                            </div>
                                            <div className="flex items-center gap-2">
                                                <span className={`text-xs font-medium px-3 py-1 rounded-full ${getStatusBadgeColor(commission.status)}`}>
                                                    {commission.status === 'paid' && (
                                                        <CheckCircle2 size={12} className="inline mr-1" />
                                                    )}
                                                    {(commission.status === 'pending-receipt' || commission.status === 'pending-payment') && (
                                                        <AlertCircle size={12} className="inline mr-1" />
                                                    )}
                                                    {translateStatus(commission.status)}
                                                </span>
                                            </div>
                                        </div>

                                        <div className="grid grid-cols-2 md:grid-cols-4 gap-4 mb-4">
                                            <div>
                                                <p className="text-xs text-gray-600">Período</p>
                                                <p className="font-bold">
                                                    {getMonthName(commission.month)} / {commission.year}
                                                </p>
                                            </div>
                                            <div>
                                                <p className="text-xs text-gray-600">Total API</p>
                                                <p className="font-bold">{formatarCurrency(commission.total_api)}</p>
                                            </div>
                                            <div>
                                                <p className="text-xs text-gray-600">Comissão Bruta</p>
                                                <p className="font-bold">{formatarCurrency(commission.gross_commission)}</p>
                                            </div>
                                            <div>
                                                <p className="text-xs text-gray-600">Valor Líquido</p>
                                                <p className="font-bold text-green-700">
                                                    {formatarCurrency(commission.net_amount)}
                                                </p>
                                            </div>
                                        </div>

                                        {/* Additional Details */}
                                        <div className="grid grid-cols-2 md:grid-cols-4 gap-4 mb-4">
                                            <div>
                                                <p className="text-xs text-gray-600">Fundo de Retenção</p>
                                                <p className="font-bold">{formatarCurrency(commission.retention_fund)}</p>
                                            </div>
                                            <div>
                                                <p className="text-xs text-gray-600">Total Cobrado</p>
                                                <p className="font-bold">{formatarCurrency(commission.total_charged)}</p>
                                            </div>
                                            <div>
                                                <p className="text-xs text-gray-600">Reembolso</p>
                                                <p className="font-bold text-red-600">
                                                    {formatarCurrency(commission.commission_refund_total)}
                                                </p>
                                            </div>
                                            <div>
                                                <p className="text-xs text-gray-600">Bónus a Receber</p>
                                                <p className="font-bold text-green-700">
                                                    {formatarCurrency(commission.bonus_receivable)}
                                                </p>
                                            </div>
                                        </div>

                                        {/* Actions - Read Only */}
                                        <div className="flex flex-col sm:flex-row gap-2 mt-4">
                                            <ViewMoreCommission
                                                commissionId={commission.id}
                                                month={commission.month}
                                                year={commission.year}
                                            >
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                >
                                                    <FileText size={14} className="mr-1" />
                                                    Ver Detalhes Completos
                                                </Button>
                                            </ViewMoreCommission>
                                            <a href={route('cancellation-debt.page', commission.user_id)}>
                                                <Button variant="outline" size="sm" className="text-orange-700 border-orange-300 hover:bg-orange-50" title="Dívida, fundo de retenção e total a receber" aria-label="Gestão de cancelados: dívida, fundo de retenção e total a receber">
                                                    <AlertCircle size={14} className="mr-1" />
                                                    Gestão de cancelados
                                                </Button>
                                            </a>
                                        </div>
                                    </div>
                                </div>
                            </CardContent>
                        </Card>
                    ))
                )}

                {/* Pagination */}
                {pagination && pagination.last_page > 1 && (
                    <div className="flex items-center justify-center gap-2 mt-6">
                        {pagination.links?.map((link, i) => (
                            <button
                                key={i}
                                disabled={!link.url}
                                onClick={() => link.url && router.get(link.url, {}, { preserveState: true, preserveScroll: true })}
                                className={`px-3 py-1 rounded text-sm ${
                                    link.active
                                        ? 'bg-primary text-white'
                                        : link.url
                                            ? 'bg-white border border-gray-300 hover:bg-gray-100'
                                            : 'bg-gray-100 text-neutral-600 cursor-not-allowed'
                                }`}
                                dangerouslySetInnerHTML={{ __html: link.label }}
                            />
                        ))}
                    </div>
                )}
            </div>
        </div>
    );
}

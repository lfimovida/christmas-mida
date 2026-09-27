import { useState, useRef, useEffect } from 'react';
import { router } from '@inertiajs/react';
import { useQueryClient } from '@tanstack/react-query';
import { Card, CardContent } from '@/Components/ui/card';
import { Button } from '@/Components/ui/button';
import { Checkbox } from '@/Components/ui/checkbox';
import DateRangeFilter from './DateRangeFilter';
import ReceiptUploader from './ReceiptUploader';
import { ViewMoreCommission } from './viewMoreCommission';
import { formatarCurrency } from '@/lib/format-currency';
import { formatDatePt } from '@/lib/formatPtDate';
import {
    Calendar,
    CheckCircle2,
    AlertCircle,
    Download,
    FileCheck,
    FileText,
    Search,
    Filter,
    X,
    ChevronDown
} from 'lucide-react';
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

export default function FinancialCommissionList({ commissions = {}, users = [], initialFilters = {} }) {
    const queryClient = useQueryClient();

    // The server now paginates: `commissions` is a Laravel paginator object
    // ({ data, links, total, from, to, ... }). Fall back to an array for safety.
    const commissionsData = Array.isArray(commissions) ? commissions : (commissions?.data ?? []);
    const paginationLinks = Array.isArray(commissions) ? [] : (commissions?.links ?? []);
    const total = Array.isArray(commissions) ? commissions.length : (commissions?.total ?? commissionsData.length);
    const from = Array.isArray(commissions) ? null : commissions?.from;
    const to = Array.isArray(commissions) ? null : commissions?.to;

    const [selectedCommissionIds, setSelectedCommissionIds] = useState([]);
    const [filters, setFilters] = useState({
        user_id: initialFilters.user_id ? String(initialFilters.user_id) : '',
        start_date: initialFilters.start_date || '',
        end_date: initialFilters.end_date || '',
        receipt_status: initialFilters.receipt_status || '',
        payment_status: initialFilters.payment_status || '',
        search: initialFilters.search || '',
        sort: initialFilters.sort || 'date_desc',
    });
    // Local, immediate value for the search box; debounced into a server request.
    const [searchInput, setSearchInput] = useState(initialFilters.search || '');
    const [isBulkMarking, setIsBulkMarking] = useState(false);
    const [isExporting, setIsExporting] = useState(false);

    // Searchable "Utilizador" dropdown
    const [isUserDropdownOpen, setIsUserDropdownOpen] = useState(false);
    const [userSearchTerm, setUserSearchTerm] = useState('');
    const userDropdownRef = useRef(null);

    // Close the user dropdown when clicking outside of it
    useEffect(() => {
        const handleClickOutside = (event) => {
            if (userDropdownRef.current && !userDropdownRef.current.contains(event.target)) {
                setIsUserDropdownOpen(false);
                setUserSearchTerm('');
            }
        };
        document.addEventListener('mousedown', handleClickOutside);
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, []);

    // Label shown for a user, both in the trigger button and in the list
    const userLabel = (user) =>
        `${user.name}${user.agent_code ? ` — Cód. ${user.agent_code}` : ''} (${user.role})`;

    // Filter by name, email or company number so users with the same name can be told apart
    const userTerm = userSearchTerm.trim().toLowerCase();
    const filteredUserOptions = userTerm
        ? users.filter((user) =>
            (user.name || '').toLowerCase().includes(userTerm) ||
            (user.email || '').toLowerCase().includes(userTerm) ||
            (user.agent_code || '').toLowerCase().includes(userTerm)
        )
        : users;

    const selectedUser = users.find((u) => String(u.id) === String(filters.user_id));

    const handleSelectUser = (userId) => {
        setIsUserDropdownOpen(false);
        setUserSearchTerm('');
        handleFilterChange({ user_id: userId ? String(userId) : '' });
    };

    // Filtering, searching and sorting now happen on the server (so they cover
    // the whole dataset, not just the current page). The rows to render come
    // straight from the paginator.
    const handleFilterChange = (newFilters) => {
        const updatedFilters = { ...filters, ...newFilters };
        setFilters(updatedFilters);
        // Selection is per page-view: clear it so a stale off-screen selection
        // can't be acted on (e.g. bulk "Marcar como Pagas") after navigating.
        setSelectedCommissionIds([]);

        // Update URL and reload. Dropping the `page` param resets to page 1,
        // which is what we want whenever a filter changes.
        router.get(route('commissions.financial'), updatedFilters, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    // Debounce the search box into a server request so we don't hit the backend
    // on every keystroke.
    useEffect(() => {
        if (searchInput === (filters.search || '')) return;
        const timer = setTimeout(() => handleFilterChange({ search: searchInput }), 450);
        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [searchInput]);

    const goToPage = (url) => {
        if (!url) return;
        // Clear selection when moving between pages — see handleFilterChange.
        setSelectedCommissionIds([]);
        router.get(url, {}, { preserveState: true, preserveScroll: true });
    };

    const handleBulkMarkPaid = async () => {
        if (selectedCommissionIds.length === 0) {
            handleToast({
                message: 'Selecione pelo menos uma comissão',
                type: 'info',
            });
            return;
        }

        setIsBulkMarking(true);

        try {
            const response = await window.axios.post('/api/commissions/bulk-mark-paid', {
                commission_ids: selectedCommissionIds,
            });
            const result = response.data;

            if (result.success) {
                handleToast({
                    message: `${result.success_count} comissões marcadas como pagas`,
                    type: 'success',
                });
                selectedCommissionIds.forEach(id => {
                    queryClient.invalidateQueries({ queryKey: ['commission-summary', id] });
                });
                setSelectedCommissionIds([]);
                router.reload({ only: ['commissions'] });
            } else {
                throw new Error(result.message || 'Erro ao marcar comissões como pagas');
            }
        } catch (error) {
            handleToast({
                message: error.message || 'Erro ao marcar comissões como pagas',
                type: 'error',
            });
        } finally {
            setIsBulkMarking(false);
        }
    };

    const handleExportReceipts = async () => {
        setIsExporting(true);

        try {
            const params = new URLSearchParams();
            if (filters.start_date) params.append('start_date', filters.start_date);
            if (filters.end_date) params.append('end_date', filters.end_date);
            if (filters.user_id) params.append('user_id', filters.user_id);
            if (filters.receipt_status === 'with_receipt') params.append('receipt_status', 'with_receipt');
            if (filters.payment_status) params.append('payment_status', filters.payment_status);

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

    const toggleSelectAll = () => {
        if (selectedCommissionIds.length === commissionsData.length) {
            setSelectedCommissionIds([]);
        } else {
            setSelectedCommissionIds(commissionsData.map(c => c.id));
        }
    };

    const toggleSelectCommission = (commissionId) => {
        setSelectedCommissionIds(prev => 
            prev.includes(commissionId)
                ? prev.filter(id => id !== commissionId)
                : [...prev, commissionId]
        );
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
                                placeholder="Pesquisar por nome, código de agente, email ou mês/ano..."
                                value={searchInput}
                                onChange={(e) => setSearchInput(e.target.value)}
                                className="w-full pl-10 pr-4 py-2 border rounded-lg"
                            />
                        </div>

                        {/* User Filter */}
                        <div>
                            <label className="block text-sm font-medium mb-2">Utilizador</label>
                            <div className="relative" ref={userDropdownRef}>
                                <button
                                    type="button"
                                    onClick={() => setIsUserDropdownOpen((open) => !open)}
                                    className="w-full border border-gray-500 rounded-lg px-3 py-2 bg-white text-left flex items-center justify-between gap-2"
                                >
                                    <span className={selectedUser ? 'text-gray-900 truncate' : 'text-neutral-600'}>
                                        {selectedUser ? userLabel(selectedUser) : 'Pesquisar utilizador (nome, código de agente ou email)...'}
                                    </span>
                                    <ChevronDown
                                        className={`text-primary flex-shrink-0 transition-transform ${isUserDropdownOpen ? 'rotate-180' : ''}`}
                                        size={18}
                                    />
                                </button>

                                {isUserDropdownOpen && (
                                    <div className="absolute z-50 w-full mt-1 bg-white border border-gray-300 rounded-lg shadow-lg overflow-hidden">
                                        <div className="p-2 border-b border-gray-200">
                                            <input
                                                type="text"
                                                placeholder="Pesquisar por nome, código de agente ou email..."
                                                value={userSearchTerm}
                                                onChange={(e) => setUserSearchTerm(e.target.value)}
                                                className="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-primary"
                                                autoFocus
                                            />
                                        </div>
                                        <div className="max-h-60 overflow-y-auto">
                                            <button
                                                type="button"
                                                onClick={() => handleSelectUser('')}
                                                className={`w-full text-left px-4 py-2 text-sm hover:bg-gray-100 transition-colors ${
                                                    !filters.user_id ? 'bg-gray-100 font-semibold' : ''
                                                }`}
                                            >
                                                Todos
                                            </button>
                                            {filteredUserOptions.length > 0 ? (
                                                filteredUserOptions.map((user) => (
                                                    <button
                                                        key={user.id}
                                                        type="button"
                                                        onClick={() => handleSelectUser(user.id)}
                                                        className={`w-full text-left px-4 py-2 text-sm hover:bg-gray-100 transition-colors ${
                                                            String(filters.user_id) === String(user.id) ? 'bg-gray-100 font-semibold' : ''
                                                        }`}
                                                    >
                                                        {userLabel(user)}
                                                    </button>
                                                ))
                                            ) : (
                                                <div className="px-4 py-3 text-gray-500 text-sm">
                                                    Nenhum utilizador encontrado
                                                </div>
                                            )}
                                        </div>
                                    </div>
                                )}
                            </div>
                        </div>

                        {/* Sort */}
                        <div>
                            <label className="block text-sm font-medium mb-2">Ordenar por</label>
                            <select
                                value={filters.sort}
                                onChange={(e) => handleFilterChange({ sort: e.target.value })}
                                className="w-full border rounded-lg px-3 py-2"
                            >
                                <option value="date_desc">Mais recentes</option>
                                <option value="name_asc">Nome (A-Z)</option>
                                <option value="name_desc">Nome (Z-A)</option>
                                <option value="number_asc">Código de Agente (crescente)</option>
                                <option value="number_desc">Código de Agente (decrescente)</option>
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

                        {/* Receipt Status Filter */}
                        <div>
                            <label className="block text-sm font-medium mb-2">Estado do Recibo</label>
                            <select
                                value={filters.receipt_status}
                                onChange={(e) => handleFilterChange({ receipt_status: e.target.value })}
                                className="w-full border rounded-lg px-3 py-2"
                            >
                                <option value="">Todos</option>
                                <option value="with_receipt">Com Recibo</option>
                                <option value="without_receipt">Sem Recibo</option>
                            </select>
                        </div>

                        {/* Payment Status Filter */}
                        <div>
                            <label className="block text-sm font-medium mb-2">Estado do Pagamento</label>
                            <select
                                value={filters.payment_status}
                                onChange={(e) => handleFilterChange({ payment_status: e.target.value })}
                                className="w-full border rounded-lg px-3 py-2"
                            >
                                <option value="">Todos</option>
                                <option value="paid">Pagas</option>
                                <option value="unpaid">Não Pagas</option>
                            </select>
                        </div>
                    </div>
                </CardContent>
            </Card>

            {/* Bulk Actions */}
            {selectedCommissionIds.length > 0 && (
                <Card className="border-2 border-accent bg-accent/10 rounded-3xl">
                    <CardContent className="p-4">
                        <div className="flex items-center justify-between">
                            <div className="flex items-center gap-4">
                                <span className="font-medium">
                                    {selectedCommissionIds.length} comissões selecionadas
                                </span>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={toggleSelectAll}
                                >
                                    Desmarcar Todas
                                </Button>
                            </div>
                            <div className="flex gap-2">
                                <Button
                                    onClick={handleBulkMarkPaid}
                                    disabled={isBulkMarking}
                                    className="bg-green-600 hover:bg-green-700 text-white"
                                >
                                    {isBulkMarking ? 'A marcar...' : 'Marcar como Pagas'}
                                </Button>
                            </div>
                        </div>
                    </CardContent>
                </Card>
            )}

            {/* Export Button */}
            <div className="flex justify-end">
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

            {/* Commissions List */}
            <div className="space-y-4">
                {commissionsData.length === 0 ? (
                    <Card className="border-0 shadow-xl rounded-3xl">
                        <CardContent className="p-12 text-center">
                            <Calendar size={64} className="text-neutral-600 mx-auto mb-4" />
                            <p className="text-slate-600">Nenhuma comissão encontrada</p>
                        </CardContent>
                    </Card>
                ) : (
                    <>
                        {/* Select All Checkbox */}
                        {commissionsData.length > 0 && (
                            <Card className="border-0 shadow-xl rounded-3xl">
                                <CardContent className="p-4 flex items-center justify-between gap-2">
                                    <div className="flex items-center gap-2">
                                        <Checkbox
                                            checked={selectedCommissionIds.length === commissionsData.length && commissionsData.length > 0}
                                            onCheckedChange={toggleSelectAll}
                                        />
                                        <label className="text-sm font-medium cursor-pointer" onClick={toggleSelectAll}>
                                            Selecionar todas nesta página ({commissionsData.length})
                                        </label>
                                    </div>
                                    {from && to && (
                                        <span className="text-sm text-gray-500">
                                            A mostrar {from}–{to} de {total}
                                        </span>
                                    )}
                                </CardContent>
                            </Card>
                        )}
                        {commissionsData.map((commission) => (
                        <Card
                            key={commission.id}
                            className={`border-2 shadow-xl rounded-3xl ${getStatusColor(commission.status)}`}
                        >
                            <CardContent className="p-6">
                                <div className="flex items-start gap-4">
                                    {/* Checkbox for bulk selection */}
                                    <Checkbox
                                        checked={selectedCommissionIds.includes(commission.id)}
                                        onCheckedChange={() => toggleSelectCommission(commission.id)}
                                        className="mt-1"
                                    />

                                    {/* Commission Info */}
                                    <div className="flex-1 min-w-0">
                                        <div className="flex flex-wrap items-center justify-between gap-2 mb-4">
                                            <div className="min-w-0">
                                                <h3 className="text-lg font-bold text-primary break-words">
                                                    {commission.user_name}
                                                    {commission.agent_code && (
                                                        <span className="ml-2 text-sm font-medium text-gray-500">
                                                            Cód. {commission.agent_code}
                                                        </span>
                                                    )}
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

                                        {/* Receipt Uploader */}
                                        <div className="mt-4">
                                            <ReceiptUploader
                                                commissionId={commission.id}
                                                hasReceipt={commission.has_receipt}
                                                receiptFileName={commission.receipt_file_name}
                                                canDelete={!commission.is_paid}
                                                isPaid={commission.is_paid || commission.status === 'paid'}
                                                onUploadSuccess={() => {
                                                    // Reload the page to refresh commission data
                                                    router.reload({ 
                                                        only: ['commissions'],
                                                        preserveScroll: true 
                                                    });
                                                }}
                                                onDeleteSuccess={() => {
                                                    // Reload the page to refresh commission data
                                                    router.reload({ 
                                                        only: ['commissions'],
                                                        preserveScroll: true 
                                                    });
                                                }}
                                            />
                                        </div>

                                        {/* Actions */}
                                        <div className="flex flex-col sm:flex-row sm:flex-wrap gap-2 mt-4">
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
                                                    Resumo
                                                </Button>
                                            </ViewMoreCommission>
                                            <a href={route('cancellation-debt.page', commission.user_id)}>
                                                <Button variant="outline" size="sm" className="text-orange-700 border-orange-300 hover:bg-orange-50" title="Dívida, fundo de retenção e total a receber" aria-label="Gestão de cancelados: dívida, fundo de retenção e total a receber">
                                                    <AlertCircle size={14} className="mr-1" />
                                                    Gestão de cancelados
                                                </Button>
                                            </a>
                                            
                                            {commission.has_receipt && (
                                                <>
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() => window.open(apiUrl(`/api/commissions/${commission.id}/receipt/view`), '_blank')}
                                                    >
                                                        <FileCheck size={14} className="mr-1" />
                                                        Recibo
                                                    </Button>
                                                    <Button
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() => window.open(apiUrl(`/api/commissions/${commission.id}/receipt/download`), '_blank')}
                                                    >
                                                        <Download size={14} className="mr-1" />
                                                        Descarregar Recibo
                                                    </Button>
                                                </>
                                            )}
                                            
                                            {commission.has_receipt && !commission.is_paid && (
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={async () => {
                                                        if (!confirm('Tem a certeza que deseja marcar esta comissão como paga?')) {
                                                            return;
                                                        }
                                                        try {
                                                            const response = await window.axios.post(apiUrl(`/api/commissions/${commission.id}/mark-paid`));
                                                            const result = response.data;
                                                            if (result.success) {
                                                                handleToast({ message: 'Comissão marcada como paga', type: 'success' });
                                                                queryClient.invalidateQueries({ queryKey: ['commission-summary', commission.id] });
                                                                router.reload({ only: ['commissions'] });
                                                            } else {
                                                                throw new Error(result.message);
                                                            }
                                                        } catch (error) {
                                                            const msg = error.response?.data?.message || error.message;
                                                            handleToast({ message: msg, type: 'error' });
                                                        }
                                                    }}
                                                    className="bg-green-600 hover:bg-green-700 text-white"
                                                >
                                                    Marcar como Paga
                                                </Button>
                                            )}

                                            {commission.is_paid && (
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={async () => {
                                                        if (!confirm('Tem a certeza que deseja reverter esta comissão para Pendente de Pagamento?')) {
                                                            return;
                                                        }
                                                        try {
                                                            const response = await window.axios.post(apiUrl(`/api/commissions/${commission.id}/mark-unpaid`));
                                                            const result = response.data;
                                                            if (result.success) {
                                                                handleToast({ message: 'Comissão revertida para Pendente de Pagamento', type: 'success' });
                                                                queryClient.invalidateQueries({ queryKey: ['commission-summary', commission.id] });
                                                                router.reload({ only: ['commissions'] });
                                                            } else {
                                                                throw new Error(result.message);
                                                            }
                                                        } catch (error) {
                                                            const msg = error.response?.data?.message || error.message;
                                                            handleToast({ message: msg, type: 'error' });
                                                        }
                                                    }}
                                                    className="text-yellow-700 border-yellow-400 hover:bg-yellow-50"
                                                >
                                                    Reverter para Pendente
                                                </Button>
                                            )}
                                        </div>
                                    </div>
                                </div>
                            </CardContent>
                        </Card>
                        ))}

                        {/* Pagination */}
                        {paginationLinks.length > 3 && (
                            <div className="flex flex-wrap items-center justify-center gap-1 pt-2">
                                {paginationLinks.map((link, index) => (
                                    <button
                                        key={index}
                                        type="button"
                                        disabled={!link.url}
                                        onClick={() => goToPage(link.url)}
                                        className={`min-w-9 px-3 py-2 text-sm rounded-lg border transition-colors ${
                                            link.active
                                                ? 'bg-primary text-white border-primary'
                                                : link.url
                                                    ? 'bg-white text-gray-700 border-gray-300 hover:bg-gray-100'
                                                    : 'bg-gray-50 text-neutral-600 border-gray-200 cursor-not-allowed'
                                        }`}
                                        dangerouslySetInnerHTML={{ __html: link.label }}
                                    />
                                ))}
                            </div>
                        )}
                    </>
                )}
            </div>
        </div>
    );
}


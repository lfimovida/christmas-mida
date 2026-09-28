import React, { useState, useEffect } from 'react';
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, router, usePage } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import Modal from "@/Components/Modal";
import { Button } from "@/Components/ui/button";
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";
import { handleToast } from "@/Components/toast";
import { ChevronDown, ChevronRight, Folder, FolderOpen, Info } from 'lucide-react';

const MONTH_NAMES = [
    'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho',
    'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro',
];

export default function Escriturados({ auth, proposals = [], deededByMonth = [] }) {
    const { flash } = usePage().props;
    const [selectedIds, setSelectedIds] = useState(new Set());
    const [rowOverrides, setRowOverrides] = useState({});
    const [isProcessing, setIsProcessing] = useState(false);
    const [openMonths, setOpenMonths] = useState(new Set());
    const [confirmOpen, setConfirmOpen] = useState(false);
    // proposal id → producer user id, or '' for "ninguém recebe".
    const [producerSelections, setProducerSelections] = useState({});

    const todayIso = new Date().toISOString().split('T')[0];

    const monthLabel = (year, month) => `${MONTH_NAMES[month - 1] ?? ''} ${year}`;

    const toggleMonth = (key) => {
        setOpenMonths(prev => {
            const next = new Set(prev);
            next.has(key) ? next.delete(key) : next.add(key);
            return next;
        });
    };

    // Handle flash messages
    useEffect(() => {
        if (flash?.success) {
            handleToast({ message: flash.success, type: 'success' });
        }
        if (flash?.error) {
            handleToast({ message: flash.error, type: 'error' });
        }
    }, [flash]);

    const handleSelectAll = () => {
        if (selectedIds.size === proposals.length) {
            setSelectedIds(new Set());
        } else {
            const newSelected = new Set(proposals.map(p => p.id));
            const newOverrides = { ...rowOverrides };
            proposals.forEach(p => {
                if (!newOverrides[p.id]) {
                    newOverrides[p.id] = {
                        requested_capital: p.proposal_details?.requested_capital ?? '',
                        loan_capital: p.proposal_details?.loan_capital ?? '',
                        deed_date: todayIso,
                    };
                }
            });
            setRowOverrides(newOverrides);
            setSelectedIds(newSelected);
        }
    };

    const handleSelectOne = (id, proposal) => {
        const newSelected = new Set(selectedIds);
        if (newSelected.has(id)) {
            newSelected.delete(id);
        } else {
            newSelected.add(id);
            if (!rowOverrides[id]) {
                setRowOverrides(prev => ({
                    ...prev,
                    [id]: {
                        requested_capital: proposal.proposal_details?.requested_capital ?? '',
                        loan_capital: proposal.proposal_details?.loan_capital ?? '',
                        deed_date: todayIso,
                    },
                }));
            }
        }
        setSelectedIds(newSelected);
    };

    const handleOverrideChange = (id, field, value) => {
        setRowOverrides(prev => ({
            ...prev,
            [id]: { ...prev[id], [field]: value },
        }));
    };

    // Opens the confirmation step rather than deeding straight away. Who earns
    // the production is decided here and frozen into the funding — afterwards
    // there is no screen or command that can change it, so it has to be visible
    // (and correctable) before the write, not reported after it.
    const handleBulkUpdate = () => {
        if (selectedIds.size === 0) {
            handleToast({ message: 'Selecione pelo menos uma proposta', type: 'error' });
            return;
        }

        const seeded = {};
        proposals
            .filter(p => selectedIds.has(p.id))
            .forEach(p => { seeded[p.id] = p.producer_id ?? ''; });
        setProducerSelections(seeded);
        setConfirmOpen(true);
    };

    const submitBulkUpdate = () => {
        setIsProcessing(true);

        const proposals_payload = Array.from(selectedIds).map(id => {
            const ov = rowOverrides[id] || {};
            // Commission month defaults to the deed date's month unless explicitly set.
            const cmStr = ov.commission_month || (ov.deed_date || todayIso).slice(0, 7);
            const [cYear, cMonth] = cmStr.split('-');
            const producer = producerSelections[id];
            return {
                proposal_id: id,
                requested_capital: ov.requested_capital !== '' ? ov.requested_capital : undefined,
                loan_capital: ov.loan_capital !== '' ? ov.loan_capital : undefined,
                deed_date: ov.deed_date || undefined,
                commission_month: cMonth ? parseInt(cMonth, 10) : undefined,
                commission_year: cYear ? parseInt(cYear, 10) : undefined,
                // Always sent, including as null: null is a deliberate "ninguém
                // recebe", not an omission, and the backend re-validates it.
                producer_id: producer === '' || producer === undefined ? null : parseInt(producer, 10),
            };
        });

        router.post(route('financial.escriturados.bulk-update'), {
            proposals: proposals_payload,
        }, {
            preserveScroll: true,
            onSuccess: () => {
                setSelectedIds(new Set());
                setRowOverrides({});
                setProducerSelections({});
                setConfirmOpen(false);
                setIsProcessing(false);
            },
            onError: (errors) => {
                setIsProcessing(false);
                console.error('Error:', Object.keys(errors ?? {}).join(', '));
                handleToast({
                    message: 'Erro ao atualizar propostas. Por favor, tente novamente.',
                    type: 'error',
                });
            }
        });
    };

    const formatCurrency = (value) => {
        if (!value && value !== 0) return 'N/A';
        return new Intl.NumberFormat('pt-PT', {
            style: 'currency',
            currency: 'EUR'
        }).format(value);
    };

    const formatDate = (dateString) => {
        if (!dateString) return 'N/A';
        return new Date(dateString).toLocaleDateString('pt-PT');
    };

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                    Financiamentos Escriturados
                </h2>
            }
        >
            <Head title="Financiamentos Escriturados" />

            {/* Modal partilhado (LF-100369 B4): Esc e clique fora = Cancelar, e não fecha a meio do pedido */}
            <Modal
                show={confirmOpen}
                onClose={() => setConfirmOpen(false)}
                closeable={!isProcessing}
                maxWidth="3xl"
                labelledBy="escriturados-confirm-title"
                panelClassName="mb-0 max-h-[85vh] flex flex-col"
            >
                        <div className="p-5 sm:p-6 border-b border-neutral-200">
                            <h3 id="escriturados-confirm-title" className="text-primary font-extrabold text-lg">
                                Marcar {selectedIds.size} proposta(s) como prontas para comissões
                            </h3>
                            <p className="text-neutral-600 text-sm mt-1">
                                Confirma quem recebe a produção de cada processo. Depois de criado o
                                financiamento, esta atribuição não pode ser alterada.
                            </p>
                        </div>

                        <div className="overflow-y-auto p-5 sm:p-6 flex flex-col gap-3">
                            {proposals.filter(p => selectedIds.has(p.id)).map(p => {
                                const choices = p.producer_choices || {};
                                const selected = producerSelections[p.id] ?? '';
                                const nobody = selected === '';
                                return (
                                    <div key={p.id} className={`rounded-2xl border p-3 ${nobody ? 'border-warning/30 bg-warning-light' : 'border-neutral-200'}`}>
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <div className="min-w-0">
                                                <p className="font-semibold text-sm text-neutral-900 truncate">
                                                    {p.number || `Processo #${p.id}`}
                                                </p>
                                                <p className="text-xs text-neutral-600">
                                                    {formatCurrency(
                                                        (rowOverrides[p.id]?.loan_capital ?? p.proposal_details?.loan_capital)
                                                        || p.proposal_details?.requested_capital
                                                    )}
                                                </p>
                                            </div>
                                            <div className="flex flex-col items-end gap-1">
                                                <label htmlFor={`producer-${p.id}`} className="text-xs uppercase font-bold text-neutral-600">
                                                    Produção para
                                                </label>
                                                <select
                                                    id={`producer-${p.id}`}
                                                    value={selected}
                                                    onChange={(e) => setProducerSelections(prev => ({ ...prev, [p.id]: e.target.value }))}
                                                    className={cn(fieldClass(), "w-auto min-w-[220px]")}
                                                >
                                                    {/* Only people already attached to this process, so a
                                                        correction stays a correction. "Ninguém" is a real
                                                        choice — house production is legitimate. */}
                                                    <option value="">Ninguém recebe</option>
                                                    {Object.entries(choices).map(([id, name]) => (
                                                        <option key={id} value={id}>{name}</option>
                                                    ))}
                                                </select>
                                            </div>
                                        </div>
                                        {nobody && (
                                            <p className="text-xs text-warning mt-2">
                                                Ninguém recebe comissão de produção por este processo.
                                                {Object.keys(choices).length === 0
                                                    ? ' Não há no processo nenhuma pessoa elegível — define um responsável antes de escriturar, se quiseres que alguém receba.'
                                                    : ''}
                                            </p>
                                        )}
                                    </div>
                                );
                            })}
                        </div>

                        <div className="flex justify-end gap-2 p-5 sm:p-6 border-t border-neutral-200">
                            <Button
                                type="button"
                                variant="secondary"
                                onClick={() => setConfirmOpen(false)}
                                disabled={isProcessing}
                            >
                                Cancelar
                            </Button>
                            <Button
                                type="button"
                                variant="primary"
                                onClick={submitBulkUpdate}
                                disabled={isProcessing}
                            >
                                {isProcessing ? 'A processar…' : 'Confirmar'}
                            </Button>
                        </div>
            </Modal>

            <div className="py-12">
                <div className="max-w-7xl mx-auto sm:px-6 lg:px-8">
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                        <div className="p-6 text-neutral-900">
                            <div className="mb-6">
                                <p className="text-sm text-neutral-700 mb-4">
                                    Selecione as propostas que foram escrituradas e que devem ser marcadas como prontas para comissões.
                                    Os valores de capital e a data de escritura podem ser ajustados antes de confirmar.
                                </p>

                                {proposals.length === 0 ? (
                                    <div className="text-center py-8 text-neutral-600">
                                        Não existem propostas com estágio "Escriturado" à espera de processamento.
                                    </div>
                                ) : (
                                    <>
                                        <div className="flex flex-wrap justify-between items-center gap-3 mb-4">
                                            <div className="flex items-center gap-4">
                                                <label className="flex items-center cursor-pointer">
                                                    <input
                                                        type="checkbox"
                                                        checked={selectedIds.size === proposals.length && proposals.length > 0}
                                                        onChange={handleSelectAll}
                                                        className="mr-2 h-4 w-4 text-primary focus:ring-primary border-neutral-200 rounded-none"
                                                    />
                                                    <span className="text-sm font-medium">
                                                        Selecionar todas ({proposals.length})
                                                    </span>
                                                </label>

                                                {selectedIds.size > 0 && (
                                                    <span className="text-sm text-neutral-700">
                                                        {selectedIds.size} selecionada(s)
                                                    </span>
                                                )}
                                            </div>

                                            <PrimaryButton
                                                onClick={handleBulkUpdate}
                                                disabled={selectedIds.size === 0 || isProcessing}
                                                className="disabled:opacity-50 disabled:cursor-not-allowed"
                                            >
                                                {isProcessing ? 'Processando...' : `Marcar ${selectedIds.size > 0 ? selectedIds.size : ''} como prontas para comissões`}
                                            </PrimaryButton>
                                        </div>

                                        <div className="overflow-x-auto">
                                            <table className="min-w-full divide-y divide-neutral-100">
                                                <thead className="bg-neutral-50">
                                                    <tr>
                                                        <th className="px-4 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider"></th>
                                                        <th className="px-4 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">Número</th>
                                                        <th className="px-4 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">Produção para</th>
                                                        <th className="px-4 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">Estado Atual</th>
                                                        <th className="px-4 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">Capital Solicitado</th>
                                                        <th className="px-4 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">Capital Empréstimo</th>
                                                        <th className="px-4 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">Data Escritura</th>
                                                        <th className="px-4 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">Mês Comissão</th>
                                                        <th className="px-4 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">Data Criação</th>
                                                    </tr>
                                                </thead>
                                                <tbody className="bg-white divide-y divide-neutral-100">
                                                    {proposals.map((proposal) => {
                                                        const isSelected = selectedIds.has(proposal.id);
                                                        const overrides = rowOverrides[proposal.id] || {};
                                                        return (
                                                            <tr key={proposal.id} className={isSelected ? 'bg-blue-50' : 'hover:bg-neutral-50'}>
                                                                <td className="px-4 py-3 whitespace-nowrap">
                                                                    <input
                                                                        type="checkbox"
                                                                        checked={isSelected}
                                                                        onChange={() => handleSelectOne(proposal.id, proposal)}
                                                                        className="h-4 w-4 text-primary focus:ring-primary border-neutral-200 rounded-none"
                                                                    />
                                                                </td>
                                                                <td className="px-4 py-3 whitespace-nowrap text-sm font-medium text-neutral-900">
                                                                    {proposal.number || 'N/A'}
                                                                </td>
                                                                {/* Who gets the production — the same person the
                                                                    confirmation dialog proposes. Showing the creator
                                                                    here meant a reassigned process listed one name in
                                                                    the table and another in the dialog. */}
                                                                <td className="px-4 py-3 whitespace-nowrap text-sm text-neutral-600">
                                                                    {proposal.producer_name || <span className="text-amber-700">Ninguém</span>}
                                                                </td>
                                                                <td className="px-4 py-3 whitespace-nowrap text-sm text-neutral-600">
                                                                    {proposal.status?.name || 'N/A'}
                                                                </td>
                                                                <td className="px-4 py-3 whitespace-nowrap text-sm text-neutral-600">
                                                                    {isSelected ? (
                                                                        <input
                                                                            type="number"
                                                                            min="0"
                                                                            step="0.01"
                                                                            value={overrides.requested_capital ?? ''}
                                                                            onChange={e => handleOverrideChange(proposal.id, 'requested_capital', e.target.value)}
                                                                            className="w-32 border border-neutral-200 rounded-full px-2 py-1 text-sm"
                                                                            placeholder="Capital"
                                                                        />
                                                                    ) : (
                                                                        formatCurrency(proposal.proposal_details?.requested_capital)
                                                                    )}
                                                                </td>
                                                                <td className="px-4 py-3 whitespace-nowrap text-sm text-neutral-600">
                                                                    {isSelected ? (
                                                                        <input
                                                                            type="number"
                                                                            min="0"
                                                                            step="0.01"
                                                                            value={overrides.loan_capital ?? ''}
                                                                            onChange={e => handleOverrideChange(proposal.id, 'loan_capital', e.target.value)}
                                                                            className="w-32 border border-neutral-200 rounded-full px-2 py-1 text-sm"
                                                                            placeholder="Empréstimo"
                                                                        />
                                                                    ) : (
                                                                        formatCurrency(proposal.proposal_details?.loan_capital)
                                                                    )}
                                                                </td>
                                                                <td className="px-4 py-3 whitespace-nowrap text-sm text-neutral-600">
                                                                    {isSelected ? (
                                                                        <input
                                                                            type="date"
                                                                            value={overrides.deed_date || todayIso}
                                                                            onChange={e => handleOverrideChange(proposal.id, 'deed_date', e.target.value)}
                                                                            className="border border-neutral-200 rounded-full px-2 py-1 text-sm"
                                                                        />
                                                                    ) : (
                                                                        <span className="text-neutral-600">—</span>
                                                                    )}
                                                                </td>
                                                                <td className="px-4 py-3 whitespace-nowrap text-sm text-neutral-600">
                                                                    {isSelected ? (
                                                                        <input
                                                                            type="month"
                                                                            value={overrides.commission_month || (overrides.deed_date || todayIso).slice(0, 7)}
                                                                            onChange={e => handleOverrideChange(proposal.id, 'commission_month', e.target.value)}
                                                                            className="border border-neutral-200 rounded-full px-2 py-1 text-sm"
                                                                            title="Mês em que o crédito conta para comissões"
                                                                        />
                                                                    ) : (
                                                                        <span className="text-neutral-600">—</span>
                                                                    )}
                                                                </td>
                                                                <td className="px-4 py-3 whitespace-nowrap text-sm text-neutral-600">
                                                                    {formatDate(proposal.created_at)}
                                                                </td>
                                                            </tr>
                                                        );
                                                    })}
                                                </tbody>
                                            </table>
                                        </div>
                                    </>
                                )}
                            </div>
                        </div>
                    </div>

                    {/* Deeded financings organised into monthly folders */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg mt-6">
                        <div className="p-6 text-neutral-900">
                            <h3 className="font-semibold text-lg mb-1">Escriturados por Mês</h3>
                            <p className="text-sm text-neutral-700 mb-4">
                                Histórico de financiamentos escriturados, organizados por mês de escritura.
                            </p>

                            {deededByMonth.length === 0 ? (
                                <div className="text-center py-8 text-neutral-600">
                                    Ainda não existem financiamentos escriturados.
                                </div>
                            ) : (
                                <div className="space-y-2">
                                    {deededByMonth.map((folder) => {
                                        const isOpen = openMonths.has(folder.key);
                                        return (
                                            <div key={folder.key} className="border border-neutral-100 rounded-lg">
                                                <button
                                                    type="button"
                                                    onClick={() => toggleMonth(folder.key)}
                                                    className="w-full flex items-center justify-between px-4 py-3 hover:bg-neutral-50"
                                                >
                                                    <div className="flex items-center gap-3">
                                                        {isOpen ? <ChevronDown size={18} className="text-neutral-600" /> : <ChevronRight size={18} className="text-neutral-600" />}
                                                        {isOpen ? <FolderOpen size={20} className="text-primary" /> : <Folder size={20} className="text-primary" />}
                                                        <span className="font-medium capitalize">{monthLabel(folder.year, folder.month)}</span>
                                                        <span className="text-sm text-neutral-600">
                                                            {folder.count} {folder.count === 1 ? 'escriturado' : 'escriturados'}
                                                        </span>
                                                    </div>
                                                    <span className="text-sm font-semibold text-neutral-800">{formatCurrency(folder.total)}</span>
                                                </button>

                                                {isOpen && (
                                                    <div className="border-t border-neutral-100 overflow-x-auto">
                                                        <table className="min-w-full divide-y divide-neutral-100">
                                                            <thead className="bg-neutral-50">
                                                                <tr>
                                                                    <th className="px-4 py-2 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">Número</th>
                                                                    <th className="px-4 py-2 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">Produção para</th>
                                                                    <th className="px-4 py-2 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">Data Escritura</th>
                                                                    <th className="px-4 py-2 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">Mês Comissão</th>
                                                                    <th className="px-4 py-2 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">Montante</th>
                                                                </tr>
                                                            </thead>
                                                            <tbody className="bg-white divide-y divide-neutral-100">
                                                                {folder.items.map((item) => {
                                                                    // Highlight when the commission pays in a different
                                                                    // month than the deed's folder, so the divergence is
                                                                    // visible at a glance.
                                                                    const differs = item.commission_month
                                                                        && (item.commission_month !== folder.month || item.commission_year !== folder.year);
                                                                    return (
                                                                        <tr key={item.id} className="hover:bg-neutral-50">
                                                                            <td className="px-4 py-2 whitespace-nowrap text-sm font-medium text-neutral-900">{item.number || 'N/A'}</td>
                                                                            <td className="px-4 py-2 whitespace-nowrap text-sm text-neutral-600">{item.consultor || 'N/A'}</td>
                                                                            <td className="px-4 py-2 whitespace-nowrap text-sm text-neutral-600">{formatDate(item.deed_date)}</td>
                                                                            <td className="px-4 py-2 whitespace-nowrap text-sm">
                                                                                {item.commission_month ? (
                                                                                    <span
                                                                                        className={differs
                                                                                            ? 'inline-flex items-center gap-1 rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-800 capitalize cursor-help'
                                                                                            : 'text-neutral-600 capitalize'}
                                                                                        title={differs
                                                                                            ? `Este processo foi escriturado em ${monthLabel(folder.year, folder.month).toLowerCase()}, mas a comissão é paga em ${monthLabel(item.commission_year, item.commission_month).toLowerCase()} (mês escolhido ao marcar como pronto para comissões).`
                                                                                            : undefined}
                                                                                    >
                                                                                        {differs && <Info size={12} className="shrink-0" />}
                                                                                        {monthLabel(item.commission_year, item.commission_month)}
                                                                                    </span>
                                                                                ) : (
                                                                                    <span className="text-neutral-600">—</span>
                                                                                )}
                                                                            </td>
                                                                            <td className="px-4 py-2 whitespace-nowrap text-sm text-neutral-600">{formatCurrency(item.deed_amount)}</td>
                                                                        </tr>
                                                                    );
                                                                })}
                                                            </tbody>
                                                        </table>
                                                    </div>
                                                )}
                                            </div>
                                        );
                                    })}
                                </div>
                            )}
                        </div>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

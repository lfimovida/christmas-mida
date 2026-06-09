import React, { useState, useEffect } from 'react';
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, router, usePage } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import { handleToast } from "@/Components/toast";

export default function Escriturados({ auth, proposals = [] }) {
    const { flash } = usePage().props;
    const [selectedIds, setSelectedIds] = useState(new Set());
    const [rowOverrides, setRowOverrides] = useState({});
    const [isProcessing, setIsProcessing] = useState(false);

    const todayIso = new Date().toISOString().split('T')[0];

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

    const handleBulkUpdate = () => {
        if (selectedIds.size === 0) {
            alert('Por favor, selecione pelo menos uma proposta');
            return;
        }

        if (!confirm(`Tem certeza que deseja marcar ${selectedIds.size} proposta(s) como prontas para comissões? Isso as tornará disponíveis para cálculo de comissões.`)) {
            return;
        }

        setIsProcessing(true);

        const proposals_payload = Array.from(selectedIds).map(id => {
            const ov = rowOverrides[id] || {};
            // Commission month defaults to the deed date's month unless explicitly set.
            const cmStr = ov.commission_month || (ov.deed_date || todayIso).slice(0, 7);
            const [cYear, cMonth] = cmStr.split('-');
            return {
                proposal_id: id,
                requested_capital: ov.requested_capital !== '' ? ov.requested_capital : undefined,
                loan_capital: ov.loan_capital !== '' ? ov.loan_capital : undefined,
                deed_date: ov.deed_date || undefined,
                commission_month: cMonth ? parseInt(cMonth, 10) : undefined,
                commission_year: cYear ? parseInt(cYear, 10) : undefined,
            };
        });

        router.post(route('financial.escriturados.bulk-update'), {
            proposals: proposals_payload,
        }, {
            preserveScroll: true,
            onSuccess: () => {
                setSelectedIds(new Set());
                setRowOverrides({});
                setIsProcessing(false);
            },
            onError: (errors) => {
                setIsProcessing(false);
                console.error('Error:', errors);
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
                <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                    Financiamentos Escriturados
                </h2>
            }
        >
            <Head title="Financiamentos Escriturados" />

            <div className="py-12">
                <div className="max-w-7xl mx-auto sm:px-6 lg:px-8">
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                        <div className="p-6 text-gray-900">
                            <div className="mb-6">
                                <p className="text-sm text-gray-600 mb-4">
                                    Selecione as propostas que foram escrituradas e que devem ser marcadas como prontas para comissões.
                                    Os valores de capital e a data de escritura podem ser ajustados antes de confirmar.
                                </p>

                                {proposals.length === 0 ? (
                                    <div className="text-center py-8 text-gray-500">
                                        Não existem propostas com estágio "Escriturado" à espera de processamento.
                                    </div>
                                ) : (
                                    <>
                                        <div className="flex justify-between items-center mb-4">
                                            <div className="flex items-center gap-4">
                                                <label className="flex items-center cursor-pointer">
                                                    <input
                                                        type="checkbox"
                                                        checked={selectedIds.size === proposals.length && proposals.length > 0}
                                                        onChange={handleSelectAll}
                                                        className="mr-2 h-4 w-4 text-primary focus:ring-primary border-gray-300 rounded"
                                                    />
                                                    <span className="text-sm font-medium">
                                                        Selecionar todas ({proposals.length})
                                                    </span>
                                                </label>

                                                {selectedIds.size > 0 && (
                                                    <span className="text-sm text-gray-600">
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
                                            <table className="min-w-full divide-y divide-gray-200">
                                                <thead className="bg-gray-50">
                                                    <tr>
                                                        <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider"></th>
                                                        <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Número</th>
                                                        <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Consultor</th>
                                                        <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Estado Atual</th>
                                                        <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Capital Solicitado</th>
                                                        <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Capital Empréstimo</th>
                                                        <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Data Escritura</th>
                                                        <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Mês Comissão</th>
                                                        <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Data Criação</th>
                                                    </tr>
                                                </thead>
                                                <tbody className="bg-white divide-y divide-gray-200">
                                                    {proposals.map((proposal) => {
                                                        const isSelected = selectedIds.has(proposal.id);
                                                        const overrides = rowOverrides[proposal.id] || {};
                                                        return (
                                                            <tr key={proposal.id} className={isSelected ? 'bg-blue-50' : 'hover:bg-gray-50'}>
                                                                <td className="px-4 py-3 whitespace-nowrap">
                                                                    <input
                                                                        type="checkbox"
                                                                        checked={isSelected}
                                                                        onChange={() => handleSelectOne(proposal.id, proposal)}
                                                                        className="h-4 w-4 text-primary focus:ring-primary border-gray-300 rounded"
                                                                    />
                                                                </td>
                                                                <td className="px-4 py-3 whitespace-nowrap text-sm font-medium text-gray-900">
                                                                    {proposal.number || 'N/A'}
                                                                </td>
                                                                <td className="px-4 py-3 whitespace-nowrap text-sm text-gray-500">
                                                                    {proposal.creator?.name || 'N/A'}
                                                                </td>
                                                                <td className="px-4 py-3 whitespace-nowrap text-sm text-gray-500">
                                                                    {proposal.status?.name || 'N/A'}
                                                                </td>
                                                                <td className="px-4 py-3 whitespace-nowrap text-sm text-gray-500">
                                                                    {isSelected ? (
                                                                        <input
                                                                            type="number"
                                                                            min="0"
                                                                            step="0.01"
                                                                            value={overrides.requested_capital ?? ''}
                                                                            onChange={e => handleOverrideChange(proposal.id, 'requested_capital', e.target.value)}
                                                                            className="w-32 border border-gray-300 rounded px-2 py-1 text-sm"
                                                                            placeholder="Capital"
                                                                        />
                                                                    ) : (
                                                                        formatCurrency(proposal.proposal_details?.requested_capital)
                                                                    )}
                                                                </td>
                                                                <td className="px-4 py-3 whitespace-nowrap text-sm text-gray-500">
                                                                    {isSelected ? (
                                                                        <input
                                                                            type="number"
                                                                            min="0"
                                                                            step="0.01"
                                                                            value={overrides.loan_capital ?? ''}
                                                                            onChange={e => handleOverrideChange(proposal.id, 'loan_capital', e.target.value)}
                                                                            className="w-32 border border-gray-300 rounded px-2 py-1 text-sm"
                                                                            placeholder="Empréstimo"
                                                                        />
                                                                    ) : (
                                                                        formatCurrency(proposal.proposal_details?.loan_capital)
                                                                    )}
                                                                </td>
                                                                <td className="px-4 py-3 whitespace-nowrap text-sm text-gray-500">
                                                                    {isSelected ? (
                                                                        <input
                                                                            type="date"
                                                                            value={overrides.deed_date || todayIso}
                                                                            onChange={e => handleOverrideChange(proposal.id, 'deed_date', e.target.value)}
                                                                            className="border border-gray-300 rounded px-2 py-1 text-sm"
                                                                        />
                                                                    ) : (
                                                                        <span className="text-gray-400">—</span>
                                                                    )}
                                                                </td>
                                                                <td className="px-4 py-3 whitespace-nowrap text-sm text-gray-500">
                                                                    {isSelected ? (
                                                                        <input
                                                                            type="month"
                                                                            value={overrides.commission_month || (overrides.deed_date || todayIso).slice(0, 7)}
                                                                            onChange={e => handleOverrideChange(proposal.id, 'commission_month', e.target.value)}
                                                                            className="border border-gray-300 rounded px-2 py-1 text-sm"
                                                                            title="Mês em que o crédito conta para comissões"
                                                                        />
                                                                    ) : (
                                                                        <span className="text-gray-400">—</span>
                                                                    )}
                                                                </td>
                                                                <td className="px-4 py-3 whitespace-nowrap text-sm text-gray-500">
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
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

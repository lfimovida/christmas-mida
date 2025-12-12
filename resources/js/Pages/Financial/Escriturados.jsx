import React, { useState, useEffect } from 'react';
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, router, useForm, usePage } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import { handleToast } from "@/Components/toast";

export default function Escriturados({ auth, proposals = [] }) {
    const { flash } = usePage().props;
    const [selectedIds, setSelectedIds] = useState(new Set());
    const [isProcessing, setIsProcessing] = useState(false);

    // Handle flash messages
    useEffect(() => {
        if (flash?.success) {
            handleToast({
                message: flash.success,
                type: 'success',
            });
        }
        if (flash?.error) {
            handleToast({
                message: flash.error,
                type: 'error',
            });
        }
    }, [flash]);

    const handleSelectAll = () => {
        if (selectedIds.size === proposals.length) {
            setSelectedIds(new Set());
        } else {
            setSelectedIds(new Set(proposals.map(p => p.id)));
        }
    };

    const handleSelectOne = (id) => {
        const newSelected = new Set(selectedIds);
        if (newSelected.has(id)) {
            newSelected.delete(id);
        } else {
            newSelected.add(id);
        }
        setSelectedIds(newSelected);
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

        router.post(route('financial.escriturados.bulk-update'), {
            proposal_ids: Array.from(selectedIds)
        }, {
            preserveScroll: true,
            onSuccess: () => {
                setSelectedIds(new Set());
                setIsProcessing(false);
                // The redirect will automatically reload the proposals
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
        if (!value) return 'N/A';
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
                                    Selecione as propostas que foram escrituradas e que devem ser marcadas como prontas para comissões 
                                    para ficarem disponíveis para cálculo de comissões.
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
                                                        <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                                            <input
                                                                type="checkbox"
                                                                checked={selectedIds.size === proposals.length && proposals.length > 0}
                                                                onChange={handleSelectAll}
                                                                className="h-4 w-4 text-primary focus:ring-primary border-gray-300 rounded"
                                                            />
                                                        </th>
                                                        <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                                            Número
                                                        </th>
                                                        <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                                            Consultor
                                                        </th>
                                                        <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                                            Estado Atual
                                                        </th>
                                                        <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                                            Capital Solicitado
                                                        </th>
                                                        <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                                            Capital Empréstimo
                                                        </th>
                                                        <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                                            Data Criação
                                                        </th>
                                                    </tr>
                                                </thead>
                                                <tbody className="bg-white divide-y divide-gray-200">
                                                    {proposals.map((proposal) => (
                                                        <tr key={proposal.id} className="hover:bg-gray-50">
                                                            <td className="px-6 py-4 whitespace-nowrap">
                                                                <input
                                                                    type="checkbox"
                                                                    checked={selectedIds.has(proposal.id)}
                                                                    onChange={() => handleSelectOne(proposal.id)}
                                                                    className="h-4 w-4 text-primary focus:ring-primary border-gray-300 rounded"
                                                                />
                                                            </td>
                                                            <td className="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900">
                                                                {proposal.number || 'N/A'}
                                                            </td>
                                                            <td className="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                                                {proposal.creator?.name || 'N/A'}
                                                            </td>
                                                            <td className="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                                                {proposal.status?.name || 'N/A'}
                                                            </td>
                                                            <td className="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                                                {formatCurrency(proposal.proposal_details?.requested_capital)}
                                                            </td>
                                                            <td className="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                                                {formatCurrency(proposal.proposal_details?.loan_capital)}
                                                            </td>
                                                            <td className="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                                                {formatDate(proposal.created_at)}
                                                            </td>
                                                        </tr>
                                                    ))}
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


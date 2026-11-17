import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, Link, router, usePage } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import { useState, useEffect } from "react";
import { getAllDrafts, importLocalDrafts, isLocalStorageAvailable } from "@/Utils/draftStorage";
import { handleToast } from "@/Components/toast";

/**
 * LF-324 — os rascunhos vêm da conta do utilizador (prop `drafts`, só os do
 * próprio, sem o conteúdo). Os que ainda estejam no localStorage deste browser
 * (anteriores ao LF-324) podem ser enviados para a conta uma vez.
 */
export default function Drafts({ auth, drafts = [], retentionDays = 30 }) {
    // Credit-only users have no business on the sector chooser (it offers
    // insurance): send them straight into the funding wizard instead.
    const pageProps = usePage().props;
    const currentUser = pageProps?.auth?.user;
    // LF-100557 — só os rascunhos locais de quem está na sessão (id vindo do servidor).
    const ownerId = pageProps?.authUserId ?? null;
    const newProposalRoute = currentUser && currentUser.can_access_insurance === false
        ? 'proposal.start-funding'
        : 'proposal.business-sector';

    const [localCount, setLocalCount] = useState(0);
    const [importing, setImporting] = useState(false);

    useEffect(() => {
        setLocalCount(isLocalStorageAvailable() ? getAllDrafts(ownerId).length : 0);
    }, [ownerId]);

    const handleImport = async () => {
        setImporting(true);
        try {
            const { imported, failed } = await importLocalDrafts(ownerId);
            setLocalCount(getAllDrafts(ownerId).length);
            handleToast({
                message: failed > 0
                    ? `${imported} rascunho(s) enviados para a sua conta; ${failed} não foram aceites.`
                    : `${imported} rascunho(s) enviados para a sua conta.`,
                type: failed > 0 ? 'error' : 'success',
            });
            router.reload({ only: ['drafts'] });
        } finally {
            setImporting(false);
        }
    };

    const getBusinessSectorName = (sectorId) => {
        const sectors = {
            1: 'Seguros',
            2: 'Financiamentos',
        };
        return sectors[sectorId] || 'Desconhecido';
    };

    const formatDate = (timestamp) => {
        if (!timestamp) return '-';
        const date = new Date(timestamp);
        return date.toLocaleDateString('pt-PT', {
            year: 'numeric',
            month: 'long',
            day: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
        });
    };

    const handleDeleteDraft = (draftId) => {
        if (confirm('Tem a certeza que deseja eliminar este rascunho?')) {
            router.delete(route('proposal.drafts.destroy', draftId), {
                preserveScroll: true,
                onSuccess: () => handleToast({ message: 'Rascunho eliminado com sucesso!', type: 'success' }),
                onError: () => handleToast({ message: 'Erro ao eliminar rascunho', type: 'error' }),
            });
        }
    };

    const handleLoadDraft = (draft) => {
        // O servidor lê o rascunho da conta; o pedido só leva o id.
        router.post(route('proposal.restore-draft', draft.id), {}, {
            onSuccess: () => {
                handleToast({
                    message: 'Rascunho restaurado com sucesso!',
                    type: 'success',
                });
            },
            onError: () => {
                handleToast({
                    message: 'Erro ao restaurar rascunho',
                    type: 'error',
                });
            },
        });
    };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Rascunhos de Propostas" />
            
            <div className="py-6">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="bg-white overflow-hidden shadow-sm rounded-lg">
                        <div className="p-6">
                            <div className="flex justify-between items-center mb-6">
                                <h2 className="text-2xl font-bold text-neutral-900">Rascunhos de Propostas</h2>
                                <PrimaryButton href={route(newProposalRoute)}>
                                    Criar Nova Proposta
                                </PrimaryButton>
                            </div>

                            <div className="bg-blue-50 border-l-4 border-blue-400 p-4 mb-4">
                                <div className="flex">
                                    <div className="flex-shrink-0">
                                        <svg className="h-5 w-5 text-blue-400" viewBox="0 0 20 20" fill="currentColor">
                                            <path fillRule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clipRule="evenodd" />
                                        </svg>
                                    </div>
                                    <div className="ml-3">
                                        <p className="text-sm text-blue-700">
                                            <strong>Nota:</strong> Os rascunhos ficam guardados na sua conta e pode continuá-los em qualquer dispositivo. Só você os vê. São apagados {retentionDays} dias depois da última gravação. Os documentos (Cartão de Cidadão, documento importante) não ficam no rascunho: volta a carregá-los ao continuar.
                                        </p>
                                    </div>
                                </div>
                            </div>

                            {localCount > 0 && (
                                <div className="bg-yellow-50 border-l-4 border-yellow-400 p-4 mb-4 flex flex-wrap items-center justify-between gap-3">
                                    <p className="text-sm text-yellow-800">
                                        Tem {localCount} rascunho(s) guardados só neste navegador. Envie-os para a sua conta para os continuar noutro dispositivo.
                                    </p>
                                    <PrimaryButton type="button" onClick={handleImport} disabled={importing}>
                                        {importing ? 'A enviar...' : 'Enviar para a minha conta'}
                                    </PrimaryButton>
                                </div>
                            )}

                            {drafts.length === 0 ? (
                                <div className="text-center py-12">
                                    <p className="text-neutral-600 text-lg">Não tem rascunhos guardados.</p>
                                    <Link href={route(newProposalRoute)} className="text-primary hover:underline mt-4 inline-block">
                                        Criar uma nova proposta
                                    </Link>
                                </div>
                            ) : (
                                <div className="overflow-x-auto">
                                    <table className="min-w-full divide-y divide-neutral-100">
                                        <thead className="bg-neutral-50">
                                            <tr>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">
                                                    Tipo
                                                </th>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">
                                                    Cliente
                                                </th>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">
                                                    Última gravação
                                                </th>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">
                                                    Ações
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody className="bg-white divide-y divide-neutral-100">
                                            {drafts.map((draft) => {
                                                const businessSectorId = draft.business_sector_id;
                                                return (
                                                    <tr key={draft.id}>
                                                        <td className="px-6 py-4 whitespace-nowrap">
                                                            <div className="text-sm font-medium text-neutral-900">
                                                                {draft.name || getBusinessSectorName(businessSectorId)}
                                                            </div>
                                                        </td>
                                                        <td className="px-6 py-4 whitespace-nowrap">
                                                            <div className="text-sm text-neutral-600">
                                                                {draft.client || '-'}
                                                            </div>
                                                        </td>
                                                        <td className="px-6 py-4 whitespace-nowrap">
                                                            <div className="text-sm text-neutral-600">
                                                                {formatDate(draft.updated_at)}
                                                            </div>
                                                        </td>
                                                        <td className="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                                            <div className="flex gap-2">
                                                                <button
                                                                    onClick={() => handleLoadDraft(draft)}
                                                                    className="text-primary hover:text-primary-dark"
                                                                >
                                                                    Continuar
                                                                </button>
                                                                <button
                                                                    onClick={() => handleDeleteDraft(draft.id)}
                                                                    className="text-red-600 hover:text-red-800"
                                                                >
                                                                    Eliminar
                                                                </button>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                );
                                            })}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </div>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}


import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, Link, router, usePage } from "@inertiajs/react";
import PrimaryButton from "@/Components/PrimaryButton";
import { useState, useEffect } from "react";
import { getAllDrafts, deleteDraft, isLocalStorageAvailable } from "@/Utils/draftStorage";
import { handleToast } from "@/Components/toast";

export default function Drafts({ auth }) {
    // Credit-only users have no business on the sector chooser (it offers
    // insurance): send them straight into the funding wizard instead.
    const pageProps = usePage().props;
    const currentUser = pageProps?.auth?.user;
    // LF-100557 — só os rascunhos de quem está na sessão (id vindo do servidor).
    const ownerId = pageProps?.authUserId ?? null;
    const newProposalRoute = currentUser && currentUser.can_access_insurance === false
        ? 'proposal.start-funding'
        : 'proposal.business-sector';

    const [drafts, setDrafts] = useState([]);
    const [loading, setLoading] = useState(true);

    useEffect(() => {
        if (isLocalStorageAvailable()) {
            setDrafts(getAllDrafts(ownerId));
        }
        setLoading(false);
    }, [ownerId]);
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
            if (deleteDraft(draftId, ownerId)) {
                setDrafts(getAllDrafts(ownerId));
                handleToast({
                    message: 'Rascunho eliminado com sucesso!',
                    type: 'success',
                });
            } else {
                handleToast({
                    message: 'Erro ao eliminar rascunho',
                    type: 'error',
                });
            }
        }
    };

    const handleLoadDraft = (draft) => {
        // Restore session data from draft
        router.post(route('proposal.restore-draft'), { draft_data: draft.data }, {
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
                <div className="max-w-7xl mx-auto sm:px-6 lg:px-8">
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                        <div className="p-6">
                            <div className="flex justify-between items-center mb-6">
                                <h2 className="text-2xl font-bold text-neutral-900">Rascunhos de Propostas</h2>
                                <PrimaryButton href={route(newProposalRoute)}>
                                    Criar Nova Proposta
                                </PrimaryButton>
                            </div>

                            {!isLocalStorageAvailable() ? (
                                <div className="bg-yellow-50 border-l-4 border-yellow-400 p-4 mb-4">
                                    <div className="flex">
                                        <div className="flex-shrink-0">
                                            <svg className="h-5 w-5 text-yellow-400" viewBox="0 0 20 20" fill="currentColor">
                                                <path fillRule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clipRule="evenodd" />
                                            </svg>
                                        </div>
                                        <div className="ml-3">
                                            <p className="text-sm text-yellow-700">
                                                <strong>Aviso:</strong> O armazenamento local não está disponível. Os rascunhos são guardados apenas no seu navegador e serão perdidos se limpar os dados do navegador ou usar um dispositivo diferente.
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            ) : (
                                <div className="bg-blue-50 border-l-4 border-blue-400 p-4 mb-4">
                                    <div className="flex">
                                        <div className="flex-shrink-0">
                                            <svg className="h-5 w-5 text-blue-400" viewBox="0 0 20 20" fill="currentColor">
                                                <path fillRule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clipRule="evenodd" />
                                            </svg>
                                        </div>
                                        <div className="ml-3">
                                            <p className="text-sm text-blue-700">
                                                <strong>Nota:</strong> Os rascunhos são guardados apenas no seu navegador. Se limpar os dados do navegador ou usar um dispositivo diferente, os rascunhos serão perdidos.
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            )}

                            {loading ? (
                                <div className="text-center py-12">
                                    <p className="text-neutral-600">A carregar rascunhos...</p>
                                </div>
                            ) : drafts.length === 0 ? (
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
                                                    Data de Criação
                                                </th>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-neutral-600 uppercase tracking-wider">
                                                    Ações
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody className="bg-white divide-y divide-neutral-100">
                                            {drafts.map((draft) => {
                                                const businessSectorId = draft.data?.steps?.['proposal.business-sector']?.business_sector;
                                                return (
                                                    <tr key={draft.id}>
                                                        <td className="px-6 py-4 whitespace-nowrap">
                                                            <div className="text-sm font-medium text-neutral-900">
                                                                {draft.name || getBusinessSectorName(businessSectorId)}
                                                            </div>
                                                        </td>
                                                        <td className="px-6 py-4 whitespace-nowrap">
                                                            <div className="text-sm text-neutral-600">
                                                                {formatDate(draft.timestamp)}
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


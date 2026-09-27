import React from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, router } from "@inertiajs/react";
import { IoMdDownload } from "react-icons/io";
import { Trash2, Pencil } from "lucide-react";
import DetailsProposal from "@/Components/Proposals/Review/Details";
import SingleSelectionInput from "@/Components/SingleSelectionInput";
import TextAreaInput from "@/Components/TextAreaInput";
import MonetaryInput from "@/Components/MonetaryInput";
import { useForm, Link } from "@inertiajs/react";
import TitleWithErrorInput from "@/Components/TitleWithErrorInput";
import { useState, useEffect } from "react";
import StatusHistoryModal from "@/Components/Proposals/Review/Modal/StatusHistoryModal";
import ApprovalSuccessModal from "@/Components/Proposals/Review/Modal/ApprovalSuccessModal";
import CCDocumentDisplay from "@/Components/Proposals/CCDocumentDisplay";
import CCUploader from "@/Components/Proposals/CCUploader";
import DeleteConfirmationDialog from "@/Components/DeleteConfirmationDialog";
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle, DialogDescription } from "@/Components/ui/dialog";
import { Button } from "@/Components/ui/button";
import { FaSpinner } from "react-icons/fa";
import { handleToast } from "@/Components/toast";
import AssignmentCard from "@/Components/AssignmentCard";
import PolicyPriceHistory from "@/Components/PolicyPriceHistory";
import PolicyNumberHistory from "@/Components/PolicyNumberHistory";

export default function ReviewInsuranceProposal({
    auth,
    proposal,
    statuses,
    statusHistory,
    policy,
    numberHistory = [],
    userRole,
    canEdit = true,
    canEditCC = false,
    ccDocuments = [],
    titularsForCC = [],
    importantDocuments = [],
    isCoordinator = false,
    isMock = false,
    flash,
    canReassign = false,
    assignableUsers = [],
}) {
    // Safety check - ensure proposal exists
    if (!proposal) {
        return null;
    }

    const [isModalOpen, setIsModalOpen] = useState(false);
    const [isApprovalSuccessModalOpen, setIsApprovalSuccessModalOpen] = useState(false);
    const [approvedPolicy, setApprovedPolicy] = useState(null);
    const [isDeleteDialogOpen, setIsDeleteDialogOpen] = useState(false);
    const [isDeleting, setIsDeleting] = useState(false);
    const [isCancelDialogOpen, setIsCancelDialogOpen] = useState(false);
    const [isReactivateDialogOpen, setIsReactivateDialogOpen] = useState(false);
    const [isProcessingAction, setIsProcessingAction] = useState(false);
    const [isCancelProposalDialogOpen, setIsCancelProposalDialogOpen] = useState(false);
    const [isReactivateProposalDialogOpen, setIsReactivateProposalDialogOpen] = useState(false);
    const [cancelProposalReason, setCancelProposalReason] = useState('');

    // Check for approval success flash data on component mount
    useEffect(() => {
        if (flash?.approval_success && flash?.policy) {
            setApprovedPolicy(flash.policy);
            setIsApprovalSuccessModalOpen(true);
        }
    }, [flash]);

    // Keep the status form in sync when proposal status changes via cancel/reactivate
    useEffect(() => {
        setData('new_status', proposal.status?.id || '');
    }, [proposal.status?.id]);

    // Determine if editing should be disabled
    const isCancelled = proposal?.status?.slug === 'insurance-cancelled';
    const isReadOnly = !canEdit || !!policy || isCancelled;

    // Check if user is CEO - check both userRole prop and auth.user.roles
    // Handle both array of strings and array of objects
    const checkCEO = () => {
        if (userRole === 'CEO') return true;
        if (auth?.user?.roles) {
            if (Array.isArray(auth.user.roles)) {
                return auth.user.roles.some(role =>
                    (typeof role === 'string' && role === 'CEO') ||
                    (typeof role === 'object' && role?.name === 'CEO')
                );
            }
        }
        return false;
    };
    const isCEO = checkCEO();

    // Check if user is AdministrativeCoordinator or CEO
    const checkCanManagePolicy = () => {
        if (userRole === 'AdministrativeCoordinator' || userRole === 'CEO') return true;
        if (auth?.user?.roles) {
            if (Array.isArray(auth.user.roles)) {
                return auth.user.roles.some(role => {
                    const roleName = typeof role === 'string' ? role : role?.name;
                    return roleName === 'AdministrativeCoordinator' || roleName === 'CEO';
                });
            }
        }
        return false;
    };
    const canManagePolicy = checkCanManagePolicy();

    // Edit the policy number (CEO / AdministrativeCoordinator only). The rule is
    // enforced again server-side in PolicyController::update, which also records
    // the change in policy_number_changes and cascades it to commissions.
    const canEditNumber = canManagePolicy;
    const [isEditNumberOpen, setIsEditNumberOpen] = useState(false);
    const [newNumber, setNewNumber] = useState(policy?.number || "");
    const [editReason, setEditReason] = useState("");
    const [savingNumber, setSavingNumber] = useState(false);
    const [editNumberError, setEditNumberError] = useState("");

    const submitNumberEdit = (e) => {
        e.preventDefault();
        const trimmed = newNumber.trim();
        if (!trimmed) {
            setEditNumberError("O número não pode estar vazio.");
            return;
        }
        if (trimmed === (policy?.number || "")) {
            setIsEditNumberOpen(false);
            return;
        }
        setSavingNumber(true);
        setEditNumberError("");
        router.patch(route("policy.update", policy.id), {
            number: trimmed,
            reason: editReason.trim() || null,
        }, {
            preserveScroll: true,
            onSuccess: () => {
                setIsEditNumberOpen(false);
                setEditReason("");
                handleToast({ message: "Número da apólice atualizado.", type: "success" });
            },
            onError: (errors) => {
                setEditNumberError(errors.number || errors.reason || "Erro ao atualizar.");
            },
            onFinish: () => setSavingNumber(false),
        });
    };

    // Edit the API values of an existing policy (CEO / AdministrativeCoordinator
    // only). Enforced again server-side in PolicyController::updateApi, which
    // snapshots the change in policy_price_history.
    const canEditApi = canManagePolicy;
    const [isEditApiOpen, setIsEditApiOpen] = useState(false);
    const [newBaseApi, setNewBaseApi] = useState("");
    const [newCompApi, setNewCompApi] = useState("");
    const [savingApi, setSavingApi] = useState(false);
    const [editApiError, setEditApiError] = useState("");

    const submitApiEdit = (e) => {
        e.preventDefault();
        const base = parseFloat(String(newBaseApi).replace(",", "."));
        const comp = newCompApi === "" ? 0 : parseFloat(String(newCompApi).replace(",", "."));
        if (isNaN(base) || base < 0) {
            setEditApiError("O API Base tem de ser um número maior ou igual a 0.");
            return;
        }
        if (isNaN(comp) || comp < 0) {
            setEditApiError("O API Complementar tem de ser um número maior ou igual a 0.");
            return;
        }
        setSavingApi(true);
        setEditApiError("");
        router.patch(route("policy.update-api", policy.id), {
            base_api: base,
            complementary_api: comp,
        }, {
            preserveScroll: true,
            onSuccess: () => {
                setIsEditApiOpen(false);
                handleToast({ message: "API da apólice atualizado.", type: "success" });
            },
            onError: (errs) => {
                setEditApiError(errs.base_api || errs.complementary_api || "Erro ao atualizar.");
            },
            onFinish: () => setSavingApi(false),
        });
    };

    const { data, setData, post, processing, errors, reset } = useForm({
        new_status: proposal.status?.id || '',
        base_api: proposal.review_base_api ?? "",
        complementary_api: proposal.review_complementary_api ?? "",
        number: proposal.review_number ?? "",
        notes: proposal.review_notes ?? "",
    });

    const submit = (e) => {
        e.preventDefault();
        if (isReadOnly) {
            return;
        }

        // Check if this is an approval
        const isApproving = statusIsApproved();

        post(route("proposal.review-insurance-specific-post", { id: proposal.id }), {
            onSuccess: (response) => {
                if (isApproving) {
                    // If approving, show the success modal instead of redirecting immediately
                    // The response might contain the created policy data
                    const policyData = response?.props?.policy || null;
                    setApprovedPolicy(policyData);
                    setIsApprovalSuccessModalOpen(true);
                } else {
                    handleToast({
                        message: 'Estado da proposta atualizado',
                        type: 'success',
                    });
                    reset('notes');
                }
            },
            onError: () => {
                handleToast({
                    message: 'Não foi possível atualizar a proposta',
                    description: 'Preencha os campos obrigatórios em falta.',
                    type: 'error',
                });
            },
        });
    };

    const statusIsApproved = () => {
        const approvedStatus = sortedStatuses.find(
            (status) => status?.slug === "insurance-approved"
        );

        return approvedStatus && approvedStatus.id?.toString() === data.new_status;
    };

    // Sort statuses in the desired order
    const sortedStatuses = statuses ? [...statuses].filter(s => s != null && s?.slug !== 'insurance-cancelled').sort((a, b) => {
        // Safety check - if a or b is undefined/null, skip sorting
        if (!a || !b) return 0;
        
        const order = [
            'insurance-approved',
            'insurance-pending-validation',
            'insurance-pending-acceptance',
            'insurance-pending-payment',
            'insurance-pending-generic',
            'insurance-pending-elements',
            'insurance-pending-medica',
            'insurance-refused'
        ];

        const slugA = a?.slug || '';
        const slugB = b?.slug || '';
        const indexA = order.indexOf(slugA);
        const indexB = order.indexOf(slugB);

        // If both slugs are in the order array, sort by their position
        if (indexA !== -1 && indexB !== -1) {
            return indexA - indexB;
        }

        // If only one is in the order array, prioritize it
        if (indexA !== -1) return -1;
        if (indexB !== -1) return 1;

        // If neither is in the order array, sort alphabetically
        return (a?.name || '').localeCompare(b?.name || '');
    }) : [];

    const onStatusChanged = (value) => {
        setData("new_status", value);
    };

    const handleDelete = () => {
        setIsDeleting(true);
        router.delete(route('proposal.delete-insurance', { id: proposal.id }), {
            preserveScroll: true,
            onSuccess: (page) => {
                // Um id que já não existe responde com redirect para a lista e a
                // razão no flash. Sem isto, o Inertia trata o redirect como
                // sucesso e anunciávamos «eliminada» uma proposta que nunca foi
                // apagada.
                const failure = page?.props?.flash?.error;
                if (failure) {
                    handleToast({ message: failure, type: 'error' });
                    setIsDeleting(false);
                    return;
                }

                handleToast({
                    message: 'Proposta eliminada com sucesso',
                    type: 'success',
                });
                router.visit(route('proposal.review'));
            },
            onError: (errors) => {
                handleToast({
                    message: errors.message || 'Erro ao eliminar proposta',
                    type: 'error',
                });
                setIsDeleting(false);
            },
            onFinish: () => {
                setIsDeleteDialogOpen(false);
            },
        });
    };

    const handleCancelPolicy = () => {
        if (!policy) return;
        
        setIsProcessingAction(true);
        router.post(route('policy.cancel', { id: policy.id }), {}, {
            preserveScroll: true,
            onSuccess: () => {
                handleToast({
                    message: 'Apólice cancelada com sucesso',
                    type: 'success',
                });
                router.reload({ only: ['policy', 'flash'] });
            },
            onError: (errors) => {
                handleToast({
                    message: errors.error || errors.message || 'Erro ao cancelar apólice',
                    type: 'error',
                });
            },
            onFinish: () => {
                setIsProcessingAction(false);
                setIsCancelDialogOpen(false);
            },
        });
    };

    const handleReactivatePolicy = () => {
        if (!policy) return;

        setIsProcessingAction(true);
        router.post(route('policy.reactivate', { id: policy.id }), {}, {
            preserveScroll: true,
            onSuccess: () => {
                handleToast({
                    message: 'Apólice reativada com sucesso',
                    type: 'success',
                });
                router.reload({ only: ['policy', 'flash'] });
            },
            onError: (errors) => {
                handleToast({
                    message: errors.error || errors.message || 'Erro ao reativar apólice',
                    type: 'error',
                });
            },
            onFinish: () => {
                setIsProcessingAction(false);
                setIsReactivateDialogOpen(false);
            },
        });
    };

    const handleCancelProposal = () => {
        setIsProcessingAction(true);
        router.post(route('proposal.cancel', { id: proposal.id }), { notes: cancelProposalReason }, {
            preserveScroll: true,
            onSuccess: () => {
                handleToast({
                    message: 'Proposta cancelada com sucesso',
                    type: 'success',
                });
                setCancelProposalReason('');
                router.reload({ only: ['proposal', 'flash'] });
            },
            onError: (errors) => {
                handleToast({
                    message: errors.error || errors.message || 'Erro ao cancelar proposta',
                    type: 'error',
                });
            },
            onFinish: () => {
                setIsProcessingAction(false);
                setIsCancelProposalDialogOpen(false);
            },
        });
    };

    const handleReactivateProposal = () => {
        setIsProcessingAction(true);
        router.post(route('proposal.reactivate', { id: proposal.id }), {}, {
            preserveScroll: true,
            onSuccess: () => {
                handleToast({
                    message: 'Proposta reativada com sucesso',
                    type: 'success',
                });
                router.reload({ only: ['proposal', 'flash'] });
            },
            onError: (errors) => {
                handleToast({
                    message: errors.error || errors.message || 'Erro ao reativar proposta',
                    type: 'error',
                });
            },
            onFinish: () => {
                setIsProcessingAction(false);
                setIsReactivateProposalDialogOpen(false);
            },
        });
    };


    return (
        <AuthenticatedLayout
            user={auth.user}
        >
            <Head title="Rever Proposta" />

            <DeleteConfirmationDialog
                isOpen={isDeleteDialogOpen}
                onClose={() => setIsDeleteDialogOpen(false)}
                onConfirm={handleDelete}
                title={policy ? "Eliminar Proposta e Apólice" : "Eliminar Proposta de Seguro"}
                itemName={proposal.number || `Proposta #${proposal.id}`}
                itemType={policy ? "proposta e apólice" : "proposta de seguro"}
                description={policy
                    ? `Esta ação irá eliminar permanentemente a proposta "${proposal.number || `#${proposal.id}`}" e a apólice associada "${policy.number}" com todos os dados relacionados (documentos, histórico, pagamentos, comissões, etc.). Esta ação não pode ser desfeita.`
                    : `Esta ação irá eliminar permanentemente a proposta "${proposal.number || `#${proposal.id}`}" e todos os dados associados (documentos, histórico de estados, etc.). Esta ação não pode ser desfeita.`
                }
                loading={isDeleting}
            />

            <DeleteConfirmationDialog
                isOpen={isCancelDialogOpen}
                onClose={() => setIsCancelDialogOpen(false)}
                onConfirm={handleCancelPolicy}
                title="Cancelar Apólice"
                itemName={policy?.number || `Apólice #${policy?.id}`}
                itemType="apólice"
                description={`Tem a certeza que deseja cancelar a apólice "${policy?.number || `#${policy?.id}`}"? Esta ação irá definir a data de cancelamento para hoje. A apólice não será incluída em futuras comissões.`}
                loading={isProcessingAction}
                confirmText="Cancelar Apólice"
                cancelText="Voltar"
            />

            <DeleteConfirmationDialog
                isOpen={isReactivateDialogOpen}
                onClose={() => setIsReactivateDialogOpen(false)}
                onConfirm={handleReactivatePolicy}
                title="Reativar Apólice"
                itemName={policy?.number || `Apólice #${policy?.id}`}
                itemType="apólice"
                description={`Tem a certeza que deseja reativar a apólice "${policy?.number || `#${policy?.id}`}"? A data de cancelamento será removida. ${policy?.is_reactivated ? 'Nota: Esta apólice foi reativada anteriormente e não gerará novas comissões.' : ''}`}
                loading={isProcessingAction}
                confirmText="Reativar Apólice"
                cancelText="Voltar"
            />

            {/* Cancel Proposal Dialog */}
            <Dialog open={isCancelProposalDialogOpen} onOpenChange={(open) => { if (!open && !isProcessingAction) { setIsCancelProposalDialogOpen(false); setCancelProposalReason(''); } }}>
                <DialogContent className="sm:max-w-[500px]">
                    <DialogHeader>
                        <DialogTitle className="text-xl font-semibold text-primary">
                            Cancelar Proposta
                        </DialogTitle>
                    </DialogHeader>
                    <div className="py-4 space-y-4">
                        <DialogDescription className="text-base text-gray-700">
                            Tem a certeza que deseja cancelar a proposta <strong>{proposal.number || `#${proposal.id}`}</strong>? A proposta ficará como "Cancelada" e poderá ser reativada posteriormente se necessário.
                        </DialogDescription>
                        <div>
                            <label className="block text-sm font-medium text-gray-700 mb-1">
                                Motivo (opcional)
                            </label>
                            <textarea
                                value={cancelProposalReason}
                                onChange={(e) => setCancelProposalReason(e.target.value)}
                                placeholder="Indique o motivo do cancelamento..."
                                rows={3}
                                maxLength={1000}
                                className="w-full rounded-lg border border-gray-300 p-3 text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-red-400 resize-none"
                                disabled={isProcessingAction}
                            />
                        </div>
                    </div>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => { setIsCancelProposalDialogOpen(false); setCancelProposalReason(''); }}
                            disabled={isProcessingAction}
                        >
                            Voltar
                        </Button>
                        <Button
                            type="button"
                            className="bg-primary hover:bg-primary-hover text-white"
                            onClick={handleCancelProposal}
                            disabled={isProcessingAction}
                        >
                            {isProcessingAction ? (
                                <><FaSpinner size={16} className="mr-2 animate-spin" />A processar...</>
                            ) : 'Cancelar Proposta'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Reactivate Proposal Dialog */}
            <Dialog open={isReactivateProposalDialogOpen} onOpenChange={(open) => { if (!open && !isProcessingAction) setIsReactivateProposalDialogOpen(false); }}>
                <DialogContent className="sm:max-w-[500px]">
                    <DialogHeader>
                        <DialogTitle className="text-xl font-semibold text-green-700">
                            Reativar Proposta
                        </DialogTitle>
                    </DialogHeader>
                    <div className="py-4">
                        <DialogDescription className="text-base text-gray-700">
                            Tem a certeza que deseja reativar a proposta <strong>{proposal.number || `#${proposal.id}`}</strong>? O estado será reposto para o valor anterior ao cancelamento.
                        </DialogDescription>
                    </div>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setIsReactivateProposalDialogOpen(false)}
                            disabled={isProcessingAction}
                        >
                            Voltar
                        </Button>
                        <Button
                            type="button"
                            className="bg-green-600 hover:bg-green-700 text-white"
                            onClick={handleReactivateProposal}
                            disabled={isProcessingAction}
                        >
                            {isProcessingAction ? (
                                <><FaSpinner size={16} className="mr-2 animate-spin" />A processar...</>
                            ) : 'Reativar Proposta'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Edit policy number modal */}
            {isEditNumberOpen && policy && (
                <div
                    className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 px-4"
                    onClick={() => !savingNumber && setIsEditNumberOpen(false)}
                >
                    <div
                        className="w-full max-w-md bg-white rounded-2xl shadow-xl p-6"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <h3 className="text-lg font-semibold text-accent-ink mb-1">Editar número da apólice</h3>
                        <p className="text-xs text-gray-500 mb-4">
                            A alteração também atualiza as comissões existentes ligadas a este número e fica registada no histórico.
                        </p>
                        <form onSubmit={submitNumberEdit} className="space-y-3">
                            <div>
                                <label className="block text-xs font-medium text-gray-700 mb-1">Número actual</label>
                                <div className="text-sm text-gray-800">{policy.number || "—"}</div>
                            </div>
                            <div>
                                <label className="block text-xs font-medium text-gray-700 mb-1" htmlFor="policy-new-number">Novo número</label>
                                <input
                                    id="policy-new-number"
                                    type="text"
                                    value={newNumber}
                                    onChange={(e) => setNewNumber(e.target.value)}
                                    autoFocus
                                    className="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:ring-accent focus:border-accent"
                                />
                            </div>
                            <div>
                                <label className="block text-xs font-medium text-gray-700 mb-1" htmlFor="policy-edit-reason">Motivo (opcional)</label>
                                <input
                                    id="policy-edit-reason"
                                    type="text"
                                    value={editReason}
                                    onChange={(e) => setEditReason(e.target.value)}
                                    placeholder="Ex.: correção de erro na importação, renumeração da seguradora"
                                    className="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:ring-accent focus:border-accent"
                                />
                            </div>
                            {editNumberError && (
                                <div className="text-sm text-red-600">{editNumberError}</div>
                            )}
                            <div className="flex justify-end gap-2 pt-2">
                                <button
                                    type="button"
                                    onClick={() => setIsEditNumberOpen(false)}
                                    disabled={savingNumber}
                                    className="px-4 py-2 text-sm border border-gray-300 rounded-lg hover:bg-gray-50"
                                >
                                    Cancelar
                                </button>
                                <button
                                    type="submit"
                                    disabled={savingNumber}
                                    className="px-4 py-2 text-sm bg-accent text-accent-foreground rounded-lg hover:bg-accent/90 disabled:opacity-60"
                                >
                                    {savingNumber ? "A guardar..." : "Guardar"}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}

            {/* Edit policy API modal (CEO / AdministrativeCoordinator) */}
            {isEditApiOpen && policy && (
                <div
                    className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 px-4"
                    onClick={() => !savingApi && setIsEditApiOpen(false)}
                >
                    <div
                        className="w-full max-w-md bg-white rounded-2xl shadow-xl p-6"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <h3 className="text-lg font-semibold text-accent-ink mb-1">Editar API da apólice</h3>
                        <p className="text-xs text-gray-500 mb-4">
                            A alteração fica registada no histórico de preços da apólice.
                        </p>
                        <form onSubmit={submitApiEdit} className="space-y-3">
                            <div>
                                <label className="block text-xs font-medium text-gray-700 mb-1" htmlFor="policy-new-base-api">API Base (€)</label>
                                <input
                                    id="policy-new-base-api"
                                    type="text"
                                    inputMode="decimal"
                                    value={newBaseApi}
                                    onChange={(e) => setNewBaseApi(e.target.value)}
                                    autoFocus
                                    className="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:ring-accent focus:border-accent"
                                />
                            </div>
                            <div>
                                <label className="block text-xs font-medium text-gray-700 mb-1" htmlFor="policy-new-comp-api">API Complementar (€)</label>
                                <input
                                    id="policy-new-comp-api"
                                    type="text"
                                    inputMode="decimal"
                                    value={newCompApi}
                                    onChange={(e) => setNewCompApi(e.target.value)}
                                    placeholder="0"
                                    className="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm focus:ring-accent focus:border-accent"
                                />
                            </div>
                            {editApiError && (
                                <div className="text-sm text-red-600">{editApiError}</div>
                            )}
                            <div className="flex justify-end gap-2 pt-2">
                                <button
                                    type="button"
                                    onClick={() => setIsEditApiOpen(false)}
                                    disabled={savingApi}
                                    className="px-4 py-2 text-sm border border-gray-300 rounded-lg hover:bg-gray-50"
                                >
                                    Cancelar
                                </button>
                                <button
                                    type="submit"
                                    disabled={savingApi}
                                    className="px-4 py-2 text-sm bg-accent text-accent-foreground rounded-lg hover:bg-accent/90 disabled:opacity-60"
                                >
                                    {savingApi ? "A guardar..." : "Guardar"}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}

            <div className="pt-6 sm:pt-8 md:pt-12 px-4 sm:px-6 md:px-12 lg:px-20 xl:px-40">
                {/* Mock Mode Banner */}
                {isMock && (
                    <div className="mb-6 bg-orange-100 border-2 border-orange-400 rounded-lg p-4">
                        <div className="flex items-center gap-2 mb-2">
                            <span className="text-2xl">⚠️</span>
                            <h3 className="text-lg font-black text-orange-800 uppercase">
                                Modo de Treino - Dados não são reais
                            </h3>
                        </div>
                        <p className="text-sm text-orange-700">
                            Esta proposta foi criada no modo de treino. Todas as ações são simuladas e não afetam dados reais do sistema.
                        </p>
                    </div>
                )}
                {/* Page Header */}
                <div className="flex justify-between items-center mb-6">
                    <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                        Rever Proposta
                    </h2>
                    {!isMock && (
                        <div className="flex items-center gap-2">
                            {canEdit && !policy && (
                                !isCancelled ? (
                                    <button
                                        type="button"
                                        onClick={() => setIsCancelProposalDialogOpen(true)}
                                        className="flex items-center gap-2 px-4 py-2 bg-primary hover:bg-primary-hover text-white font-semibold rounded-full transition-colors"
                                        disabled={isProcessingAction}
                                    >
                                        Cancelar Proposta
                                    </button>
                                ) : (
                                    <button
                                        type="button"
                                        onClick={() => setIsReactivateProposalDialogOpen(true)}
                                        className="flex items-center gap-2 px-4 py-2 bg-green-500 hover:bg-green-600 text-white font-semibold rounded-full transition-colors"
                                        disabled={isProcessingAction}
                                    >
                                        Reativar Proposta
                                    </button>
                                )
                            )}
                            {isCEO && (
                                <button
                                    type="button"
                                    onClick={() => setIsDeleteDialogOpen(true)}
                                    className="flex items-center gap-2 px-4 py-2 bg-red-600 hover:bg-red-700 text-white font-semibold rounded-full transition-colors"
                                >
                                    <Trash2 size={18} />
                                    {policy ? "Eliminar Proposta e Apólice" : "Eliminar Proposta"}
                                </button>
                            )}
                        </div>
                    )}
                </div>
                <div className="flex flex-col lg:flex-row min-h-screen gap-4 lg:gap-8">
                    <StatusHistoryModal
                        statusHistory={statusHistory}
                        isOpen={isModalOpen}
                        onClose={() => setIsModalOpen(false)}
                    />

                    <ApprovalSuccessModal
                        isOpen={isApprovalSuccessModalOpen}
                        onClose={() => {
                            setIsApprovalSuccessModalOpen(false);
                            // Redirect to proposals after closing modal
                            router.visit(route('proposal.review'));
                        }}
                        proposal={proposal}
                        policy={approvedPolicy}
                    />

                    {/* Coluna Esquerda */}
                    <div className="w-full lg:w-1/2 lg:pr-8 rounded-lg space-y-4">
                        <DetailsProposal proposal={proposal} isCoordinator={isCoordinator} />

                        {/* CC Documents Section - Hide for Coordinator */}
                        {!isCoordinator && (
                            <div className="bg-white p-4 sm:p-6 lg:p-8 rounded-3xl">
                                <h2 className="text-xl font-bold text-primary mb-6 uppercase">
                                    Cartões de Cidadão
                                </h2>

                                {/* Show upload interface when user can edit - it will display existing files with view/download buttons */}
                                {canEditCC ? (
                                    titularsForCC.length > 0 ? (
                                        <div className="space-y-4">
                                            {titularsForCC.map((titular, index) => (
                                                <CCUploader
                                                    key={`${titular?.type}_${titular?.id}`}
                                                    titularName={titular?.name || 'N/A'}
                                                    titularType={titular?.type}
                                                    titularIndex={index}
                                                    proposalId={proposal.id}
                                                    titularId={titular.id}
                                                    documentType={titular.identity_document_type}
                                                    existingFront={titular.front || null}
                                                    existingBack={titular.back || null}
                                                    canDelete={canEditCC && !policy}
                                                    onUploadSuccess={() => {
                                                        router.reload({ only: ['ccDocuments', 'titularsForCC'] });
                                                    }}
                                                    onRemove={() => {
                                                        router.reload({ only: ['ccDocuments', 'titularsForCC'] });
                                                    }}
                                                />
                                            ))}
                                        </div>
                                    ) : (
                                        <p className="text-gray-500">A carregar dados...</p>
                                    )
                                ) : ccDocuments && ccDocuments.length > 0 ? (
                                    // Show display only if user can't edit
                                    <div className="space-y-4">
                                        {ccDocuments.map((ccDocGroup, index) => (
                                            <CCDocumentDisplay
                                                key={index}
                                                documents={ccDocGroup.documents}
                                                titularName={ccDocGroup.titular_name}
                                                titularType={ccDocGroup.titular_type}
                                                canDelete={false}
                                                proposalId={proposal.id}
                                            />
                                        ))}
                                    </div>
                                ) : (
                                    <p className="text-gray-500">Nenhum cartão de cidadão carregado para esta proposta.</p>
                                )}
                            </div>
                        )}

                        {/* LF-249 — "Documento Importante" anexado na emissão. Só
                            aparece quando existe (secção opcional na emissão), e
                            fica escondido do Coordenador como os cartões de cidadão. */}
                        {!isCoordinator && importantDocuments.length > 0 && (
                            <div className="bg-white p-4 sm:p-6 lg:p-8 rounded-3xl">
                                <h2 className="text-xl font-bold text-primary mb-6 uppercase">
                                    Documento Importante
                                </h2>
                                <div className="space-y-3">
                                    {importantDocuments.map((doc) => (
                                        <div
                                            key={doc.id}
                                            className="flex items-center gap-3 rounded-xl border border-gray-100 px-4 py-3"
                                        >
                                            <span className="flex-1 min-w-0 truncate text-sm text-gray-700" title={doc.name}>
                                                {doc.name}
                                            </span>
                                            <a
                                                href={route('documents.view', doc.id)}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="inline-flex items-center gap-1.5 rounded-full border border-gray-200 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-50 shrink-0"
                                            >
                                                Visualizar
                                            </a>
                                            <a
                                                href={route('documents.download', doc.id)}
                                                className="inline-flex items-center gap-1.5 rounded-full bg-primary px-3 py-1.5 text-xs font-semibold text-white hover:bg-primary-hover shrink-0"
                                            >
                                                Descarregar
                                            </a>
                                        </div>
                                    ))}
                                </div>
                            </div>
                        )}

                        {/* Assignment Section - Only show for users with reassign
                            permission. !isCoordinator is belt and braces: the
                            server no longer sends canReassign for a coordinator
                            (LF-1374, read-only), and the card must not come back
                            if some other role ever inherits that flag. */}
                        {canReassign && !isCoordinator && assignableUsers && assignableUsers.length > 0 && !isMock && !isCancelled && (
                            <AssignmentCard
                                itemId={proposal?.id}
                                currentAssignedId={proposal?.assigned_id || null}
                                assignableUsers={assignableUsers}
                                routeName="proposals.update-assignment"
                                title={proposal?.assigned_id ? "Reatribuir Proposta" : "Atribuir Responsável"}
                                itemType="proposta"
                            />
                        )}
                    </div>

                    <div className="w-full lg:w-1/2 p-4 sm:p-6 lg:p-8 rounded-3xl bg-white flex flex-col">
                        {/* Policy Information Section - Show on right side when policy exists */}
                        {policy && (
                            <div className="mb-6">
                                <h2 className="text-xl font-bold text-primary mb-6 uppercase">
                                    Informações da Apólice
                                </h2>
                                <div className="space-y-4">
                                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                        <div>
                                            <label className="uppercase text-sm font-semibold mb-2 block">
                                                Número da Apólice
                                            </label>
                                            <input
                                                type="text"
                                                value={policy.number || "N/A"}
                                                disabled
                                                className="mt-2 w-full rounded-lg bg-primary-light text-accent-ink p-3 border-none font-semibold"
                                            />
                                            {canEditNumber && (
                                                <button
                                                    type="button"
                                                    onClick={() => { setNewNumber(policy.number || ""); setEditNumberError(""); setIsEditNumberOpen(true); }}
                                                    title="Editar número da apólice"
                                                    className="mt-2 inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-medium text-accent-ink border border-accent/40 bg-accent/5 rounded-md hover:bg-accent/10 hover:border-accent transition-colors"
                                                >
                                                    <Pencil size={14} />
                                                    Editar número
                                                </button>
                                            )}
                                        </div>
                                        <div>
                                            <label className="uppercase text-sm font-semibold mb-2 block">
                                                Estado da Apólice
                                            </label>
                                            <input
                                                type="text"
                                                value={policy.policy_status?.name || "N/A"}
                                                disabled
                                                className="mt-2 w-full rounded-lg bg-primary-light text-accent-ink p-3 border-none font-semibold"
                                            />
                                        </div>
                                    </div>
                                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                        <div>
                                            <label className="uppercase text-sm font-semibold mb-2 block">
                                                Data de Início
                                            </label>
                                            <input
                                                type="text"
                                                value={
                                                    policy.start_date
                                                        ? new Date(policy.start_date).toLocaleDateString("pt-PT")
                                                        : "N/A"
                                                }
                                                disabled
                                                className="mt-2 w-full rounded-lg bg-primary-light text-accent-ink p-3 border-none font-semibold"
                                            />
                                        </div>
                                        {policy.cancel_date && (
                                            <div>
                                                <label className="uppercase text-sm font-semibold mb-2 block">
                                                    Data de Cancelamento
                                                </label>
                                                <input
                                                    type="text"
                                                    value={new Date(policy.cancel_date).toLocaleDateString("pt-PT")}
                                                    disabled
                                                    className="mt-2 w-full rounded-lg bg-primary-light text-accent-ink p-3 border-none font-semibold"
                                                />
                                            </div>
                                        )}
                                    </div>
                                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                        <div>
                                            <label className="uppercase text-sm font-semibold mb-2 block">
                                                API Base
                                            </label>
                                            <input
                                                type="text"
                                                value={`€ ${parseFloat(policy.base_api || 0).toFixed(2)}`}
                                                disabled
                                                className="mt-2 w-full rounded-lg bg-primary-light text-accent-ink p-3 border-none font-semibold"
                                            />
                                        </div>
                                        <div>
                                            <label className="uppercase text-sm font-semibold mb-2 block">
                                                API Complementar
                                            </label>
                                            <input
                                                type="text"
                                                value={`€ ${parseFloat(policy.complementary_api || 0).toFixed(2)}`}
                                                disabled
                                                className="mt-2 w-full rounded-lg bg-primary-light text-accent-ink p-3 border-none font-semibold"
                                            />
                                        </div>
                                    </div>
                                    {canEditApi && (
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setNewBaseApi(String(policy.base_api ?? ""));
                                                setNewCompApi(String(policy.complementary_api ?? ""));
                                                setEditApiError("");
                                                setIsEditApiOpen(true);
                                            }}
                                            title="Editar valores de API da apólice"
                                            className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-medium text-accent-ink border border-accent/40 bg-accent/5 rounded-md hover:bg-accent/10 hover:border-accent transition-colors"
                                        >
                                            <Pencil size={14} />
                                            Editar API
                                        </button>
                                    )}
                                    <PolicyPriceHistory priceHistory={policy.price_history} />
                                    <PolicyNumberHistory numberHistory={numberHistory} />
                                </div>
                            </div>
                        )}

                        {/* Cancel/Reactivate Policy Buttons - AdministrativeCoordinator and CEO only */}
                        {policy && canManagePolicy && (
                            <div className="mt-6 p-4 bg-gray-50 rounded-lg">
                                <div className="flex flex-col sm:flex-row gap-3 justify-end">
                                    {!policy.cancel_date ? (
                                        <button
                                            type="button"
                                            onClick={() => setIsCancelDialogOpen(true)}
                                            className="px-6 py-2 bg-red-500 text-white font-bold rounded-full hover:bg-red-600 transition disabled:opacity-50 disabled:cursor-not-allowed"
                                            disabled={isProcessingAction}
                                        >
                                            Cancelar Apólice
                                        </button>
                                    ) : (
                                        <button
                                            type="button"
                                            onClick={() => setIsReactivateDialogOpen(true)}
                                            className="px-6 py-2 bg-green-500 text-white font-bold rounded-full hover:bg-green-600 transition disabled:opacity-50 disabled:cursor-not-allowed"
                                            disabled={isProcessingAction}
                                        >
                                            Reativar Apólice
                                        </button>
                                    )}
                                </div>
                            </div>
                        )}

                        <form onSubmit={submit}>
                            <div className="flex flex-col">
                                <button
                                    type="button"
                                    className="cursor-pointer text-accent-ink font-semibold text-xs underline text-end"
                                    onClick={() => setIsModalOpen(true)}
                                >
                                    Ver atualizações de estado
                                </button>

                                {/* Hide form fields when policy exists, only show notes */}
                                {!policy ? (
                                    <>
                                        <div className="space-y-6">
                                            <SingleSelectionInput
                                                title="Atribuir estado"
                                                value={data.new_status}
                                                options={sortedStatuses}
                                                onChange={onStatusChanged}
                                                eloquent
                                                disabled={isReadOnly}
                                                errorMessage={
                                                    errors.new_status &&
                                                        "Insira um estado"
                                                }
                                            />

                                            <TextAreaInput
                                                title="Notas"
                                                optional
                                                placeholder={
                                                    statusHistory[0]?.description ??
                                                    "SE TENS ALGO A ACRESCENTAR, FÁ-LO AQUI..."
                                                }
                                                className="mt-2 rounded-lg bg-gray-100 "
                                                onChange={(e) =>
                                                    setData("notes", e.target.value)
                                                }
                                                disabled={isReadOnly}
                                                errorMessage={
                                                    errors.notes &&
                                                        "Insira uma descrição para o estado"
                                                }
                                            />
                                        </div>

                                        <span className="mt-10 underline font-bold text-primary mb-5 uppercase">
                                            Preencher em caso de aprovação
                                        </span>

                                        <div className="space-y-6">
                                            <MonetaryInput
                                                title="Atribuir API Base"
                                                className="mt-2 rounded-lg"
                                                onChange={(e) =>
                                                    setData("base_api", e.target.value)
                                                }
                                                errorMessage={
                                                    errors.base_api &&
                                                        "Insira o API base"
                                                }
                                                disabled={isReadOnly || !statusIsApproved()}
                                                optional={!statusIsApproved()}
                                                value={data.base_api}
                                            />

                                            <MonetaryInput
                                                title="Atribuir API Complementar"
                                                className="mt-2 rounded-lg"
                                                onChange={(e) =>
                                                    setData(
                                                        "complementary_api",
                                                        e.target.value
                                                    )
                                                }
                                                errorMessage={
                                                    errors.complementary_api &&
                                                        "Insira o API complementar"
                                                }
                                                value={data.complementary_api}
                                                optional={!statusIsApproved()}
                                                disabled={isReadOnly || !statusIsApproved()}
                                            />

                                            <div className="w-full">
                                                <TitleWithErrorInput
                                                    title="Atribuir Número de Apólice"
                                                    optional={!statusIsApproved()}
                                                    disabled={!statusIsApproved()}
                                                    errorMessage={
                                                        errors.number &&
                                                        "Insira o número da apólice"
                                                    }
                                                />
                                                <div className="flex space-x-2 w-full">
                                                    <input
                                                        value={
                                                            proposal.proposal_details?.insurance_type?.acronym ||
                                                            proposal.proposal_details?.insurance_type?.rv_code ||
                                                            ''
                                                        }
                                                        disabled={isReadOnly || !statusIsApproved()}
                                                        className={`mt-2 rounded-lg bg-primary-light text-center w-1/4 text-sm ${
                                                            errors.number
                                                                ? "border border-red-500 focus:border-red-500 focus:ring-0"
                                                                : "border-none focus:border-none focus:ring-0"
                                                        }`}
                                                        readOnly
                                                    />
                                                    <input
                                                        type="text"
                                                        value={data.number}
                                                        className={`mt-2 rounded-lg bg-primary-light w-full ${
                                                            errors.number
                                                                ? "border border-red-500 focus:border-red-500 focus:ring-0"
                                                                : "border-none focus:border-none focus:ring-0"
                                                        }`}
                                                        onChange={(e) =>
                                                            setData(
                                                                "number",
                                                                e.target.value
                                                            )
                                                        }
                                                        disabled={isReadOnly || !statusIsApproved()}
                                                    />
                                                </div>
                                            </div>

                                            <div className="flex flex-col sm:flex-row justify-end gap-2 sm:gap-0 p-4">
                                                <Link href={route("proposal.review")}>
                                                    <button className="w-full sm:w-auto px-6 py-2 bg-accent text-accent-foreground font-bold rounded-full hover:bg-accent transition">
                                                        Voltar
                                                    </button>
                                                </Link>

                                                {!isReadOnly && (
                                                    <button
                                                        type="submit"
                                                        disabled={processing}
                                                        className="w-full sm:w-auto sm:ml-2 px-6 py-2 bg-primary text-accent-foreground font-bold rounded-full hover:bg-accent transition disabled:opacity-50 disabled:cursor-not-allowed"
                                                    >
                                                        CONFIRMAR
                                                    </button>
                                                )}
                                                {isReadOnly && (
                                                    <div className="w-full sm:w-auto sm:ml-2 px-6 py-2 bg-gray-300 text-gray-500 font-bold rounded-full cursor-not-allowed text-center">
                                                        {policy ? "Apólice já criada - Edição bloqueada" : "Apenas visualização"}
                                                    </div>
                                                )}
                                            </div>
                                        </div>
                                    </>
                                ) : (
                                    /* When policy exists, only show notes */
                                    <div className="space-y-6 mt-4">
                                        <TextAreaInput
                                            title="Notas"
                                            optional
                                            placeholder={
                                                statusHistory[0]?.description ??
                                                "SE TENS ALGO A ACRESCENTAR, FÁ-LO AQUI..."
                                            }
                                            className="mt-2 rounded-lg bg-gray-100 "
                                            onChange={(e) =>
                                                setData("notes", e.target.value)
                                            }
                                            disabled={isReadOnly}
                                            errorMessage={
                                                errors.notes &&
                                                    "Insira uma descrição para o estado"
                                            }
                                        />
                                    </div>
                                )}
                                    {false && (
                                        <>
                                            <div>
                                                <label className="uppercase text-xs font-bold text-primary">
                                                    ENVIAR DOCUMENTOS
                                                </label>
                                                <div className="uppercase bg-gray-100 p-5 rounded-2xl mt-2 text-primary">
                                                    Estás a enviar e-mail para
                                                    <br />
                                                    <b>Cliente@email.com</b> com
                                                    o e-mail
                                                    <br />
                                                    <b>
                                                        Geral@lfimovida.pt
                                                    </b>{" "}
                                                    podes alterar os dados de
                                                    envio{" "}
                                                    <b className="text-accent-ink cursor-pointer">
                                                        AQUI
                                                    </b>
                                                </div>
                                            </div>
                                            <div className="flex items-center space-x-2 text-gray-700">
                                                {/* Ícone de Upload */}
                                                <IoMdDownload
                                                    className="text-blue-500"
                                                    size={20}
                                                />

                                                {/* Texto */}
                                                <span className="text-sm font-medium">
                                                    UPLOAD DE DOCUMENTOS
                                                </span>
                                            </div>
                                            <div className="flex justify-end p-4">
                                                <button
                                                    className="px-6 py-2 bg-primary text-accent-foreground font-bold rounded-full hover:bg-accent transition"
                                                    disabled
                                                >
                                                    ENVIAR E-MAIL
                                                </button>
                                            </div>
                                        </>
                                    )}
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

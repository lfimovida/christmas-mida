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
import { useState, useEffect, useRef } from "react";
import StatusHistoryModal from "@/Components/Proposals/Review/Modal/StatusHistoryModal";
import ApprovalSuccessModal from "@/Components/Proposals/Review/Modal/ApprovalSuccessModal";
import CCDocumentDisplay from "@/Components/Proposals/CCDocumentDisplay";
import CCUploader from "@/Components/Proposals/CCUploader";
import DeleteConfirmationDialog from "@/Components/DeleteConfirmationDialog";
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle, DialogDescription } from "@/Components/ui/dialog";
import { Button } from "@/Components/ui/button";
import Modal from "@/Components/Modal";
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";
import { FaSpinner } from "react-icons/fa";
import { MdRemoveCircleOutline, MdOutlineFileUpload } from "react-icons/md";
import { handleToast } from "@/Components/toast";
import AssignmentCard from "@/Components/AssignmentCard";
import PolicyPriceHistory from "@/Components/PolicyPriceHistory";
import PolicyNumberHistory from "@/Components/PolicyNumberHistory";
import ContactConsentSection from "@/Components/ContactConsent/ContactConsentSection";
import TeamWhatsAppPanel from "@/Components/TeamWhatsApp/TeamWhatsAppPanel";
import { Tabs, TabsContent } from "@/Components/ui/tabs";
import DetailTabsBar from "@/Components/DetailTabsBar";
import { useDetailTab } from "@/lib/useDetailTab";
import { PROPOSAL_TABS, availableProposalTabs, insuranceTabFromHash, insuranceTabBadges, insuranceBadgeLabel } from "@/lib/insuranceDetailTabs";
import { rgpdPendingActions } from "@/lib/insuranceRgpd";
import { formatMoneyPt } from "@/lib/formatPt";
import InsurancePeopleRgpd from "@/Components/Proposals/Review/InsurancePeopleRgpd";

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
    ccPurgedLocked = false,
    insuranceRgpd = null,
    isCoordinator = false,
    isMock = false,
    flash,
    canReassign = false,
    assignableUsers = [],
    contactConsent = null,
    teamWhatsApp = null,
    policyUrl = null,
}) {
    // Safety check - ensure proposal exists
    if (!proposal) {
        return null;
    }

    const [isModalOpen, setIsModalOpen] = useState(false);

    // LF-100389 fase 2 — separadores (lib/insuranceDetailTabs). Um separador sem
    // conteúdo para este perfil não aparece.
    const detailTabs = availableProposalTabs({
        rgpd: !isMock && !!insuranceRgpd,
        documents: !isCoordinator,
        communications: !!(contactConsent || teamWhatsApp),
    });
    // The starting tab (#comunicacoes, #autorizacao-contacto, #rgpd, ?tab=) and
    // the URL: lib/useDetailTab, shared with credit and real estate (D3).
    const { activeTab, chooseTab } = useDetailTab(detailTabs, { fromHash: insuranceTabFromHash });
    const badges = insuranceTabBadges(teamWhatsApp, insuranceRgpd);
    // U9: what the RGPD block needs from the team, said on Resumo too.
    const rgpdPending = detailTabs.includes("pessoas") ? rgpdPendingActions(insuranceRgpd) : { total: 0, unsent: 0, erasure: null };
    const openRgpdTab = () => {
        chooseTab("pessoas");
        if (typeof window !== "undefined") window.requestAnimationFrame?.(() => document.getElementById("insurance-proposal-tabs")?.scrollIntoView({ behavior: "smooth", block: "start" }));
    };
    // LF-101110: «Carregar Cartão de Cidadão» opened for a person whose document is not a CC
    // (keyed `${type}_${id}`), and where keyboard focus goes after opening or cancelling it.
    const [addingCc, setAddingCc] = useState({});
    const [ccFocus, setCcFocus] = useState(null);
    const addCcRefs = useRef({});
    useEffect(() => {
        if (!ccFocus) return;
        const region = addCcRefs.current[ccFocus.key];
        const target = ccFocus.to === "upload"
            ? region?.querySelector('[tabindex="0"]')
            : region?.querySelector("[data-add-cc-button]");
        target?.focus();
        setCcFocus(null);
    }, [ccFocus]);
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

        // LF-100389: the tab goes with the post, so the redirect lands on it again
        // (the form is on Resumo since D1, so normally none).
        post(route("proposal.review-insurance-specific-post", { id: proposal.id, ...(activeTab && activeTab !== "resumo" ? { tab: activeTab } : {}) }), {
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
            onError: (errors) => {
                // LF-1773 (a2 F1): a refusal-cancelled proposal says why, not «campos em falta».
                handleToast({
                    message: 'Não foi possível atualizar a proposta',
                    description: errors?.error || 'Preencha os campos obrigatórios em falta.',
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


    // U11: a viewer who cannot change the status reads the last note as text,
    // with a plain «só leitura»; nothing when there is none.
    const lastNote = statusHistory[0]?.description?.trim() || "";
    const readOnlyNotes = lastNote ? (
        <div data-testid="proposal-notes-read-only">
            <p className="text-primary uppercase font-bold">
                Notas <span className="ml-1 text-xs font-semibold normal-case text-neutral-600">só leitura</span>
            </p>
            <p className="mt-2 whitespace-pre-wrap break-words rounded-lg bg-neutral-50 px-4 py-3 text-sm text-neutral-800">{lastNote}</p>
        </div>
    ) : null;

    // U9: what the RGPD block needs from the team, on Resumo, with the way there.
    const rgpdNoticeText = [
        rgpdPending.erasure
            ? `Dados por apagar: ${rgpdPending.erasure.role} ${rgpdPending.erasure.withdrawn ? "retirou" : "recusou"} o consentimento RGPD${rgpdPending.erasure.date ? ` a ${rgpdPending.erasure.date}` : ""}.`
            : null,
        rgpdPending.unsent > 0
            ? `${rgpdPending.unsent} ${rgpdPending.unsent === 1 ? "pedido de consentimento RGPD por enviar" : "pedidos de consentimento RGPD por enviar"}.`
            : null,
    ].filter(Boolean).join(" ");
    const rgpdNotice = rgpdPending.total > 0 ? (
        <div role="status" className={`mb-4 flex flex-wrap items-center justify-between gap-3 rounded-2xl border px-4 py-3 text-sm ${rgpdPending.erasure ? "border-danger/30 bg-danger-light text-danger" : "border-warning/30 bg-warning-light text-warning"}`} data-testid="rgpd-pending-notice">
            <p className="min-w-0 font-semibold">{rgpdNoticeText}</p>
            <Button variant="secondary" size="sm" type="button" onClick={openRgpdTab}>Abrir Pessoas e RGPD</Button>
        </div>
    ) : null;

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
                        <DialogDescription className="text-base text-neutral-800">
                            Tem a certeza que deseja cancelar a proposta <strong>{proposal.number || `#${proposal.id}`}</strong>? A proposta ficará como "Cancelada" e poderá ser reativada posteriormente se necessário.
                        </DialogDescription>
                        <div>
                            <label className="block text-sm font-medium text-neutral-800 mb-1">
                                Motivo (opcional)
                            </label>
                            <textarea
                                value={cancelProposalReason}
                                onChange={(e) => setCancelProposalReason(e.target.value)}
                                placeholder="Indique o motivo do cancelamento..."
                                rows={3}
                                maxLength={1000}
                                className={cn(fieldClass({ multiline: true }), "w-full resize-none")}
                                disabled={isProcessingAction}
                            />
                        </div>
                    </div>
                    <DialogFooter>
                        <Button variant="secondary"
                            type="button"
                            onClick={() => { setIsCancelProposalDialogOpen(false); setCancelProposalReason(''); }}
                            disabled={isProcessingAction}
                        >
                            Voltar
                        </Button>
                        <Button variant="dark"
                            type="button"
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
                        <DialogDescription className="text-base text-neutral-800">
                            Tem a certeza que deseja reativar a proposta <strong>{proposal.number || `#${proposal.id}`}</strong>? O estado será reposto para o valor anterior ao cancelamento.
                        </DialogDescription>
                    </div>
                    <DialogFooter>
                        <Button variant="secondary"
                            type="button"
                            onClick={() => setIsReactivateProposalDialogOpen(false)}
                            disabled={isProcessingAction}
                        >
                            Voltar
                        </Button>
                        <Button variant="primary"
                            type="button"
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
            {/* Modal partilhado (LF-100369 B4): Esc e clique fora = Cancelar, nunca a meio do pedido */}
            <Modal
                show={Boolean(isEditNumberOpen && policy)}
                onClose={() => setIsEditNumberOpen(false)}
                closeable={!savingNumber}
                maxWidth="md"
                labelledBy="edit-policy-number-title"
                panelClassName="mb-0 p-6"
            >
                {policy && (
                    <>
                        <h3 id="edit-policy-number-title" className="text-lg font-semibold text-accent-ink mb-1">Editar número da apólice</h3>
                        <p className="text-xs text-neutral-600 mb-4">
                            A alteração também atualiza as comissões existentes ligadas a este número e fica registada no histórico.
                        </p>
                        <form onSubmit={submitNumberEdit} className="space-y-3">
                            <div>
                                <p className="block text-xs font-medium text-neutral-700 mb-1">Número actual</p>
                                <div className="text-sm text-neutral-800">{policy.number || "—"}</div>
                            </div>
                            <div>
                                <label className="block text-xs font-medium text-neutral-700 mb-1" htmlFor="policy-new-number">Novo número</label>
                                <input
                                    id="policy-new-number"
                                    type="text"
                                    value={newNumber}
                                    onChange={(e) => setNewNumber(e.target.value)}
                                    autoFocus
                                    data-autofocus
                                    className={cn(fieldClass(), "w-full")}
                                />
                            </div>
                            <div>
                                <label className="block text-xs font-medium text-neutral-700 mb-1" htmlFor="policy-edit-reason">Motivo (opcional)</label>
                                <input
                                    id="policy-edit-reason"
                                    type="text"
                                    value={editReason}
                                    onChange={(e) => setEditReason(e.target.value)}
                                    placeholder="Ex.: correção de erro na importação, renumeração da seguradora"
                                    className={cn(fieldClass(), "w-full")}
                                />
                            </div>
                            {editNumberError && (
                                <div role="alert" className="text-sm text-danger">{editNumberError}</div>
                            )}
                            <div className="flex justify-end gap-2 pt-2">
                                <Button variant="secondary"
                                    type="button"
                                    onClick={() => setIsEditNumberOpen(false)}
                                    disabled={savingNumber}
                                >
                                    Cancelar
                                </Button>
                                <Button
                                    type="submit"
                                    variant="primary"
                                    disabled={savingNumber}
                                >
                                    {savingNumber ? "A guardar..." : "Guardar"}
                                </Button>
                            </div>
                        </form>
                    </>
                )}
            </Modal>

            {/* Edit policy API modal (CEO / AdministrativeCoordinator) */}
            {/* Modal partilhado (LF-100369 B4): Esc e clique fora = Cancelar, nunca a meio do pedido */}
            <Modal
                show={Boolean(isEditApiOpen && policy)}
                onClose={() => setIsEditApiOpen(false)}
                closeable={!savingApi}
                maxWidth="md"
                labelledBy="edit-policy-api-title"
                panelClassName="mb-0 p-6"
            >
                {policy && (
                    <>
                        <h3 id="edit-policy-api-title" className="text-lg font-semibold text-accent-ink mb-1">Editar API da apólice</h3>
                        <p className="text-xs text-neutral-600 mb-4">
                            A alteração fica registada no histórico de preços da apólice.
                        </p>
                        <form onSubmit={submitApiEdit} className="space-y-3">
                            <div>
                                <label className="block text-xs font-medium text-neutral-700 mb-1" htmlFor="policy-new-base-api">API Base (€)</label>
                                <input
                                    id="policy-new-base-api"
                                    type="text"
                                    inputMode="decimal"
                                    value={newBaseApi}
                                    onChange={(e) => setNewBaseApi(e.target.value)}
                                    autoFocus
                                    data-autofocus
                                    className={cn(fieldClass(), "w-full")}
                                />
                            </div>
                            <div>
                                <label className="block text-xs font-medium text-neutral-700 mb-1" htmlFor="policy-new-comp-api">API Complementar (€)</label>
                                <input
                                    id="policy-new-comp-api"
                                    type="text"
                                    inputMode="decimal"
                                    value={newCompApi}
                                    onChange={(e) => setNewCompApi(e.target.value)}
                                    placeholder="0"
                                    className={cn(fieldClass(), "w-full")}
                                />
                            </div>
                            {editApiError && (
                                <div role="alert" className="text-sm text-danger">{editApiError}</div>
                            )}
                            <div className="flex justify-end gap-2 pt-2">
                                <Button variant="secondary"
                                    type="button"
                                    onClick={() => setIsEditApiOpen(false)}
                                    disabled={savingApi}
                                >
                                    Cancelar
                                </Button>
                                <Button
                                    type="submit"
                                    variant="primary"
                                    disabled={savingApi}
                                >
                                    {savingApi ? "A guardar..." : "Guardar"}
                                </Button>
                            </div>
                        </form>
                    </>
                )}
            </Modal>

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
                {/* Page Header — above the tabs: the number, the status and every
                    action on the whole proposal or policy (LF-100389, tabs proposal). */}
                <div className="flex flex-wrap justify-between items-center gap-3 mb-6">
                    <div className="min-w-0">
                        <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                            Rever Proposta
                        </h2>
                        {!isMock && (
                            <p className="mt-1 flex flex-wrap items-center gap-2 text-sm text-neutral-600" data-testid="proposal-header-meta">
                                <span>{proposal.number || `Nº ${proposal.id}`}</span>
                                {proposal?.status?.name && (
                                    <span className="rounded-full bg-white px-3 py-0.5 text-xs font-semibold text-neutral-800 shadow-sm">{proposal.status.name}</span>
                                )}
                                {/* U18: the issued policy's own page, to whom may open it. */}
                                {policyUrl && (
                                    <Link href={policyUrl} className="font-semibold text-accent-ink underline underline-offset-2" data-testid="proposal-to-policy">Ver apólice</Link>
                                )}
                            </p>
                        )}
                    </div>
                    {!isMock && (
                        <div className="flex flex-wrap items-center gap-2">
                            {/* Moved from the policy card (tabs proposal, 23/11). */}
                            {policy && canManagePolicy && (
                                !policy.cancel_date ? (
                                    // U10: reversible — the dark style of «Cancelar Proposta»; only delete is red.
                                    <Button variant="dark"
                                        type="button"
                                        onClick={() => setIsCancelDialogOpen(true)}
                                        disabled={isProcessingAction}
                                    >
                                        Cancelar Apólice
                                    </Button>
                                ) : (
                                    <Button variant="primary"
                                        type="button"
                                        onClick={() => setIsReactivateDialogOpen(true)}
                                        disabled={isProcessingAction}
                                    >
                                        Reativar Apólice
                                    </Button>
                                )
                            )}
                            {canEdit && !policy && !(insuranceRgpd?.erasure || insuranceRgpd?.erased_on) && (
                                !isCancelled ? (
                                    <Button variant="dark" className="flex"
                                        type="button"
                                        onClick={() => setIsCancelProposalDialogOpen(true)}
                                        disabled={isProcessingAction}
                                    >
                                        Cancelar Proposta
                                    </Button>
                                ) : (
                                    <Button variant="primary" className="flex"
                                        type="button"
                                        onClick={() => setIsReactivateProposalDialogOpen(true)}
                                        disabled={isProcessingAction}
                                    >
                                        Reativar Proposta
                                    </Button>
                                )
                            )}
                            {isCEO && (
                                <Button variant="danger" className="flex"
                                    type="button"
                                    onClick={() => setIsDeleteDialogOpen(true)}
                                >
                                    <Trash2 size={18} />
                                    {policy ? "Eliminar Proposta e Apólice" : "Eliminar Proposta"}
                                </Button>
                            )}
                        </div>
                    )}
                </div>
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

                {/* LF-100389 fase 2 (Ricardo, 23/11) — a proposta em separadores, como o
                    crédito e o imobiliário. Os painéis inativos ficam MONTADOS (forceMount)
                    e só escondidos: formulários a meio e uploads continuam. O ativo vai para
                    o URL (?tab=); #comunicacoes, #autorizacao-contacto e #rgpd abrem o seu. */}
                <Tabs value={activeTab} onValueChange={chooseTab}>
                    <DetailTabsBar id="insurance-proposal-tabs" tabs={PROPOSAL_TABS} available={detailTabs} activeTab={activeTab} badges={badges} ariaLabel="Secções da proposta" testIdPrefix="proposal-tab-" badgeLabel={insuranceBadgeLabel} />

                    {/* Resumo — a proposta e o responsável; à direita o estado e as notas e,
                        depois de emitida, a apólice. */}
                    <TabsContent value="resumo" forceMount className="mt-6 data-[state=inactive]:hidden">
                        {rgpdNotice}
                        <div className="grid grid-cols-1 lg:grid-cols-2 gap-4 lg:gap-8 items-start">
                            <div className="space-y-4">
                                <DetailsProposal proposal={proposal} isCoordinator={isCoordinator} />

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
                            {/* D1 (Ricardo, 23/11): o estado e as notas, ao lado dos detalhes; depois
                                de emitida, a apólice por baixo. */}
                            <div className="space-y-4">
                            <div className="p-4 sm:p-6 lg:p-8 rounded-2xl bg-white flex flex-col">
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
                                                        variant="radio"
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

                                                    {isReadOnly ? readOnlyNotes : (
                                                        <TextAreaInput
                                                            title="Notas"
                                                            optional
                                                            placeholder={
                                                                statusHistory[0]?.description ??
                                                                "SE TENS ALGO A ACRESCENTAR, FÁ-LO AQUI..."
                                                            }
                                                            className="mt-2 rounded-lg bg-neutral-50 "
                                                            onChange={(e) =>
                                                                setData("notes", e.target.value)
                                                            }
                                                            errorMessage={
                                                                errors.notes &&
                                                                    "Insira uma descrição para o estado"
                                                            }
                                                        />
                                                    )}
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
                                                            <Button variant="primary" className="w-full sm:w-auto">
                                                                Voltar
                                                            </Button>
                                                        </Link>

                                                        {!isReadOnly && (
                                                            <Button variant="dark" className="w-full sm:w-auto sm:ml-2"
                                                                type="submit"
                                                                disabled={processing}
                                                            >
                                                                CONFIRMAR
                                                            </Button>
                                                        )}
                                                        {isReadOnly && (
                                                            <div className="w-full sm:w-auto sm:ml-2 px-6 py-2 bg-neutral-200 text-neutral-600 font-bold rounded-full cursor-not-allowed text-center">
                                                                {policy ? "Apólice já criada - Edição bloqueada" : "Apenas visualização"}
                                                            </div>
                                                        )}
                                                    </div>
                                                </div>
                                            </>
                                        ) : (
                                            /* When policy exists, only the notes, read-only (U11: never a
                                               disabled box inviting to write). */
                                            readOnlyNotes && <div className="mt-4">{readOnlyNotes}</div>
                                        )}
                                            {false && (
                                                <>
                                                    <div>
                                                        <label className="uppercase text-xs font-bold text-primary">
                                                            ENVIAR DOCUMENTOS
                                                        </label>
                                                        <div className="uppercase bg-neutral-50 p-5 rounded-2xl mt-2 text-primary">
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
                                                    <div className="flex items-center space-x-2 text-neutral-800">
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
                                                        <Button variant="dark"
                                                            disabled
                                                        >
                                                            ENVIAR E-MAIL
                                                        </Button>
                                                    </div>
                                                </>
                                            )}
                                    </div>
                                </form>
                            </div>
                                {policy && (
                                <div className="p-4 sm:p-6 lg:p-8 rounded-2xl bg-white flex flex-col">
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
                                                            <Button variant="secondary" size="sm" className="mt-2 gap-1.5"
                                                                type="button"
                                                                onClick={() => { setNewNumber(policy.number || ""); setEditNumberError(""); setIsEditNumberOpen(true); }}
                                                                title="Editar número da apólice"
                                                            >
                                                                <Pencil size={14} />
                                                                Editar número
                                                            </Button>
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
                                                            value={formatMoneyPt(policy.base_api || 0)}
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
                                                            value={formatMoneyPt(policy.complementary_api || 0)}
                                                            disabled
                                                            className="mt-2 w-full rounded-lg bg-primary-light text-accent-ink p-3 border-none font-semibold"
                                                        />
                                                    </div>
                                                </div>
                                                {canEditApi && (
                                                    <Button variant="secondary" size="sm" className="gap-1.5"
                                                        type="button"
                                                        onClick={() => {
                                                            setNewBaseApi(String(policy.base_api ?? ""));
                                                            setNewCompApi(String(policy.complementary_api ?? ""));
                                                            setEditApiError("");
                                                            setIsEditApiOpen(true);
                                                        }}
                                                        title="Editar valores de API da apólice"
                                                    >
                                                        <Pencil size={14} />
                                                        Editar API
                                                    </Button>
                                                )}
                                                <PolicyPriceHistory priceHistory={policy.price_history} />
                                                <PolicyNumberHistory numberHistory={numberHistory} />
                                            </div>
                                        </div>
                                    )}


                                </div>
                                )}
                            </div>
                        </div>
                    </TabsContent>

                    {detailTabs.includes("pessoas") && (
                        <TabsContent value="pessoas" forceMount className="mt-6 data-[state=inactive]:hidden">
                            {/* LF-1113 fase 1b — consentimento RGPD por pessoa + correção de nome / data (nada com as flags desligadas). */}
                            {!isMock && <InsurancePeopleRgpd proposalId={proposal.id} data={insuranceRgpd} />}
                        </TabsContent>
                    )}

                    {detailTabs.includes("documentos") && (
                        <TabsContent value="documentos" forceMount className="mt-6 space-y-4 data-[state=inactive]:hidden">
                            {/* CC Documents Section - Hide for Coordinator */}
                            {!isCoordinator && (
                                <div className="bg-white p-4 sm:p-6 lg:p-8 rounded-2xl">
                                    <h2 className="text-xl font-bold text-primary mb-6 uppercase">
                                        Documentos de Identificação
                                    </h2>

                                    {/* Show upload interface when user can edit - it will display existing files with view/download buttons */}
                                    {canEditCC ? (
                                        titularsForCC.length > 0 ? (
                                            <div className="space-y-4">
                                                {titularsForCC.map((titular, index) => {
                                                    const titularKey = `${titular?.type}_${titular?.id}`;
                                                    // LF-101110: a CC uploaded next to a passport (or another non-CC document).
                                                    const ccNext = titular?.cc || null;
                                                    // LF-1773 (W2): a purged side shows as removed; on a cancelled or erased
                                                    // proposal nothing else, on an active one (a contested CC) the upload stays.
                                                    const slots = [
                                                        [titular?.front, titular?.identity_document_type === "cc" ? "Frente do CC" : "Documento"],
                                                        [titular?.back, "Verso do CC"],
                                                        [ccNext?.front, "Frente do CC"],
                                                        [ccNext?.back, "Verso do CC"],
                                                    ];
                                                    const purged = slots.filter(([doc]) => doc?.purged);
                                                    const live = (doc) => (doc?.purged ? null : doc || null);
                                                    const reloadDocuments = () => router.reload({ only: ['ccDocuments', 'titularsForCC'] });
                                                    // LF-101110: a person whose document is not a CC can be given one; the
                                                    // existing document stays, the CC (front and back) is added below it.
                                                    const offersCc = titular?.identity_document_type !== "cc";
                                                    const showsCc = offersCc && (ccNext || addingCc[titularKey]);
                                                    const ccHasFile = !!(ccNext?.front || ccNext?.back);
                                                    const currentDocument = {
                                                        passport: "O passaporte",
                                                        titulo_residencia: "O título de residência",
                                                    }[titular?.identity_document_type] || "O documento atual";
                                                    // Its real name, as the sub-heading of the existing document's part of the box.
                                                    const currentHeading = {
                                                        passport: "Passaporte",
                                                        titulo_residencia: "Título de Residência",
                                                    }[titular?.identity_document_type] || "Outro documento de identificação";
                                                    const ccRegionId = `insurance-add-cc-${titularKey}`;
                                                    // «Ler dados do CC» is offered on the «Consentimento RGPD» card: the same rule
                                                    // as the card (signed, not contested, a CC front), read from its payload.
                                                    const rgpdRow = (insuranceRgpd?.people || []).find((p) => p.type === titular?.type && Number(p.id) === Number(titular?.id));
                                                    const pointsToReading = !!(live(ccNext?.front) && rgpdRow?.can_read_cc);
                                                    const addCcSection = offersCc ? (
                                                        <div
                                                            ref={(el) => { addCcRefs.current[titularKey] = el; }}
                                                            id={ccRegionId}
                                                            className="flex flex-col gap-3 border-t border-neutral-100 pt-4"
                                                            data-testid="insurance-add-cc"
                                                        >
                                                            {showsCc ? (
                                                                <>
                                                                    <CCUploader
                                                                        key={`${titularKey}_cc`}
                                                                        embedded
                                                                        keepPageState
                                                                        heading="Cartão de Cidadão (adicionado)"
                                                                        headingNote={`${ccNext?.front && ccNext?.back ? "" : "Carregue a frente e o verso. "}${currentDocument} mantém-se guardado.`}
                                                                        titularName={titular?.name || 'N/A'}
                                                                        titularType={titular?.type}
                                                                        titularIndex={index}
                                                                        proposalId={proposal.id}
                                                                        titularId={titular.id}
                                                                        documentType="cc"
                                                                        existingFront={live(ccNext?.front)}
                                                                        existingBack={live(ccNext?.back)}
                                                                        purgedFront={ccNext?.front?.purged || null}
                                                                        purgedBack={ccNext?.back?.purged || null}
                                                                        canDelete={canEditCC && !policy}
                                                                        onUploadSuccess={reloadDocuments}
                                                                        onRemove={reloadDocuments}
                                                                    />
                                                                    {pointsToReading && (
                                                                        <p className="text-xs text-neutral-700" data-testid="insurance-cc-read-pointer">
                                                                            Pode ler o nome e a data de nascimento em «Ler dados do CC», na secção «Consentimento RGPD».
                                                                        </p>
                                                                    )}
                                                                    {!ccHasFile && (
                                                                        <Button
                                                                            type="button"
                                                                            variant="ghost"
                                                                            className="min-h-11 self-start"
                                                                            onClick={() => {
                                                                                setAddingCc((prev) => ({ ...prev, [titularKey]: false }));
                                                                                setCcFocus({ key: titularKey, to: "button" });
                                                                            }}
                                                                        >
                                                                            Cancelar
                                                                        </Button>
                                                                    )}
                                                                </>
                                                            ) : (
                                                                <div className="flex flex-col items-start gap-3">
                                                                    <p className="text-xs text-neutral-700">
                                                                        Se a pessoa entregou o Cartão de Cidadão, carregue a frente e o verso. {currentDocument} mantém-se guardado.
                                                                    </p>
                                                                    <Button
                                                                        type="button"
                                                                        variant="secondary"
                                                                        className="min-h-11"
                                                                        data-add-cc-button
                                                                        aria-expanded={false}
                                                                        aria-controls={ccRegionId}
                                                                        onClick={() => {
                                                                            setAddingCc((prev) => ({ ...prev, [titularKey]: true }));
                                                                            setCcFocus({ key: titularKey, to: "upload" });
                                                                        }}
                                                                    >
                                                                        <MdOutlineFileUpload size={16} aria-hidden="true" />
                                                                        Carregar Cartão de Cidadão
                                                                    </Button>
                                                                </div>
                                                            )}
                                                        </div>
                                                    ) : null;
                                                    return (
                                                    <div key={titularKey} className="space-y-2">
                                                    {/* Cancelled or erased: the person's block with each removed side, nothing to do. */}
                                                    {ccPurgedLocked && purged.length > 0 && (
                                                        <div className="rounded-2xl border border-neutral-200 bg-white p-4" data-testid="insurance-cc-purged">
                                                            <div className="mb-2 text-sm font-bold text-neutral-900">{titular?.name || 'N/A'}</div>
                                                            <div className="grid gap-2 sm:grid-cols-2">
                                                                {purged.map(([doc, label]) => (
                                                                    <div key={doc.id} className="flex flex-col gap-2">
                                                                        <span className="text-xs font-semibold uppercase text-neutral-800">{label}</span>
                                                                        <div className="flex items-center gap-2 rounded-lg border border-neutral-200 bg-neutral-50 px-3 py-2 text-xs text-neutral-700">
                                                                            <MdRemoveCircleOutline className="flex-shrink-0 text-neutral-500" size={16} aria-hidden="true" />
                                                                            <span>Apagado (RGPD) a {doc.purged}</span>
                                                                        </div>
                                                                    </div>
                                                                ))}
                                                            </div>
                                                        </div>
                                                    )}
                                                    {!(ccPurgedLocked && purged.length > 0) && (
                                                    <CCUploader
                                                        key={titularKey}
                                                        keepPageState
                                                        heading={offersCc ? currentHeading : null}
                                                        titularName={titular?.name || 'N/A'}
                                                        titularType={titular?.type}
                                                        titularIndex={index}
                                                        proposalId={proposal.id}
                                                        titularId={titular.id}
                                                        documentType={titular.identity_document_type}
                                                        existingFront={live(titular.front)}
                                                        existingBack={live(titular.back)}
                                                        purgedFront={titular.front?.purged || null}
                                                        purgedBack={titular.back?.purged || null}
                                                        canDelete={canEditCC && !policy}
                                                        onUploadSuccess={reloadDocuments}
                                                        onRemove={reloadDocuments}
                                                    >
                                                        {addCcSection}
                                                    </CCUploader>
                                                    )}
                                                    </div>
                                                    );
                                                })}
                                            </div>
                                        ) : (
                                            <p className="text-neutral-600">A carregar dados...</p>
                                        )
                                    ) : ccDocuments && ccDocuments.length > 0 ? (
                                        // Show display only if user can't edit
                                        <div className="space-y-4">
                                            {ccDocuments.map((ccDocGroup, index) => (
                                                <React.Fragment key={index}>
                                                {/* LF-1773 (W2): purged files are listed as removed, never as files. */}
                                                {ccDocGroup.documents.some((doc) => doc.purged) && (
                                                    <div className="rounded-lg border border-neutral-200 bg-neutral-50 px-3 py-2" data-testid="insurance-cc-purged">
                                                        <div className="text-sm font-bold text-neutral-900">{ccDocGroup.titular_name}</div>
                                                        {ccDocGroup.documents.filter((doc) => doc.purged).map((doc) => (
                                                            <div key={doc.id} className="flex items-center gap-2 text-sm text-neutral-700">
                                                                <MdRemoveCircleOutline className="flex-shrink-0 text-neutral-500" size={18} aria-hidden="true" />
                                                                <span>Apagado (RGPD) a {doc.purged}</span>
                                                            </div>
                                                        ))}
                                                    </div>
                                                )}
                                                {ccDocGroup.documents.some((doc) => !doc.purged) && (() => {
                                                    // LF-101110: a passport (or another non-CC document) and a CC added next to it
                                                    // share the person's one box, each under its own sub-heading, passport first.
                                                    const liveDocs = ccDocGroup.documents.filter((doc) => !doc.purged);
                                                    const nonCc = liveDocs.filter((doc) => doc.identity_document_type !== "cc");
                                                    const cc = liveDocs.filter((doc) => doc.identity_document_type === "cc");
                                                    const both = nonCc.length > 0 && cc.length > 0;
                                                    return (
                                                        <CCDocumentDisplay
                                                            documents={both ? nonCc : liveDocs}
                                                            addedCcDocuments={both ? cc : []}
                                                            titularName={ccDocGroup.titular_name}
                                                            titularType={ccDocGroup.titular_type}
                                                            canDelete={false}
                                                            proposalId={proposal.id}
                                                        />
                                                    );
                                                })()}
                                                </React.Fragment>
                                            ))}
                                        </div>
                                    ) : (
                                        <p className="text-neutral-600">Nenhum cartão de cidadão carregado para esta proposta.</p>
                                    )}
                                </div>
                            )}

                            {/* LF-249 — "Documento Importante" anexado na emissão. Só
                                aparece quando existe (secção opcional na emissão), e
                                fica escondido do Coordenador como os cartões de cidadão. */}
                            {!isCoordinator && importantDocuments.length > 0 && (
                                <div className="bg-white p-4 sm:p-6 lg:p-8 rounded-2xl">
                                    <h2 className="text-xl font-bold text-primary mb-6 uppercase">
                                        Documento Importante
                                    </h2>
                                    <div className="space-y-3">
                                        {importantDocuments.map((doc) => (
                                            <div
                                                key={doc.id}
                                                className="flex items-center gap-3 rounded-2xl border border-neutral-50 px-4 py-3"
                                            >
                                                {doc.purged ? (
                                                    <span className="flex flex-1 items-center gap-2 text-sm text-neutral-700">
                                                        <MdRemoveCircleOutline className="flex-shrink-0 text-neutral-500" size={18} aria-hidden="true" />
                                                        Apagado (RGPD) a {doc.purged}
                                                    </span>
                                                ) : (<>
                                                <span className="flex-1 min-w-0 truncate text-sm text-neutral-800" title={doc.name}>
                                                    {doc.name}
                                                </span>
                                                <a
                                                    href={route('documents.view', doc.id)}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="inline-flex items-center gap-1.5 rounded-full border border-neutral-100 bg-white px-3 py-1.5 text-xs font-semibold text-neutral-800 hover:bg-neutral-50 shrink-0"
                                                >
                                                    Visualizar
                                                </a>
                                                <a
                                                    href={route('documents.download', doc.id)}
                                                    className="inline-flex items-center gap-1.5 rounded-full bg-primary px-3 py-1.5 text-xs font-semibold text-white hover:bg-primary-hover shrink-0"
                                                >
                                                    Descarregar
                                                </a>
                                                </>)}
                                            </div>
                                        ))}
                                    </div>
                                </div>
                            )}
                        </TabsContent>
                    )}


                    {detailTabs.includes("comunicacoes") && (
                        <TabsContent value="comunicacoes" forceMount className="mt-6 space-y-4 data-[state=inactive]:hidden">
                            <div id="autorizacao-contacto" className="scroll-mt-20">
                            {/* LF-1773 — autorização de contacto do cliente (email / WhatsApp), debaixo das notas. */}
                            <ContactConsentSection consent={contactConsent} look="proposal" />
                            </div>

                        {/* LF-100389 fase 2 — a conversa WhatsApp da proposta (a mesma que a apólice mostra depois de emitida). */}
                        <TeamWhatsAppPanel panel={teamWhatsApp} userId={auth?.user?.id} look="proposal" className="" />
                        </TabsContent>
                    )}
                </Tabs>
            </div>
        </AuthenticatedLayout>
    );
}

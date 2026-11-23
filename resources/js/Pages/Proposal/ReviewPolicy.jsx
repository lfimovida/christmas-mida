import React, { useState } from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, Link, router } from "@inertiajs/react";
import InputReadOnly from "@/Components/Proposals/Review/InputReadOnly";
import PolicyPriceHistory from "@/Components/PolicyPriceHistory";
import PolicyNumberHistory from "@/Components/PolicyNumberHistory";
import MbReceiptsTable from "@/Components/MbReceiptsTable";
import { handleToast } from "@/Components/toast";
import { Pencil } from "lucide-react";
import Modal from "@/Components/Modal";
import TeamWhatsAppPanel from "@/Components/TeamWhatsApp/TeamWhatsAppPanel";
import ContactConsentSection from "@/Components/ContactConsent/ContactConsentSection";
import { Button } from "@/Components/ui/button";
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";
import { POLICY_STATUS_TONE, statusBadge } from "@/lib/statusStyles";
import { Tabs, TabsContent } from "@/Components/ui/tabs";
import DetailTabsBar from "@/Components/DetailTabsBar";
import { useDetailTab } from "@/lib/useDetailTab";
import { POLICY_TABS, availablePolicyTabs, insuranceTabFromHash, insuranceTabBadges, insuranceBadgeLabel } from "@/lib/insuranceDetailTabs";



const statusColors = Object.fromEntries(
    Object.keys(POLICY_STATUS_TONE).map((k) => [k, statusBadge(POLICY_STATUS_TONE, k)]),
);

function formatDate(dateStr) {
    if (!dateStr) return "—";
    const d = new Date(dateStr);
    return d.toLocaleDateString("pt-PT");
}

function formatCurrency(value) {
    if (value === null || value === undefined) return "0,00 €";
    return Number(value).toLocaleString("pt-PT", {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    }) + " €";
}

export default function ReviewPolicy({ auth, policy, userRole, numberHistory = [], clientContact = null, mbReceipts = [], teamWhatsApp = null, contactConsent = null, proposalLink = null }) {
    if (!policy) return null;

    // Only CEO and AdministrativeCoordinator can rename a policy. The rule is
    // enforced again server-side in PolicyController::update.
    const canEditNumber = ["CEO", "AdministrativeCoordinator"].includes(userRole);
    const [isEditOpen, setIsEditOpen] = useState(false);
    const [newNumber, setNewNumber] = useState(policy.number || "");
    const [reason, setReason] = useState("");
    const [saving, setSaving] = useState(false);
    const [editError, setEditError] = useState("");

    // LF-100389 fase 2 — separadores (lib/insuranceDetailTabs), como a proposta.
    const detailTabs = availablePolicyTabs({ receipts: mbReceipts.length > 0, communications: !!(contactConsent || teamWhatsApp) });
    // The starting tab and the URL: lib/useDetailTab, shared by every detail page (D3).
    const { activeTab, chooseTab } = useDetailTab(detailTabs, { fromHash: insuranceTabFromHash });
    const badges = insuranceTabBadges(teamWhatsApp);

    const submitEdit = (e) => {
        e.preventDefault();
        const trimmed = newNumber.trim();
        if (!trimmed) {
            setEditError("O número não pode estar vazio.");
            return;
        }
        if (trimmed === (policy.number || "")) {
            setIsEditOpen(false);
            return;
        }
        setSaving(true);
        setEditError("");
        router.patch(route("policy.update", policy.id), {
            number: trimmed,
            reason: reason.trim() || null,
        }, {
            preserveScroll: true,
            onSuccess: () => {
                setIsEditOpen(false);
                setReason("");
                handleToast({ message: "Número da apólice atualizado.", type: "success" });
            },
            onError: (errors) => {
                setEditError(errors.number || errors.reason || "Erro ao atualizar.");
            },
            onFinish: () => setSaving(false),
        });
    };

    const status = policy.policy_status;
    const insuranceType = policy.insurance_type;
    const agent = policy.user;
    const splitting = policy.payment_splitting;
    const meta = policy.import_metadata;
    const statusKey = status?.slug || "active";
    const statusColor = statusColors[statusKey] || "bg-neutral-50 text-neutral-900";

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title={`Apólice ${policy.number || policy.id}`} />

            <div className="max-w-4xl mx-auto py-8 px-4">
                {/* Header */}
                <div className="flex flex-wrap items-center justify-between gap-3 mb-6">
                    <div className="flex min-w-0 items-center gap-4">
                        <button
                            onClick={() => window.history.back()}
                            className="text-accent-ink hover:text-accent-ink/80 text-sm font-medium"
                        >
                            &larr; Voltar
                        </button>
                        <div className="min-w-0">
                            <h1 className="text-2xl font-bold text-accent-ink">
                                Detalhes da Apólice
                            </h1>
                            <p className="flex flex-wrap items-center gap-x-3 text-sm text-neutral-600">
                                <span className="break-all" data-testid="policy-header-number">{policy.number || "Sem número"}</span>
                                {/* U18: back to the proposal, to whom may open it. */}
                                {proposalLink && (
                                    <Link href={proposalLink.url} className="font-semibold text-accent-ink underline underline-offset-2" data-testid="policy-to-proposal">{proposalLink.label}</Link>
                                )}
                            </p>
                        </div>
                    </div>
                    <span className={`px-3 py-1 rounded-full text-sm font-semibold ${statusColor}`}>
                        {status?.name || "—"}
                    </span>
                </div>

                {/* LF-100389 fase 2 (Ricardo, 23/11) — separadores, como a proposta, o
                    crédito e o imobiliário. Painéis montados e só escondidos (forceMount);
                    o ativo vai para o URL (?tab=); #comunicacoes abre o seu. */}
                <Tabs value={activeTab} onValueChange={chooseTab}>
                <DetailTabsBar id="policy-tabs" tabs={POLICY_TABS} available={detailTabs} activeTab={activeTab} badges={badges} ariaLabel="Secções da apólice" testIdPrefix="policy-tab-" badgeLabel={insuranceBadgeLabel} />

                <TabsContent value="resumo" forceMount className="mt-6 data-[state=inactive]:hidden">
                {/* Policy info */}
                <div className="bg-white rounded-2xl shadow-sm p-6 mb-6">
                    <h2 className="text-lg font-semibold text-accent-ink mb-4">Informação da Apólice</h2>
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                        {/* U14: at 320 the number keeps the whole width and the button goes under it. */}
                        <div className="flex flex-col gap-2 sm:flex-row sm:items-end">
                            {/* U14: text, not an input, so a long number is never cut at any width. */}
                            <div className="min-w-0 flex-1">
                                <span className="uppercase text-sm font-semibold">Número da Apólice</span>
                                <p className="mt-2 w-full break-all rounded-lg bg-primary-light p-3 font-semibold text-accent-ink" data-testid="policy-number-value">{policy.number || "—"}</p>
                            </div>
                            {canEditNumber && (
                                <Button variant="secondary" size="sm" className="mb-1 gap-1.5 self-start sm:self-auto"
                                    type="button"
                                    onClick={() => { setNewNumber(policy.number || ""); setEditError(""); setIsEditOpen(true); }}
                                    title="Editar número da apólice"
                                >
                                    <Pencil size={14} />
                                    Editar número
                                </Button>
                            )}
                        </div>
                        <InputReadOnly title="Estado" value={status?.name || "—"} />
                        <InputReadOnly title="Tipo de Seguro" value={insuranceType?.name || "—"} />
                        <InputReadOnly title="Fracionamento" value={splitting?.name || "—"} />
                        <InputReadOnly title="NIF" value={policy.nif || "—"} />
                        <InputReadOnly title="Data de Início" value={formatDate(policy.start_date)} />
                        <InputReadOnly title="Data de Cancelamento" value={formatDate(policy.cancel_date)} />
                        {/* U18 / R3: labelled on the server (Policy::PAYMENT_STATUS_LABELS). */}
                        <InputReadOnly title="Estado de Pagamento" value={policy.current_payment_status_label || "—"} />
                        {/* LF-100239 / LF-100307 — o contacto do cliente só aparece
                            quando há razão para ligar (atraso, em anulação, recibo
                            anulado, apólice anulada); o servidor manda `null` nos
                            outros casos, para não servir de atalho a
                            transferências de mediação/carteira. */}
                        {clientContact && (
                            <InputReadOnly title="Contacto do Cliente" value={clientContact} />
                        )}
                    </div>
                </div>

                {/* API values */}
                <div className="bg-white rounded-2xl shadow-sm p-6 mb-6">
                    <h2 className="text-lg font-semibold text-accent-ink mb-4">Valores API</h2>
                    <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <InputReadOnly title="API Base" value={formatCurrency(policy.base_api)} />
                        <InputReadOnly title="API Complementar" value={formatCurrency(policy.complementary_api)} />
                        <InputReadOnly
                            title="API Total"
                            value={formatCurrency(
                                (Number(policy.base_api) || 0) + (Number(policy.complementary_api) || 0)
                            )}
                        />
                    </div>
                </div>

                {/* Agent info */}
                {agent && (
                    <div className="bg-white rounded-2xl shadow-sm p-6 mb-6">
                        <h2 className="text-lg font-semibold text-accent-ink mb-4">Consultor</h2>
                        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <InputReadOnly title="Nome" value={agent.name || "—"} />
                            <InputReadOnly title="Email" value={agent.email || "—"} />
                            <InputReadOnly title="Código de Agente" value={agent.agent_code || "—"} />
                        </div>
                    </div>
                )}

                </TabsContent>

                {detailTabs.includes("comunicacoes") && (
                <TabsContent value="comunicacoes" forceMount className="mt-6 data-[state=inactive]:hidden">
                {/* LF-1773 — autorização de contacto do cliente (email / WhatsApp). */}
                <div id="autorizacao-contacto" className="scroll-mt-20">
                    <ContactConsentSection consent={contactConsent} />
                </div>

                {/* LF-100389 — conversa WhatsApp da equipa de Seguros (flag; fase 1 sem envio). */}
                <TeamWhatsAppPanel panel={teamWhatsApp} userId={auth?.user?.id} />
                </TabsContent>
                )}

                {detailTabs.includes("recibos") && (
                <TabsContent value="recibos" forceMount className="mt-6 data-[state=inactive]:hidden">
                {/* LF-1140 — receipts Real Vida still has open, with the Multibanco
                    reference the consultant passes to the client. */}
                <div className="bg-white rounded-2xl shadow-sm p-6 mb-6">
                    <h2 className="text-lg font-semibold text-accent-ink mb-4">Recibos por pagar e referências Multibanco</h2>
                    <MbReceiptsTable rows={mbReceipts} />
                </div>
                </TabsContent>
                )}

                <TabsContent value="historico" forceMount className="mt-6 data-[state=inactive]:hidden">
                {!(policy.price_history?.length > 0) && numberHistory.length === 0 && !meta && (
                    <p className="rounded-2xl bg-white p-6 text-sm text-neutral-600 shadow-sm">Sem alterações de preço nem de número registadas.</p>
                )}
                {/* Price History */}
                {policy.price_history && policy.price_history.length > 0 && (
                    <div className="bg-white rounded-2xl shadow-sm p-6 mb-6">
                        <h2 className="text-lg font-semibold text-accent-ink mb-4">Evolução de Preço</h2>
                        <PolicyPriceHistory priceHistory={policy.price_history} />
                    </div>
                )}

                {/* Number-change history */}
                {numberHistory.length > 0 && (
                    <div className="bg-white rounded-2xl shadow-sm p-6 mb-6">
                        <PolicyNumberHistory numberHistory={numberHistory} />
                    </div>
                )}

                {/* Import metadata */}
                {meta && (
                    <div className="bg-blue-50 border border-blue-200 rounded-2xl p-4 text-sm text-blue-800">
                        Apólice importada
                        {meta.imported_at && ` em ${formatDate(meta.imported_at)}`}
                        {meta.source_sheet && ` — Folha: ${meta.source_sheet}`}
                    </div>
                )}
                </TabsContent>
                </Tabs>
            </div>

            {/* Modal partilhado (LF-100369 B4): Esc e clique fora = Cancelar, nunca a meio do pedido */}
            <Modal
                show={isEditOpen}
                onClose={() => setIsEditOpen(false)}
                closeable={!saving}
                maxWidth="md"
                labelledBy="edit-policy-number-title"
                panelClassName="mb-0 p-6"
            >
                        <h3 id="edit-policy-number-title" className="text-lg font-semibold text-accent-ink mb-1">Editar número da apólice</h3>
                        <p className="text-xs text-neutral-600 mb-4">
                            A alteração também atualiza as comissões existentes ligadas a este número e fica registada no histórico.
                        </p>
                        <form onSubmit={submitEdit} className="space-y-3">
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
                                    value={reason}
                                    onChange={(e) => setReason(e.target.value)}
                                    placeholder="Ex.: correção de erro na importação, renumeração da seguradora"
                                    className={cn(fieldClass(), "w-full")}
                                />
                            </div>
                            {editError && (
                                <div role="alert" className="text-sm text-danger">{editError}</div>
                            )}
                            <div className="flex justify-end gap-2 pt-2">
                                <Button variant="secondary"
                                    type="button"
                                    onClick={() => setIsEditOpen(false)}
                                    disabled={saving}
                                >
                                    Cancelar
                                </Button>
                                <Button
                                    type="submit"
                                    variant="primary"
                                    disabled={saving}
                                >
                                    {saving ? "A guardar..." : "Guardar"}
                                </Button>
                            </div>
                        </form>
            </Modal>
        </AuthenticatedLayout>
    );
}

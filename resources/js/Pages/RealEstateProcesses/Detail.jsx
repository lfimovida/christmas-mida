import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, router, usePage } from "@inertiajs/react";
import { useCallback, useEffect, useRef, useState } from "react";
import { FaArrowLeft, FaBars, FaCheck, FaChevronDown, FaExclamationTriangle, FaFilePdf, FaPaperPlane, FaSpinner, FaCircle } from "react-icons/fa";
import { PersonIcon } from "@/Components/Icons";
import { handleToast, toastFlash } from "@/Components/toast";
import { useAskDialog } from "@/Components/AskDialog";
import FileInput from "@/Components/FileInput";
import SideMenu from "@/Components/RealEstateProcesses/SideMenu";
import PriorityIcon from "@/Components/RealEstateProcesses/PriorityIcon";
import RgpdProofModal from "@/Components/RealEstateProcesses/RgpdProofModal";
import PropertyDocumentsCard from "@/Components/RealEstateProcesses/PropertyDocumentsCard";
import ClientDocumentsCard from "@/Components/RealEstateProcesses/ClientDocumentsCard";
import MarketingCard from "@/Components/RealEstateProcesses/MarketingCard";
import AdvertisingCard from "@/Components/RealEstateProcesses/AdvertisingCard";
import CampaignsCard from "@/Components/RealEstateProcesses/CampaignsCard";
import FlyersCard from "@/Components/RealEstateProcesses/FlyersCard";
import SocialPostsCard from "@/Components/RealEstateProcesses/SocialPostsCard";
import OffersCard from "@/Components/RealEstateProcesses/OffersCard";
import CpcvCard from "@/Components/RealEstateProcesses/CpcvCard";
import CreditAnalysisCard from "@/Components/RealEstateProcesses/CreditAnalysisCard";
import { PRIORITY_META, PRIORITY_ORDER, formatAskingPrice, formatArea, stageOptionState, hasReachedStage, formatPercent } from "@/lib/realEstateProcess";
import { Button } from "@/Components/ui/button";
import TeamWhatsAppPanel from "@/Components/TeamWhatsApp/TeamWhatsAppPanel";
import { Tabs, TabsList, TabsTrigger, TabsContent } from "@/Components/ui/tabs";
import { replaceUrlKeepingInertia } from "@/lib/inertiaUrl";
import { RE_DETAIL_TABS, availableReDetailTabs, tabFromSearch, effectiveTab, urlWithTab, tabBadges, summaryTiles, stageProgress, tabForOwnerSection } from "@/lib/realEstateDetailTabs";

const toastErrors = (errors, fallback) => handleToast({ message: Object.values(errors || {})[0] || fallback, type: "error" });


/** Cartão de contacto (Superior Hierárquico / Consultor) — como o ContactCard do crédito. */
function ContactCard({ title, person, emptyText, extraPeople = [] }) {
    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm w-full lg:w-auto lg:min-w-[220px]">
            <h3 className="text-primary font-extrabold text-sm sm:text-base mb-4">{title}</h3>
            {person ? (
                <div className="flex items-start gap-3">
                    <div className="bg-accent rounded-full w-12 h-12 flex items-center justify-center flex-shrink-0"><PersonIcon className="w-6 h-6 text-black" /></div>
                    <div className="flex flex-col gap-0.5 min-w-0">
                        <p className="text-black font-bold text-sm sm:text-base">{person.name}</p>
                        {person.role && <p className="text-neutral-600 text-xs">{person.role}</p>}
                        <p className="text-neutral-700 text-xs sm:text-sm">{person.phone || "—"}</p>
                        <p className="text-neutral-700 text-xs sm:text-sm break-all">{person.email || "—"}</p>
                    </div>
                </div>
            ) : <p className="text-neutral-600 text-sm">{emptyText}</p>}
            {/* LF-289 — DE e DDJ da cadeia do responsável, como no crédito. */}
            {person && extraPeople.map((extra) => (
                <div key={extra.label} className="mt-4 pt-3 border-t border-neutral-200" data-testid={`contact-extra-${extra.label}`}>
                    <p className="text-neutral-600 text-xs font-semibold uppercase">{extra.label}</p>
                    <p className="text-neutral-900 font-medium text-sm">{extra.name}</p>
                    {extra.phone && <p className="text-neutral-700 text-xs sm:text-sm">{extra.phone}</p>}
                    {extra.email && <p className="text-neutral-700 text-xs sm:text-sm break-all">{extra.email}</p>}
                </div>
            ))}
        </div>
    );
}

/**
 * Faixa de estado do topo (XD 49/50): amarela enquanto falta algo, verde com
 * tudo assinado.
 *
 * **Uma coisa de cada vez.** O RGPD e o contrato são acontecimentos em
 * sequência, não um par: o contrato só passa a estar pendente depois de o
 * proprietário consentir — é o consentimento que nos autoriza a tratar-lhe os
 * dados, e mandar-lhe um contrato é tratá-los. Por isso não existe o estado
 * «os dois pendentes»: anunciá-lo era dar como em falta uma coisa que ninguém
 * tinha pedido e sobre a qual não havia nada a fazer.
 */
/** Asks the owner card to open and scroll to one of its sections. */
const FOCUS_OWNER_SECTION = "real-estate:focus-owner-section";
const focusOwnerSection = (section) => window.dispatchEvent(new CustomEvent(FOCUS_OWNER_SECTION, { detail: section }));

function StatusBand({ rgpd, contract, ownerName, canSendRgpd, canManageContract }) {
    const rgpdOk = rgpd?.status === "signed";
    const contractOk = !!contract?.complete;
    const ok = rgpdOk && contractOk;
    const owner = <>O <span className="font-bold underline">Proprietário do Imóvel</span> ({ownerName})</>;

    // The RGPD request is sent by hand (Ricardo, 22/09/2026), so before it
    // goes out the owner has nothing to sign — «ainda não assinou» would blame
    // him for a request nobody sent. Each state says whose move it is.
    let title, text, action = null;
    if (ok) {
        title = "RGPD e Contrato de Angariação assinados";
        text = <>{owner} já assinou o consentimento e o contrato de angariação.</>;
    } else if (!rgpdOk) {
        const status = rgpd?.status;
        if (status === "missing") {
            title = "RGPD por enviar";
            text = <>O pedido de consentimento RGPD ainda não foi enviado ao <span className="font-bold underline">Proprietário do Imóvel</span> ({ownerName}). O envio é manual: tem de ser o consultor a fazê-lo.</>;
            if (canSendRgpd) action = { label: "Enviar pedido RGPD", section: "rgpd" };
        } else if (status === "email_invalid") {
            title = "RGPD por enviar";
            text = <>O pedido RGPD ao <span className="font-bold underline">Proprietário do Imóvel</span> ({ownerName}) não chegou a sair — confirma o email do proprietário e reenvia.</>;
            if (canSendRgpd) action = { label: "Rever e reenviar", section: "rgpd" };
        } else if (status === "rejected") {
            title = rgpd.rejected_explicit ? "RGPD recusado" : "RGPD expirado";
            text = <>{owner} {rgpd.rejected_explicit ? "recusou" : "não assinou a tempo"} o consentimento RGPD ({rgpd.rejected_at_formatted}).</>;
            if (canSendRgpd) action = { label: "Ir para o RGPD", section: "rgpd" };
        } else {
            title = "RGPD pendente";
            text = <>{owner} ainda não assinou o consentimento RGPD — pedido enviado em {rgpd?.sent_at_formatted}.</>;
            action = { label: "Ver pedido RGPD", section: "rgpd" };
        }
    } else if (contract?.request?.awaiting) {
        // The owner already sent it back: the next move is the consultant's,
        // and the band has to say so rather than «ainda não tem o contrato».
        title = "Contrato recebido — por validar";
        text = <>{owner} devolveu o contrato de angariação assinado. Abre-o e valida-o para o processo avançar.</>;
        if (canManageContract) action = { label: "Validar o contrato", section: "contract" };
    } else if (contract?.request && !contract.request.email_failed) {
        // The request is out: the owner is the one who has to act now.
        title = "Contrato de Angariação pendente";
        text = <>{owner} ainda não devolveu o contrato de angariação assinado — pedido enviado em {contract.request.sent_at_formatted}.</>;
        if (canManageContract) action = { label: "Ver o pedido", section: "contract" };
    } else {
        title = "Contrato de Angariação pendente";
        text = <>{owner} ainda não tem o contrato de angariação registado.</>;
        if (canManageContract) action = { label: "Ir para o contrato", section: "contract" };
    }

    return (
        <div className={`rounded-2xl border-l-8 px-5 py-4 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 ${ok ? "bg-green-50 border-green-600" : "bg-yellow-50 border-accent"}`}>
            <div>
                <p className="flex items-center gap-2 font-extrabold text-black"><FaCircle className={`w-3 h-3 ${ok ? "text-green-600" : "text-accent-ink"}`} />{title}</p>
                <p className="text-sm text-neutral-900 mt-1 ml-5">{text}</p>
            </div>
            {action && (
                <Button variant="primary" className="self-start sm:self-center ml-5 sm:ml-0 shrink-0" type="button" onClick={() => focusOwnerSection(action.section)}>{action.label}</Button>
            )}
        </div>
    );
}

const SIDES = [
    { id: "LF", label: "L&F", full: "L&F (gestão)" },
    { id: "C", label: "C", full: "Consultor" },
    { id: "Proprietário", label: "Proprietário", full: "Proprietário do Imóvel" },
];

/** «De que lado estão as pendências?» — igual ao PendingSideCard do crédito, com os lados da mediação. */
function PendingSideCard({ pendingSide, isManual, canEdit, onSelect, onAuto }) {
    const active = SIDES.find((s) => s.id === pendingSide) || SIDES[0];
    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm w-full h-full flex flex-col">
            <div className="flex items-start justify-between gap-2 mb-2">
                <h3 className="text-primary font-extrabold text-base sm:text-lg">De que lado estão as pendências?</h3>
                <span className={`shrink-0 text-xs font-semibold px-2 py-0.5 rounded-full ${isManual ? "bg-amber-100 text-amber-800" : "bg-green-100 text-green-800"}`}>{isManual ? "Manual" : "Automático"}</span>
            </div>
            <p className="text-neutral-600 text-xs sm:text-sm mb-4 text-center">{isManual ? "Definida manualmente — não muda automaticamente com a etapa." : "Atualizada automaticamente conforme a etapa do processo."}</p>
            <div className="flex flex-col items-center flex-1">
                <div className="bg-accent rounded-full w-24 h-24 sm:w-28 sm:h-28 flex items-center justify-center mb-3" title={active.full}><PersonIcon className="w-14 h-14 text-accent-foreground" /></div>
                <p className="text-black font-bold text-lg mb-6">{active.id === "Proprietário" ? "Proprietário" : active.full}</p>
                <div className="flex gap-6">
                    {SIDES.map((side) => {
                        const isActive = side.id === active.id;
                        const inner = (<><div className={`rounded-full w-10 h-10 flex items-center justify-center ${isActive ? "bg-accent" : "bg-neutral-400"}`}><PersonIcon className={`w-6 h-6 ${isActive ? "text-accent-foreground" : "text-white"}`} /></div><span className={`mt-1 text-xs font-bold ${isActive ? "text-black" : "text-neutral-600"}`}>{side.label}</span></>);
                        return canEdit && !isActive
                            ? <button key={side.id} type="button" onClick={() => onSelect(side.id)} className="flex flex-col items-center hover:opacity-100 opacity-70" title={`Definir manualmente: ${side.full}`}>{inner}</button>
                            : <div key={side.id} className="flex flex-col items-center" title={side.full}>{inner}</div>;
                    })}
                </div>
                {canEdit && isManual && <button type="button" onClick={onAuto} className="mt-5 text-xs font-semibold text-primary hover:underline">Voltar a automático</button>}
                {canEdit && !isManual && <p className="mt-4 text-xs text-neutral-600 text-center">Clica num lado para o definir manualmente.</p>}
            </div>
        </div>
    );
}

/** «Em que etapa se encontra o processo?» — 9 etapas + 3 terminais + GUARDAR; as opções bloqueadas dizem porquê. */
function StageCard({ constants, currentStage, selected, onSelect, onSave, saving, canEdit, canClose, gateBlockReason }) {
    const option = (stage) => {
        const { enabled, reason } = stageOptionState(stage, { constants, canEdit, canClose, gateBlockReason });
        const checked = selected === stage;
        return (
            <label key={stage} title={reason || undefined} className={`flex items-center gap-2 ${enabled ? "cursor-pointer" : "cursor-not-allowed opacity-50"}`}>
                <input type="radio" name="stage" className="sr-only" checked={checked} disabled={!enabled} onChange={() => enabled && onSelect(stage)} />
                <span className={`w-5 h-5 rounded-lg border-2 flex items-center justify-center flex-shrink-0 ${checked ? "bg-accent border-accent" : "border-neutral-200"}`}>{checked && <FaCheck className="w-3 h-3 text-accent-foreground" />}</span>
                <span className={`text-sm ${checked ? "font-bold text-black" : "text-neutral-800"}`}>{stage}{stage === currentStage && !checked ? <span className="text-neutral-600 text-xs"> (atual)</span> : null}</span>
            </label>
        );
    };
    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm w-full h-full flex flex-col">
            <h3 className="text-primary font-extrabold text-base sm:text-lg mb-5">Em que etapa se encontra o processo?</h3>
            <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-3 mb-4">{(constants.stages || []).map(option)}</div>
            {/* Os terminais numa linha própria, como no XD (Não Qualificado · Recusado · Expirado). */}
            <div className="grid grid-cols-1 sm:grid-cols-3 gap-3 mb-5 pt-4 border-t border-neutral-50 flex-1">{(constants.terminalStages || []).map(option)}</div>
            {gateBlockReason && <p className="text-xs text-amber-700 bg-amber-50 rounded-lg px-3 py-2 mb-4 flex items-start gap-2"><FaExclamationTriangle className="w-3 h-3 mt-0.5 flex-shrink-0" />{gateBlockReason}</p>}
            {canEdit && (
                <Button variant="primary" size="lg" className="self-start uppercase" type="button" onClick={onSave} disabled={saving || selected === currentStage}>{saving ? "A guardar..." : "Guardar"}</Button>
            )}
        </div>
    );
}

function Input({ label, value, onChange, disabled, type = "text", ...props }) {
    return (
        <div>
            <label className="block text-sm font-bold text-black mb-1">{label}</label>
            <input type={type} value={value ?? ""} onChange={(e) => onChange(e.target.value)} disabled={disabled} {...props} className={`w-full rounded-full px-4 py-2.5 text-sm border-none focus:ring-2 focus:ring-accent ${disabled ? "bg-neutral-50 text-neutral-800" : "bg-white ring-1 ring-neutral-100 text-black"}`} />
        </div>
    );
}

/** Barra de estado RGPD / Contrato (XD: amarela com triângulo a pendente, verde a assinada, «Ver prova»). */
function StatusBar({ ok, text, action, onAction, actionBusy = false, href = null }) {
    return (
        <div className="flex items-center gap-3">
            {!ok && <FaExclamationTriangle className="w-7 h-7 text-accent-ink flex-shrink-0" />}
            <div className={`flex-1 flex items-center justify-between gap-3 rounded-lg px-4 py-2.5 text-accent-foreground text-xs sm:text-sm ${ok ? "bg-green-600" : "bg-accent"}`}>
                <span>{text}</span>
                {action && (href
                    ? <a href={href} target="_blank" rel="noopener noreferrer" className="font-bold whitespace-nowrap hover:underline">{action}</a>
                    : <button type="button" onClick={onAction} disabled={actionBusy} className="font-bold whitespace-nowrap hover:underline disabled:opacity-60">{actionBusy ? "A enviar…" : action}</button>)}
            </div>
        </div>
    );
}

/** «Detalhes do Proprietário» + RGPD + Contrato de Angariação (XD 49/50, F2). */
function OwnerCard({ process, permissions, constants }) {
    const { owner, rgpd, contract } = process;
    const [editing, setEditing] = useState(false);
    const [form, setForm] = useState({ owner_name: owner.name, owner_nif: owner.nif, owner_phone: owner.phone, owner_email: owner.email });
    const [saving, setSaving] = useState(false);
    const [sendingRgpd, setSendingRgpd] = useState(false);
    const [proofOpen, setProofOpen] = useState(false);
    // The contract is the business of «Angariação do Imóvel»: it is asked for
    // after the owner consents. Before that the form starts closed — still one
    // click away, for whoever has the whole thing on paper already.
    // Once the request is out there is nothing left to fill in: the form stays
    // closed until the consultant asks for it (or the send failed).
    const contractRequestOut = !!contract.request && !contract.request.email_failed;
    const contractIsCurrent = !contract.complete && !contractRequestOut && hasReachedStage(process.stage, "Angariação do Imóvel", constants.stages);
    const rgpdSigned = rgpd.status === "signed";
    const [contractOpen, setContractOpen] = useState(contractIsCurrent);
    // Same reason as the property-documents and marketing blocks: the page is
    // not remounted when the owner's signature moves the process on, so open
    // the form at that moment. Open only, never close.
    useEffect(() => { if (contractIsCurrent) setContractOpen(true); }, [contractIsCurrent]);
    // Nothing pre-selected: an exclusive contract binds the owner, so it has to
    // be chosen, never saved because it happened to be ticked already.
    const savedTerms = { listing_contract_type: contract.type || "", listing_contract_starts_at: contract.starts_at || "", listing_contract_ends_at: contract.ends_at || "", listing_commission_pct: contract.commission_pct ?? "" };
    const [contractForm, setContractForm] = useState(savedTerms);
    const [contractFile, setContractFile] = useState(null);
    const [draftFile, setDraftFile] = useState(null);
    // The two uploads are alternatives, not steps: the prepared contract goes
    // to the owner by link, the signed one is for a contract already signed on
    // paper. Only the one for the chosen route is shown.
    const [signMode, setSignMode] = useState(contract.document ? "paper" : "link");
    const contractDirty = contractFile !== null || draftFile !== null
        || Object.keys(savedTerms).some((k) => String(contractForm[k] ?? "") !== String(savedTerms[k] ?? ""));
    const [contractSaving, setContractSaving] = useState(false);
    const [contractErrors, setContractErrors] = useState({});
    const fileRef = useRef(null);
    const draftRef = useRef(null);
    const clearFiles = () => {
        setContractFile(null);
        setDraftFile(null);
        if (fileRef.current) fileRef.current.value = "";
        if (draftRef.current) draftRef.current.value = "";
    };
    const [collapsed, setCollapsed] = useState(false);
    const [highlight, setHighlight] = useState(null);

    // The status band's button: open whatever hides the section, then bring
    // it into view and flash it so the eye lands on the right place.
    useEffect(() => {
        const onFocus = (e) => {
            const section = e.detail;
            setCollapsed(false);
            if (section === "contract") setContractOpen(true);
            setHighlight(section);
            // LF-1771: o separador «Proprietário» pode estar escondido até ao frame
            // seguinte (a página troca de separador com o mesmo evento).
            requestAnimationFrame(() => requestAnimationFrame(() => document.getElementById(`owner-section-${section}`)?.scrollIntoView({ behavior: "smooth", block: "start" })));
            setTimeout(() => setHighlight((h) => (h === section ? null : h)), 1800);
        };
        window.addEventListener(FOCUS_OWNER_SECTION, onFocus);
        return () => window.removeEventListener(FOCUS_OWNER_SECTION, onFocus);
    }, []);
    const highlightClass = (section) => `rounded-2xl transition-shadow duration-500 ${highlight === section ? "ring-2 ring-accent ring-offset-4" : ""}`;

    useEffect(() => { setForm({ owner_name: owner.name, owner_nif: owner.nif, owner_phone: owner.phone, owner_email: owner.email }); }, [owner.name, owner.nif, owner.phone, owner.email]);

    const saveOwner = () => {
        setSaving(true);
        router.patch(route("real-estate.process.update-owner", { id: process.id }), form, {
            preserveScroll: true,
            onSuccess: (page) => { setEditing(false); toastFlash(page, "Dados do proprietário guardados."); },
            onError: (e) => toastErrors(e, "Não foi possível guardar o proprietário."),
            onFinish: () => setSaving(false),
        });
    };

    const sendRgpd = () => {
        setSendingRgpd(true);
        router.post(route("real-estate.process.send-rgpd", { id: process.id }), {}, {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Pedido RGPD enviado ao proprietário."),
            onError: (e) => toastErrors(e, "Não foi possível enviar o pedido RGPD."),
            onFinish: () => setSendingRgpd(false),
        });
    };

    const saveContract = (e) => {
        e.preventDefault();
        setContractSaving(true);
        setContractErrors({});
        const payload = { ...contractForm };
        if (contractFile) payload.file = contractFile;
        if (draftFile) payload.draft = draftFile;
        router.post(route("real-estate.process.save-contract", { id: process.id }), payload, {
            preserveScroll: true, forceFormData: true,
            onSuccess: (page) => { clearFiles(); setContractOpen(false); toastFlash(page, "Condições do contrato guardadas."); },
            onError: (errors) => { setContractErrors(errors || {}); toastErrors(errors, "Não foi possível registar o contrato."); },
            onFinish: () => setContractSaving(false),
        });
    };

    // Asks the owner for the contract by link. Sends the same terms as
    // «Guardar» AND the prepared contract in one go, so the consultant never
    // has to save first and ask second, in the right order.
    const requestContract = () => {
        setContractSaving(true);
        setContractErrors({});
        const payload = { ...contractForm };
        if (draftFile) payload.draft = draftFile;
        router.post(route("real-estate.process.request-contract", { id: process.id }), payload, {
            preserveScroll: true, forceFormData: true,
            onSuccess: (page) => { clearFiles(); setContractOpen(false); toastFlash(page, "Pedido do contrato enviado ao proprietário."); },
            onError: (errors) => { setContractErrors(errors || {}); toastErrors(errors, "Não foi possível pedir o contrato."); },
            onFinish: () => setContractSaving(false),
        });
    };

    // Valida o ficheiro que o proprietário enviou pelo link. É esta acção, e
    // não o envio dele, que torna o ficheiro o contrato do processo.
    const validateContract = () => {
        setContractSaving(true);
        router.post(route("real-estate.process.validate-contract", { id: process.id }), {}, {
            preserveScroll: true,
            // Registered now: the form (opened from the band to validate) has
            // nothing left to ask the owner, so it closes.
            onSuccess: (page) => { setContractOpen(false); toastFlash(page, "Contrato de angariação validado."); },
            onError: (errors) => toastErrors(errors, "Não foi possível validar o contrato."),
            onFinish: () => setContractSaving(false),
        });
    };

    const rgpdText = {
        missing: "Consentimento de tratamento de dados ainda não pedido ao proprietário",
        pending: `Consentimento de tratamento de dados pendente de assinatura — pedido enviado em ${rgpd.sent_at_formatted}`,
        email_invalid: "O pedido RGPD não foi enviado — confirma o email do proprietário e reenvia",
        signed: `Consentimento de tratamento de dados assinado em ${rgpd.signed_at_formatted}`,
        rejected: `Consentimento ${rgpd.rejected_explicit ? "recusado" : "expirado"} em ${rgpd.rejected_at_formatted}`,
    }[rgpd.status] || "";

    // Recusado num processo fechado: só a prova (se a houver). Recusado num
    // processo reaberto pelo Gestor(a)/CEO: pode pedir-se de novo.
    const rgpdAction = rgpd.status === "signed" || (rgpd.status === "rejected" && rgpd.proof && process.is_completed)
        ? { action: "Ver prova", onAction: () => setProofOpen(true) }
        : permissions.canSendRgpd && (rgpd.status !== "rejected" || !process.is_completed)
            ? { action: rgpd.status === "missing" ? "Enviar RGPD" : rgpd.status === "rejected" ? "Pedir novo consentimento" : "Reenviar pedido", onAction: sendRgpd, actionBusy: sendingRgpd }
            : {};

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm">
            <div className="flex items-center justify-between gap-3 mb-4">
                <h3 className="text-primary font-extrabold text-lg sm:text-xl">Detalhes do Proprietário</h3>
                <div className="flex items-center gap-2">
                    {permissions.canEditOwner && !collapsed && (editing
                        ? <><button type="button" onClick={() => setEditing(false)} className="text-sm font-bold text-neutral-700 px-4 py-2 rounded-full bg-neutral-50">Anular</button><Button variant="primary" type="button" onClick={saveOwner} disabled={saving}>{saving ? "A guardar…" : "Guardar"}</Button></>
                        : <Button variant="primary" type="button" onClick={() => setEditing(true)}>Editar</Button>)}
                    <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent-ink p-1" title={collapsed ? "Expandir" : "Recolher"}><FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} /></button>
                </div>
            </div>

            {!collapsed && (
                <>
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <Input label="Nome Completo" value={form.owner_name} onChange={(v) => setForm({ ...form, owner_name: v })} disabled={!editing} />
                        <Input label="NIF" value={form.owner_nif} onChange={(v) => setForm({ ...form, owner_nif: v.replace(/\D/g, "") })} disabled={!editing} maxLength={9} inputMode="numeric" />
                        <Input label="Contacto" value={form.owner_phone} onChange={(v) => setForm({ ...form, owner_phone: v })} disabled={!editing} />
                        <Input label="Email" type="email" value={form.owner_email} onChange={(v) => setForm({ ...form, owner_email: v })} disabled={!editing} />
                    </div>

                    <div id="owner-section-rgpd" className={`mt-6 scroll-mt-24 ${highlightClass("rgpd")}`}>
                        <p className="text-sm font-bold text-black mb-2">RGPD</p>
                        <StatusBar ok={rgpd.status === "signed"} text={rgpdText} {...rgpdAction} />
                        {rgpd.status === "pending" && rgpd.public_url && (
                            <p className="mt-1 ml-10 text-xs text-neutral-600 break-all">Link enviado ao proprietário: <a href={rgpd.public_url} target="_blank" rel="noopener noreferrer" className="text-accent-ink underline">{rgpd.public_url}</a></p>
                        )}
                    </div>

                    <div id="owner-section-contract" className={`mt-5 scroll-mt-24 ${highlightClass("contract")}`}>
                        <div className="flex items-center justify-between gap-2 mb-2">
                            <p className="text-sm font-bold text-black">Contrato de Angariação{contract.complete && contract.type_label && <span className={`ml-2 text-xs font-bold uppercase tracking-wide px-2 py-0.5 rounded-full ${contract.type === "exclusivo" ? "bg-accent/15 text-accent-hover" : "bg-neutral-50 text-neutral-700"}`}>{contract.type_label}</span>}</p>
                            {permissions.canManageContract && <button type="button" onClick={() => setContractOpen((v) => !v)} className="text-xs font-bold text-accent-ink hover:underline">{contractOpen ? "Fechar" : contract.complete ? "Alterar" : "Registar contrato"}</button>}
                        </div>
                        <StatusBar
                            ok={contract.complete}
                            text={contract.complete
                                ? `Contrato de Angariação ${contract.type_label?.toLowerCase()} registado em ${contract.registered_at_formatted} por ${contract.registered_by || "—"}${contract.starts_at ? ` · início ${contract.starts_at.split("-").reverse().join("-")}` : ""}${contract.ends_at ? ` · fim ${contract.ends_at.split("-").reverse().join("-")}` : ""}${contract.commission_pct !== null && contract.commission_pct !== undefined ? ` · comissão ${formatPercent(contract.commission_pct)}` : ""}`
                                : contract.request?.awaiting
                                    ? "Contrato de Angariação recebido do proprietário — falta validá-lo"
                                    : contractRequestOut
                                        ? "Contrato de Angariação pedido ao proprietário — à espera do contrato assinado"
                                        : rgpdSigned
                                            ? "Contrato de Angariação pendente — regista as condições e carrega o contrato preparado, ou o PDF assinado se o tens em papel"
                                            : "Contrato de Angariação — podes já preparar as condições e o contrato; o pedido sai sozinho quando o proprietário assinar o RGPD"}
                            action={contract.document ? "Ver PDF" : null}
                            href={contract.document?.url}
                        />
                        {contract.document && (
                            <p className="mt-1 ml-10 text-xs text-neutral-600">
                                {contract.document.from_owner
                                    ? `${contract.document.name} · enviado pelo proprietário em ${contract.document.uploaded_at_formatted} · validado por ${contract.registered_by || "—"} em ${contract.registered_at_formatted}`
                                    : `${contract.document.name} · carregado por ${contract.document.uploaded_by || "—"} em ${contract.document.uploaded_at_formatted}`}
                            </p>
                        )}
                        {contract.draft && !contract.complete && (
                            <p className="mt-1 ml-10 text-xs text-neutral-600">Contrato preparado para o proprietário: <a href={contract.draft.url} target="_blank" rel="noopener noreferrer" className="text-accent-ink underline">{contract.draft.name}</a></p>
                        )}
                        {/* What is still missing for the link request to go out.
                            Only after the RGPD is signed — before that the
                            contract is not pending yet, and saying so was the
                            bug this section was rewritten for. */}
                        {contract.request_block_reason && (
                            <p className="mt-2 ml-10 text-xs font-semibold text-amber-800">Para o pedido do contrato sair: {contract.request_block_reason}</p>
                        )}

                        {/* O pedido por link. Duas faixas distintas de propósito:
                            um ficheiro RECEBIDO ainda não é o contrato, e uma
                            faixa verde aqui seria a quarta «frase verdadeira
                            sobre um estado que não existe» desta fatia. */}
                        {contract.request?.awaiting && (
                            <div className="mt-3 rounded-2xl bg-amber-50 ring-1 ring-amber-200 p-3">
                                <p className="text-sm font-bold text-amber-900">Contrato recebido do proprietário — por validar</p>
                                <p className="mt-1 text-xs text-amber-800">Enviado pelo proprietário em {contract.request.uploaded_at_formatted}. Abre-o e confirma que é o contrato assinado: o processo só avança depois de validares.</p>
                                <div className="mt-2 flex flex-wrap items-center gap-3">
                                    {contract.request.document && <a href={contract.request.document.url} target="_blank" rel="noopener noreferrer" className="text-xs font-bold text-accent-ink hover:underline">Ver ficheiro ({contract.request.document.name})</a>}
                                    {permissions.canManageContract && <Button variant="primary" size="sm" type="button" onClick={validateContract} disabled={contractSaving}>Validar contrato</Button>}
                                </div>
                            </div>
                        )}
                        {contract.request && !contract.request.awaiting && !contract.complete && (
                            <p className="mt-2 ml-10 text-xs text-neutral-600">
                                {contract.request.email_failed
                                    ? "O pedido do contrato não chegou a sair — confirma o email do proprietário e pede outra vez."
                                    : `Pedido enviado ao proprietário em ${contract.request.sent_at_formatted} — à espera do contrato assinado.`}
                            </p>
                        )}

                        {contractOpen && permissions.canManageContract && (
                            <form onSubmit={saveContract} className="mt-4 bg-neutral-50 rounded-2xl p-4 grid grid-cols-1 md:grid-cols-2 gap-4">
                                <p className="md:col-span-2 text-xs text-neutral-600">Os campos com * são obrigatórios para pedir o contrato ao proprietário ou registar o contrato assinado. Até lá podes guardar só o que já está acordado.</p>
                                <div>
                                    <label className="block text-sm font-bold text-black mb-1">Tipo de contrato *</label>
                                    <div className="flex gap-4">
                                        {Object.entries(constants.contractTypeLabels || {}).map(([v, l]) => (
                                            <label key={v} className="flex items-center gap-2 text-sm cursor-pointer"><input type="radio" name="listing_contract_type" checked={contractForm.listing_contract_type === v} onChange={() => setContractForm({ ...contractForm, listing_contract_type: v })} />{l}</label>
                                        ))}
                                    </div>
                                    {contractErrors.listing_contract_type && <p className="text-xs text-red-600 mt-1">{contractErrors.listing_contract_type}</p>}
                                </div>
                                <div>
                                    <label className="block text-sm font-bold text-black mb-1">Comissão (%) *</label>
                                    <input type="number" step="0.01" min="0" max="100" value={contractForm.listing_commission_pct} onChange={(e) => setContractForm({ ...contractForm, listing_commission_pct: e.target.value })} className="w-full rounded-full px-4 py-2.5 text-sm bg-white ring-1 ring-neutral-100 border-none focus:ring-2 focus:ring-accent" />
                                    {contractErrors.listing_commission_pct && <p className="text-xs text-red-600 mt-1">{contractErrors.listing_commission_pct}</p>}
                                </div>
                                <div>
                                    <Input label="Início *" type="date" value={contractForm.listing_contract_starts_at} onChange={(v) => setContractForm({ ...contractForm, listing_contract_starts_at: v })} />
                                    {contractErrors.listing_contract_starts_at && <p className="text-xs text-red-600 mt-1">{contractErrors.listing_contract_starts_at}</p>}
                                </div>
                                <div>
                                    <Input label="Fim / validade *" type="date" value={contractForm.listing_contract_ends_at} onChange={(v) => setContractForm({ ...contractForm, listing_contract_ends_at: v })} />
                                    {contractErrors.listing_contract_ends_at && <p className="text-xs text-red-600 mt-1">{contractErrors.listing_contract_ends_at}</p>}
                                </div>
                                <div className="md:col-span-2">
                                    <label className="block text-sm font-bold text-black mb-1">Como vai ser assinado?</label>
                                    <div className="flex flex-col sm:flex-row gap-2 sm:gap-6">
                                        <label className="flex items-center gap-2 text-sm cursor-pointer"><input type="radio" name="contract_sign_mode" checked={signMode === "link"} onChange={() => { setSignMode("link"); setContractFile(null); if (fileRef.current) fileRef.current.value = ""; }} />Pelo proprietário, por link</label>
                                        <label className="flex items-center gap-2 text-sm cursor-pointer"><input type="radio" name="contract_sign_mode" checked={signMode === "paper"} onChange={() => { setSignMode("paper"); setDraftFile(null); if (draftRef.current) draftRef.current.value = ""; }} />Já está assinado em papel</label>
                                    </div>
                                </div>
                                {signMode === "link" ? (
                                    <div className="md:col-span-2">
                                        <label className="block text-sm font-bold text-black mb-1">Contrato preparado {contract.draft ? "(opcional — substitui o atual)" : ""}</label>
                                        <p className="text-xs text-neutral-600 mb-2">É o documento que o proprietário vai descarregar, assinar e devolver pelo link. Tu validas antes de contar.</p>
                                        <FileInput ref={draftRef} accept="application/pdf" file={draftFile} onChange={(e) => setDraftFile(e.target.files?.[0] || null)} />
                                        {contractErrors.draft && <p className="text-xs text-red-600 mt-1">{contractErrors.draft}</p>}
                                        {!rgpdSigned && <p className="mt-2 text-xs text-neutral-600">O pedido sai sozinho quando o proprietário assinar o RGPD, se as condições e o contrato preparado já estiverem guardados.</p>}
                                    </div>
                                ) : (
                                    <div className="md:col-span-2">
                                        <label className="block text-sm font-bold text-black mb-1">PDF do contrato assinado {contract.document ? "(opcional — substitui o atual)" : ""}</label>
                                        <FileInput ref={fileRef} accept="application/pdf" file={contractFile} onChange={(e) => setContractFile(e.target.files?.[0] || null)} />
                                        {contractErrors.file && <p className="text-xs text-red-600 mt-1">{contractErrors.file}</p>}
                                    </div>
                                )}
                                {(contractErrors.contract_request || contractErrors.contract) && (
                                    <p className="md:col-span-2 text-xs text-red-600">{contractErrors.contract_request || contractErrors.contract}</p>
                                )}
                                <div className="md:col-span-2 flex flex-wrap justify-end gap-3">
                                    <button type="button" onClick={() => { setContractForm(savedTerms); clearFiles(); setContractErrors({}); setContractOpen(false); }} className="text-sm font-bold text-neutral-700 px-4 py-2 rounded-full bg-neutral-50">Anular</button>
                                    {rgpdSigned && signMode === "link" && !contract.complete && !contract.request?.awaiting && <Button variant="secondary" type="button" onClick={requestContract} disabled={contractSaving}>{contract.request ? "Reenviar pedido ao proprietário" : "Pedir ao proprietário"}</Button>}
                                    <Button variant="primary" type="submit" disabled={contractSaving || !contractDirty} title={contractDirty ? undefined : "Ainda não alteraste nada"}>{contractSaving ? <><FaSpinner className="animate-spin" />A guardar…</> : <><FaFilePdf />{signMode === "paper" && contractFile ? "Registar contrato" : "Guardar"}</>}</Button>
                                </div>
                            </form>
                        )}
                    </div>
                </>
            )}

            {proofOpen && <RgpdProofModal rgpd={rgpd} onClose={() => setProofOpen(false)} />}
        </div>
    );
}

/** «Detalhes do Imóvel» — os campos de `houses` + fotografias. */
function HouseCard({ process, permissions }) {
    const house = process.house;
    const [editing, setEditing] = useState(false);
    const [collapsed, setCollapsed] = useState(false);
    const [saving, setSaving] = useState(false);
    const [form, setForm] = useState(house ? { location: house.location, city: house.city, district: house.district, property_type: house.property_type, price: house.price, area: house.area, bedrooms: house.bedrooms, bathrooms: house.bathrooms, description: house.description } : {});

    if (!house) {
        return <div className="bg-white rounded-2xl p-6 shadow-sm"><h3 className="text-primary font-extrabold text-lg">Detalhes do Imóvel</h3><p className="text-neutral-600 text-sm mt-2">Sem imóvel associado.</p></div>;
    }

    const save = () => {
        setSaving(true);
        router.patch(route("real-estate.process.update-house", { id: process.id }), form, {
            preserveScroll: true,
            onSuccess: (page) => { setEditing(false); toastFlash(page, "Dados do imóvel guardados."); },
            onError: (e) => toastErrors(e, "Não foi possível guardar o imóvel."),
            onFinish: () => setSaving(false),
        });
    };

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm">
            <div className="flex items-center justify-between gap-3 mb-4">
                <h3 className="text-primary font-extrabold text-lg sm:text-xl">Detalhes do Imóvel</h3>
                <div className="flex items-center gap-2">
                    {permissions.canEditHouse && !collapsed && (editing
                        ? <><button type="button" onClick={() => setEditing(false)} className="text-sm font-bold text-neutral-700 px-4 py-2 rounded-full bg-neutral-50">Anular</button><Button variant="primary" type="button" onClick={save} disabled={saving}>{saving ? "A guardar…" : "Guardar"}</Button></>
                        : <Button variant="primary" type="button" onClick={() => setEditing(true)}>Editar</Button>)}
                    <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent-ink p-1" title={collapsed ? "Expandir" : "Recolher"}><FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} /></button>
                </div>
            </div>
            {!collapsed && (
                <>
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <Input label="Morada" value={form.location} onChange={(v) => setForm({ ...form, location: v })} disabled={!editing} />
                        <Input label="Localidade" value={form.city} onChange={(v) => setForm({ ...form, city: v })} disabled={!editing} />
                        <Input label="Freguesia / Zona" value={form.district} onChange={(v) => setForm({ ...form, district: v })} disabled={!editing} />
                        <Input label="Preço (€)" type={editing ? "number" : "text"} step="0.01" value={editing ? form.price : formatAskingPrice(house.price)} onChange={(v) => setForm({ ...form, price: v })} disabled={!editing} />
                        <div className="grid grid-cols-3 gap-3">
                            <Input label="Área Bruta" type={editing ? "number" : "text"} value={editing ? form.area : formatArea(house.area)} onChange={(v) => setForm({ ...form, area: v })} disabled={!editing} />
                            <Input label="Quartos" type="number" min="0" value={form.bedrooms} onChange={(v) => setForm({ ...form, bedrooms: v })} disabled={!editing} />
                            <Input label="Casas de Banho" type="number" min="0" value={form.bathrooms} onChange={(v) => setForm({ ...form, bathrooms: v })} disabled={!editing} />
                        </div>
                        <Input label="Tipologia" value={form.property_type} onChange={(v) => setForm({ ...form, property_type: v })} disabled={!editing} />
                        <div className="md:col-span-2">
                            <label className="block text-sm font-bold text-black mb-1">Descrição</label>
                            <textarea rows={3} value={form.description ?? ""} onChange={(e) => setForm({ ...form, description: e.target.value })} disabled={!editing} className={`w-full rounded-2xl px-4 py-2.5 text-sm border-none focus:ring-2 focus:ring-accent resize-none ${editing ? "bg-white ring-1 ring-neutral-100" : "bg-neutral-50 text-neutral-800"}`} />
                        </div>
                    </div>
                    {house.images?.length > 0 && (
                        <div className="mt-4 flex gap-3 overflow-x-auto">
                            {house.images.map((src, i) => <img key={i} src={src} alt={`Fotografia ${i + 1} do imóvel`} className="h-24 w-32 object-cover rounded-2xl flex-shrink-0" />)}
                        </div>
                    )}
                </>
            )}
        </div>
    );
}

/** «Notas sobre o processo» com histórico, Anular/Guardar e «Atualizado no dia …». */
function NotesCard({ process, canAdd }) {
    const [note, setNote] = useState("");
    const [saving, setSaving] = useState(false);
    const [showHistory, setShowHistory] = useState(true);
    const notes = process.notes || [];

    const save = () => {
        if (!note.trim()) return;
        setSaving(true);
        router.post(route("real-estate.process.add-note", { id: process.id }), { note }, {
            preserveScroll: true,
            onSuccess: (page) => { setNote(""); toastFlash(page, "Nota adicionada."); },
            onError: (e) => toastErrors(e, "Não foi possível adicionar a nota."),
            onFinish: () => setSaving(false),
        });
    };

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm">
            <div className="flex items-center justify-between gap-3 mb-4">
                <h3 className="text-primary font-extrabold text-lg sm:text-xl">Notas sobre o processo</h3>
                <Button variant="primary" type="button" onClick={() => setShowHistory((v) => !v)}>Histórico{notes.length ? ` (${notes.length})` : ""}</Button>
            </div>
            {canAdd && (
                <>
                    <textarea value={note} onChange={(e) => setNote(e.target.value)} rows={4} placeholder="Insere aqui as tuas observações..." className="w-full px-4 py-3 bg-neutral-50 rounded-2xl text-sm text-neutral-800 placeholder-neutral-400 min-h-[110px] resize-none border-0 focus:ring-2 focus:ring-accent" />
                    <div className="flex flex-wrap items-center justify-between gap-3 mt-3">
                        <span className="text-xs text-accent-ink">{notes[0] ? `Atualizado no dia ${notes[0].created_at_formatted}` : "Ainda sem notas"}</span>
                        <div className="flex gap-3">
                            <Button variant="dark" type="button" onClick={() => setNote("")}>Anular</Button>
                            <Button variant="primary" type="button" onClick={save} disabled={!note.trim() || saving}>{saving ? "A guardar…" : "Guardar"}</Button>
                        </div>
                    </div>
                </>
            )}
            {showHistory && (
                <div className="mt-5 space-y-4 max-h-[420px] overflow-y-auto">
                    {notes.length === 0 ? <p className="text-neutral-600 text-sm">Ainda não há notas.</p> : notes.map((n) => (
                        <div key={n.id}>
                            <span className="block text-sm font-bold text-neutral-900 mb-1">{n.user.name}</span>
                            <div className="flex items-center gap-3">
                                <div className="bg-accent text-black text-xs font-black w-10 h-10 rounded-full flex items-center justify-center flex-shrink-0">{n.user.role_code}</div>
                                <div className="flex-1 bg-neutral-50 rounded-2xl px-4 py-2.5 text-sm text-neutral-800 min-w-0"><span className="whitespace-pre-wrap break-words">{n.note}</span></div>
                                <span className="text-xs text-neutral-600 whitespace-nowrap">{n.created_at_formatted}</span>
                            </div>
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}

/** «Gestão de Lembretes» (XD 49/50): próximo envio, alterar horário, disparar agora, histórico. */
function RemindersCard({ process, canManage }) {
    const r = process.reminders;
    const [time, setTime] = useState(r.time);
    const [enabled, setEnabled] = useState(r.enabled);
    const [saving, setSaving] = useState(false);
    const [sending, setSending] = useState(false);
    const [collapsed, setCollapsed] = useState(false);

    const save = () => {
        setSaving(true);
        router.patch(route("real-estate.process.update-reminders", { id: process.id }), { reminders_enabled: enabled, reminder_time: time }, {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Horário do lembrete atualizado."),
            onError: (e) => toastErrors(e, "Não foi possível alterar o horário."),
            onFinish: () => setSaving(false),
        });
    };

    const sendNow = () => {
        setSending(true);
        router.post(route("real-estate.process.send-reminder", { id: process.id }), {}, {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Lembrete enviado ao proprietário."),
            onError: (e) => toastErrors(e, "Não foi possível enviar o lembrete."),
            onFinish: () => setSending(false),
        });
    };

    const bandText = !r.enabled
        ? "Os lembretes automáticos estão desligados para este processo."
        : r.due && r.next_at_formatted
            ? <>O próximo lembrete está agendado para sair no dia <strong>{r.next_at_formatted}</strong> às <strong>{r.next_time_formatted}</strong> — e depois todos os dias à mesma hora enquanto a pendência for do proprietário.</>
            : process.is_completed ? "Processo fechado — sem lembretes." : "Sem lembrete agendado: a pendência não está do lado do proprietário.";

    return (
        <div className="bg-white rounded-2xl shadow-sm overflow-hidden">
            <div className="p-4 sm:p-6">
                <div className="flex items-center justify-between gap-3 mb-4">
                    <h3 className="text-primary font-extrabold text-lg sm:text-xl">Gestão de Lembretes</h3>
                    <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent-ink p-1" title={collapsed ? "Expandir" : "Recolher"}><FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} /></button>
                </div>
                {!collapsed && (
                    <>
                        <div className="flex items-center gap-3">
                            <FaExclamationTriangle className={`w-7 h-7 flex-shrink-0 ${r.due ? "text-accent-ink" : "text-neutral-600"}`} />
                            <div className={`flex-1 rounded-lg px-4 py-2.5 text-accent-foreground text-xs sm:text-sm ${r.due && r.enabled ? "bg-accent" : "bg-neutral-400"}`}>{bandText}</div>
                        </div>
                        {canManage && (
                            <div className="mt-4 flex flex-wrap items-center gap-3 text-sm">
                                <span className="text-neutral-800">Altera o horário do lembrete aqui:</span>
                                <input type="time" value={time} onChange={(e) => setTime(e.target.value)} className="rounded-lg bg-neutral-50 border-none text-sm px-3 py-1.5 focus:ring-2 focus:ring-accent" />
                                <label className="flex items-center gap-2 text-neutral-800 cursor-pointer"><input type="checkbox" checked={enabled} onChange={(e) => setEnabled(e.target.checked)} className="rounded-none text-accent-ink focus:ring-accent" />Lembretes ativos</label>
                                <button type="button" onClick={save} disabled={saving || (time === r.time && enabled === r.enabled)} className="text-sm font-bold text-accent-ink hover:underline disabled:opacity-40">{saving ? "A guardar…" : "Alterar horário"}</button>
                                <Button variant="primary" className="ml-auto" type="button" onClick={sendNow} disabled={sending || !process.owner.email || !r.owner_pending_items?.length} title={!process.owner.email ? "Indica o email do proprietário" : !r.owner_pending_items?.length ? "Não há nada do lado do proprietário para lembrar" : undefined}><FaPaperPlane />{sending ? "A enviar…" : "Dispara o email agora"}</Button>
                            </div>
                        )}
                    </>
                )}
            </div>
            {!collapsed && (
                <div className="border-t border-neutral-100 p-4 sm:p-6">
                    <h4 className="text-primary font-extrabold text-base sm:text-lg mb-3">Histórico de Lembretes</h4>
                    {r.history.length === 0 ? <p className="text-neutral-600 text-sm">Ainda não saiu nenhum lembrete.</p> : (
                        <div className="space-y-3 max-h-[320px] overflow-y-auto">
                            {r.history.map((h) => (
                                <div key={h.id}>
                                    <span className="block text-xs font-bold text-neutral-900 mb-1">{h.kind === "auto" ? "Automático" : `Manual · ${h.sent_by || "—"}`}</span>
                                    <div className="flex items-center gap-3">
                                        <div className="bg-accent text-black text-sm font-black w-10 h-10 rounded-2xl flex items-center justify-center flex-shrink-0">LF</div>
                                        <div className="flex-1 bg-neutral-50 rounded-2xl px-4 py-2.5 text-xs sm:text-sm text-neutral-800 min-w-0 truncate">{h.subject} · {h.recipient}</div>
                                        <span className="text-xs text-neutral-600 whitespace-nowrap">{h.sent_at_formatted}</span>
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}

/**
 * «As etapas avançam sozinhas até ao Marketing do Imóvel» (LF-100242), and at
 * two later events — offers sent to the owner, credit opened with us
 * (LF-100385). The server's `pending_reason` also says where it is manual.
 *
 * Diz em que pé está o automatismo, o que falta para o próximo salto, e dá o
 * interruptor — a saída de emergência. Recuar a etapa à mão desliga-o sozinho.
 */
function AutoAdvanceBand({ process, canManage }) {
    const auto = process.auto_advance || {};
    const [saving, setSaving] = useState(false);

    const toggle = () => {
        setSaving(true);
        router.patch(route("real-estate.process.update-auto-advance", { id: process.id }), { auto_advance_enabled: !auto.enabled }, {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, auto.enabled ? "Avanço automático desligado." : "Avanço automático ligado."),
            onError: (e) => toastErrors(e, "Não foi possível alterar o avanço automático."),
            onFinish: () => setSaving(false),
        });
    };

    if (process.is_completed) return null;

    return (
        <div className={`rounded-2xl border-l-8 px-5 py-4 ${auto.enabled ? "bg-blue-50 border-blue-500" : "bg-neutral-50 border-neutral-400"}`}>
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="min-w-0">
                    <p className="font-extrabold text-black flex items-center gap-2">
                        <FaCircle className={`w-3 h-3 ${auto.enabled ? "text-blue-500" : "text-neutral-600"}`} />
                        {auto.enabled ? "Avanço automático ligado" : "Avanço automático desligado"}
                    </p>
                    <p className="text-sm text-neutral-900 mt-1 ml-5">
                        {auto.enabled
                            ? (auto.pending_reason || "O processo avança sozinho assim que acontecer o passo seguinte.")
                            : "As etapas deste processo só mudam à mão. Ligar volta a pô-lo a avançar sozinho a cada passo que acontece."}
                    </p>
                </div>
                {canManage && (
                    <button type="button" onClick={toggle} disabled={saving} className="shrink-0 text-xs font-bold px-5 py-2 rounded-full bg-white text-primary shadow-sm hover:bg-neutral-50 disabled:opacity-50">
                        {saving ? "A guardar…" : auto.enabled ? "Desligar" : "Ligar"}
                    </button>
                )}
            </div>
        </div>
    );
}

function StageHistoryCard({ history }) {
    const [open, setOpen] = useState(false);
    if (!history?.length) return null;
    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm">
            <button type="button" onClick={() => setOpen((v) => !v)} className="w-full flex items-center justify-between gap-3">
                <h3 className="text-primary font-extrabold text-base sm:text-lg">Histórico de etapas <span className="text-neutral-600 text-sm font-normal">({history.length})</span></h3>
                <FaChevronDown className={`text-accent-ink transition-transform ${open ? "rotate-180" : ""}`} />
            </button>
            {open && (
                <ul className="mt-4 space-y-2 text-sm">
                    {history.map((h) => (
                        <li key={h.id} className="flex flex-wrap gap-x-3 gap-y-0.5 border-b border-neutral-50 pb-2 last:border-0">
                            <span className="text-neutral-600 whitespace-nowrap">{h.at_formatted}</span>
                            <span className="font-bold text-black">{h.from && h.from !== h.to ? `${h.from} → ${h.to}` : h.to}</span>
                            {/* LF-100242: o histórico diz se foi pessoa ou automatismo. */}
                            <span className={`text-xs font-bold uppercase tracking-wide px-2 py-0.5 rounded-full self-center ${h.automatic ? "bg-blue-100 text-blue-800" : "bg-neutral-50 text-neutral-700"}`}>{h.automatic ? "Automático" : "Manual"}</span>
                            <span className="text-neutral-700">{h.user || "—"}{h.description ? ` · ${h.description}` : ""}</span>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

/** LF-1771 — «Etapa N de 10» e a pendência, por cima dos separadores. */
function StageHeaderBand({ stage, stages, pendingSide }) {
    const p = stageProgress(stage, stages);
    const side = SIDES.find((s) => s.id === pendingSide);
    return (
        <div className="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1 rounded-2xl bg-white shadow-sm px-4 py-2.5 text-sm" data-testid="re-stage-band">
            <span className="font-bold text-black">{p.step ? `Etapa ${p.step} de ${p.total} · ${p.label}` : p.label}</span>
            {side && <span className="text-neutral-700">Pendência: <span className="font-bold text-black">{side.full}</span></span>}
        </div>
    );
}

/** LF-1771 — «O que falta»: quatro números, cada um leva ao seu separador. */
function PendingTiles({ tiles, onOpen }) {
    return (
        <section className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm" aria-labelledby="re-pending-title">
            <h3 id="re-pending-title" className="text-primary font-extrabold text-base sm:text-lg mb-4">O que falta</h3>
            <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
                {tiles.map((t) => {
                    const inner = (
                        <>
                            <span className={`block text-2xl font-black ${t.value > 0 ? "text-black" : "text-neutral-500"}`}>{t.value}</span>
                            <span className="block text-xs sm:text-sm text-neutral-700 mt-1">{t.label}</span>
                        </>
                    );
                    return t.tab ? (
                        <button key={t.id} type="button" onClick={() => onOpen(t.tab)} className="text-left rounded-2xl bg-neutral-50 hover:bg-secondary px-4 py-3 focus:outline-none focus-visible:ring-2 focus-visible:ring-accent" data-testid={`re-pending-${t.id}`}>{inner}</button>
                    ) : (
                        <div key={t.id} className="rounded-2xl bg-neutral-50 px-4 py-3" data-testid={`re-pending-${t.id}`}>{inner}</div>
                    );
                })}
            </div>
        </section>
    );
}

export default function Detail({ auth, process, permissions = {}, sideMenu = {}, constants = {}, teamWhatsApp = null }) {
    const [ask, askDialog] = useAskDialog();
    const { url } = usePage();
    const params = new URLSearchParams(url.split("?")[1] || "");
    const from = params.get("from");
    const filter = params.get("filter") ? decodeURIComponent(params.get("filter")) : null;

    const [menuOpen, setMenuOpen] = useState(false);
    const [selectedStage, setSelectedStage] = useState(process.stage);
    const [savingStage, setSavingStage] = useState(false);
    useEffect(() => setSelectedStage(process.stage), [process.stage]);

    const back = () => {
        if (from === "priority" && filter) return router.visit(route("real-estate.process.priority", { priority: filter }));
        if (from === "stage" && filter) return router.visit(route("real-estate.process.stage", { stage: encodeURIComponent(filter) }));
        if (from === "completed" && filter) return router.visit(route("real-estate.process.completed", { status: filter }));
        if (from === "consultant" && filter) return router.visit(route("real-estate.process.consultant", { userId: filter }));
        return router.visit(route("real-estate.processes"));
    };

    const saveStage = async () => {
        if (selectedStage === process.stage) return;
        if ((constants.completedStages || []).includes(selectedStage)
            && !(await ask({ title: `Fechar o processo como «${selectedStage}»?`, confirmLabel: "Fechar processo", tone: "danger" }))) return;
        // Entering the advertising stage publishes the house right away
        // (Ricardo, 25/09): say so before it happens, and warn — not block —
        // when the advertisement is still missing photos or text.
        const advertised = constants.advertisedStages || [];
        if (advertised.includes(selectedStage) && !advertised.includes(process.stage)) {
            const ad = process.advertising || {};
            // LF-100650: só se promete «voltar a publicar» quando foi este
            // processo que suspendeu o anúncio; o que a gestão desligou ou
            // rejeitou (ou outro processo suspendeu) não volta por aqui. A
            // frase de quem é vem do servidor, a mesma da recusa do «Voltar a
            // publicar» (RealEstateProcessController::resumeRefusal).
            const message = !ad.house_vetoed
                ? `Ao passar para «${selectedStage}», o imóvel fica visível no site público imediatamente.`
                : ad.house_veto_resumable
                    ? `Ao passar para «${selectedStage}», o imóvel NÃO vai aparecer no site: o anúncio foi suspenso neste processo. Podes voltar a publicá-lo depois, no bloco «Anúncio do Imóvel».`
                    : `Ao passar para «${selectedStage}», o imóvel NÃO vai aparecer no site. ${ad.house_veto_reason || "Só a gestão o pode voltar a ativar, em Gestão de Imóveis."}`;
            const warnings = [];
            if (!ad.house_vetoed && ad.photo_count === 0) warnings.push("• Atenção: o anúncio ainda não tem fotografias.");
            if (!ad.house_vetoed && !ad.has_listing_text) warnings.push("• Atenção: o anúncio ainda não tem texto.");
            if (!(await ask({ title: `Passar para «${selectedStage}»?`, message, warning: warnings.join("\n") || null, confirmLabel: "Continuar" }))) return;
        }

        // LF-100244 — a publicação é DERIVADA da etapa: mudar para CPCV,
        // Análise de Crédito ou Escriturado tira o imóvel do site público e,
        // com ele, as fotografias (que passam por uma rota que faz a mesma
        // pergunta). Não se avisa «vai sair do site» sobre um imóvel que já
        // não lá está — o aviso é derivado do estado de agora, não prometido.
        const exitWord = (constants.advertisingExitReasons || {})[selectedStage];
        // published_by_this_process, not published: when another process of the
        // same house is the one advertising it, this change takes nothing off the site.
        if (exitWord && process.advertising?.published_by_this_process) {
            // LF-100385 — with the credit already open with us, «CPCV» carries
            // straight on; say so before the click, not only in the toast.
            const carriesOn = selectedStage === "CPCV" && process.auto_advance?.enabled && process.auto_advance?.credit_handed_off
                ? "\n\nComo o processo de crédito já está aberto connosco, segue logo para «Processo em Análise de Crédito»."
                : "";
            const ok = await ask({
                title: `Mudar para «${selectedStage}»?`,
                message: `Ao mudar para «${selectedStage}», o imóvel passa a ${exitWord} e SAI do site público — deixa de aparecer em /imobiliario e as fotografias deixam de estar acessíveis a quem não tem o processo.${carriesOn}`,
                confirmLabel: "Continuar",
            });
            if (!ok) return;
        }

        setSavingStage(true);
        router.patch(route("real-estate.process.update-stage", { id: process.id }), { stage: selectedStage }, {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, `Etapa atualizada para «${selectedStage}».`),
            onError: (errors) => { setSelectedStage(process.stage); toastErrors(errors, "Não foi possível alterar a etapa."); },
            onFinish: () => setSavingStage(false),
        });
    };

    const setPendingSide = (value, msg) => router.patch(route("real-estate.process.update-pending-side", { id: process.id }), { pending_side: value }, {
        preserveScroll: true,
        onSuccess: (page) => toastFlash(page, msg),
        onError: (e) => toastErrors(e, "Não foi possível atualizar a pendência."),
    });

    const setPriority = (priority) => router.patch(route("real-estate.process.update-priority", { id: process.id }), { priority }, {
        preserveScroll: true,
        onSuccess: (page) => toastFlash(page, `Prioridade alterada para «${PRIORITY_META[priority].label}».`),
        onError: (e) => toastErrors(e, "Não foi possível alterar a prioridade."),
    });

    // The per-stage map is only a PREVIEW, for when a different stage is picked
    // in the stage card and not saved yet. For the current stage the server's
    // value is the truth: inside «Angariação do Imóvel» the side depends on the
    // contract request, which no per-stage map can know — measured, the card
    // said «Proprietário» while the server computed «C».
    const pendingSide = process.pending_side_manual || selectedStage === process.stage
        ? process.pending_side
        : (constants.stagePendingSideMap?.[selectedStage] ?? process.pending_side);
    const isCompletedStage = (constants.completedStages || []).includes(process.stage);
    const sideProps = {
        stages: sideMenu.stages, completed: sideMenu.completed, consultants: sideMenu.consultants, showConsultants: sideMenu.showConsultants,
        currentPriority: from === "priority" ? filter : null,
        currentStage: from === "priority" || from === "consultant" ? null : (isCompletedStage ? null : process.stage),
        currentCompleted: isCompletedStage ? Object.entries(constants.completedSlugs || {}).find(([, s]) => s === process.stage)?.[0] : null,
        currentConsultantId: from === "consultant" ? Number(filter) : null,
        onBack: back,
    };

    // LF-1771 — separadores (mesmo padrão do crédito, LF-100369 F6). Os painéis
    // ficam montados e só escondidos: formulários a meio e uploads continuam.
    const stages = constants.stages || [];
    const detailTabs = availableReDetailTabs(process, stages, { communications: !!teamWhatsApp });
    const detailTabsKey = detailTabs.join(",");
    const [activeTabRaw, setActiveTabRaw] = useState(() => (
        typeof window !== "undefined" ? tabFromSearch(window.location.search, detailTabs) : detailTabs[0]
    ));
    const activeTab = effectiveTab(activeTabRaw, detailTabs);
    const badges = tabBadges(process, stages);
    const tiles = summaryTiles(process, stages, detailTabs);

    // O separador vai para o URL (?tab=) sem visita Inertia: recarregar, o
    // «voltar» e o redirect-back dos formulários mantêm-no.
    useEffect(() => {
        if (typeof window === "undefined") return;
        const next = urlWithTab(window.location.href, activeTab, detailTabs);
        if (next === window.location.href) return;
        replaceUrlKeepingInertia(next, router);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [activeTab, detailTabsKey]);

    // A faixa RGPD/contrato do Resumo aponta para secções do Proprietário.
    useEffect(() => {
        const onFocus = (e) => {
            const tab = tabForOwnerSection(e.detail, detailTabs);
            if (tab) setActiveTabRaw(tab);
        };
        window.addEventListener(FOCUS_OWNER_SECTION, onFocus);
        return () => window.removeEventListener(FOCUS_OWNER_SECTION, onFocus);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [detailTabsKey]);

    const openTab = useCallback((tab) => {
        setActiveTabRaw(tab);
        if (typeof window !== "undefined") window.requestAnimationFrame?.(() => document.getElementById("re-detail-tabs")?.scrollIntoView({ behavior: "smooth", block: "start" }));
    }, []);

    return (
        <AuthenticatedLayout bgColor="bg-secondary" user={auth.user}>
            <Head title={`Processo N° ${process.number}`} />
            {askDialog}
            <div className="pt-6 sm:pt-8 md:pt-12 bg-secondary min-h-screen pb-16">
                <div className="flex flex-col lg:flex-row gap-6 lg:gap-8 px-2 sm:px-6 md:px-12 lg:px-6 xl:px-12">
                    <SideMenu {...sideProps} isMobileMenuOpen={menuOpen} setIsMobileMenuOpen={setMenuOpen} />

                    <div className="flex-1 min-w-0 space-y-6">
                        <section>
                            <div className="lg:hidden flex justify-between items-center mb-4">
                                <button onClick={back} className="flex items-center gap-2 text-primary font-bold hover:underline"><FaArrowLeft className="w-4 h-4" />Voltar</button>
                                <button onClick={() => setMenuOpen(true)} className="bg-white rounded-lg p-3 shadow-sm" aria-label="Abrir menu"><FaBars className="w-6 h-6 text-accent-ink" /></button>
                            </div>
                            <div className="flex items-center gap-3 flex-wrap">
                                <PriorityIcon priority={process.priority} size="md" />
                                <h1 className="text-2xl sm:text-3xl text-black"><span className="font-black">N°</span> <span className="font-normal">{process.number}</span></h1>
                                {isCompletedStage && <span className="text-xs font-bold uppercase px-3 py-1 rounded-full bg-black text-white">{process.stage}</span>}
                            </div>
                            <div className="mt-3 flex flex-wrap items-center gap-2">
                                <span className="bg-accent text-black text-sm font-bold px-4 py-1.5 rounded-full">Data de Emissão: {process.issued_at_formatted}</span>
                                {permissions.canEditPriority ? (
                                    <select value={process.priority} onChange={(e) => setPriority(e.target.value)} className="rounded-full border-none bg-white text-sm font-bold px-4 py-1.5 shadow-sm focus:ring-2 focus:ring-accent" aria-label="Prioridade">
                                        {PRIORITY_ORDER.map((p) => <option key={p} value={p}>Prioridade {PRIORITY_META[p].label}</option>)}
                                    </select>
                                ) : <span className="bg-white text-black text-sm font-bold px-4 py-1.5 rounded-full shadow-sm">Prioridade {PRIORITY_META[process.priority]?.label}</span>}
                                {process.contract?.complete && process.contract?.type_label && <span className="bg-white text-black text-sm font-bold px-4 py-1.5 rounded-full shadow-sm">Contrato {process.contract.type_label}</span>}
                            </div>
                            <StageHeaderBand stage={process.stage} stages={constants.stages || []} pendingSide={process.pending_side} />
                        </section>

                        {/* LF-1771 — separadores. Os painéis inativos ficam MONTADOS
                            (forceMount) e só escondidos: formulários a meio, uploads e o
                            polling continuam. O ativo vai para o URL (?tab=). Um separador
                            sem conteúdo ainda não aparece (André 18/11). */}
                        <Tabs value={activeTab} onValueChange={setActiveTabRaw}>
                            {/* Abaixo de 1440 a barra desliza na horizontal; no telemóvel
                                fica colada ao topo ao fazer scroll. */}
                            <div id="re-detail-tabs" className="-mx-2 px-2 overflow-x-auto scroll-mt-4 max-lg:sticky max-lg:top-0 max-lg:z-20 max-lg:bg-secondary max-lg:py-2">
                                <TabsList aria-label="Secções do processo" className="w-max min-w-full sm:min-w-0 justify-start bg-white shadow-sm">
                                    {RE_DETAIL_TABS.filter((t) => detailTabs.includes(t.id)).map((t) => (
                                        <TabsTrigger key={t.id} value={t.id} className="px-4 gap-2 hover:text-neutral-900 data-[state=active]:bg-neutral-800 data-[state=active]:text-white" data-testid={`re-tab-${t.id}`}>
                                            {t.label}
                                            {badges[t.id] > 0 && (
                                                <span className="inline-flex items-center justify-center min-w-5 h-5 px-1.5 rounded-full bg-accent text-accent-foreground text-xs font-bold" aria-label={`${badges[t.id]} por tratar`}>{badges[t.id]}</span>
                                            )}
                                        </TabsTrigger>
                                    ))}
                                </TabsList>
                            </div>

                            {/* Resumo — o que estava no topo da página + «O que falta». */}
                            <TabsContent value="resumo" forceMount className="mt-6 space-y-6 data-[state=inactive]:hidden">
                                <section className="flex flex-col sm:flex-row gap-4">
                                    <ContactCard
                                        title="Superior Hierárquico"
                                        person={process.supervisor}
                                        emptyText="Sem superior hierárquico definido."
                                        extraPeople={[
                                            process.supervisor?.team_director && { label: "DE", ...process.supervisor.team_director },
                                            process.supervisor?.district_director && { label: "DDJ", ...process.supervisor.district_director },
                                        ].filter(Boolean)}
                                    />
                                    <ContactCard title="Consultor Responsável" person={process.consultant} emptyText="Sem consultor associado." />
                                </section>

                                <StatusBand rgpd={process.rgpd} contract={process.contract} ownerName={process.owner.name} canSendRgpd={permissions.canSendRgpd} canManageContract={permissions.canManageContract} />

                                <PendingTiles tiles={tiles} onOpen={openTab} />

                                <section className="grid grid-cols-1 xl:grid-cols-[minmax(0,2fr)_minmax(0,3fr)] gap-6 items-stretch">
                                    <PendingSideCard pendingSide={pendingSide} isManual={process.pending_side_manual} canEdit={permissions.canEditPendingSide} onSelect={(s) => setPendingSide(s, "Pendência definida manualmente.")} onAuto={() => setPendingSide("Auto", "Pendência automática (segue a etapa).")} />
                                    <StageCard constants={constants} currentStage={process.stage} selected={selectedStage} onSelect={setSelectedStage} onSave={saveStage} saving={savingStage} canEdit={permissions.canEditStage} canClose={permissions.canClose} gateBlockReason={process.gate_block_reason} />
                                </section>

                                <AutoAdvanceBand process={process} canManage={permissions.canManageAutoAdvance} />
                            </TabsContent>

                            {/* Proprietário — detalhes, RGPD, contrato de angariação e documentos dos intervenientes. */}
                            <TabsContent value="proprietario" forceMount className="mt-6 space-y-6 data-[state=inactive]:hidden">
                                <OwnerCard process={process} permissions={permissions} constants={constants} />
                                {/* LF-1482 — documentos dos intervenientes (CC, Ficha BCFT). */}
                                <ClientDocumentsCard process={process} canManage={permissions.canManageClientDocuments} />
                            </TabsContent>

                            {/* Imóvel — detalhes, fotografias e documentos do imóvel. */}
                            <TabsContent value="imovel" forceMount className="mt-6 space-y-6 data-[state=inactive]:hidden">
                                <HouseCard process={process} permissions={permissions} />
                                <PropertyDocumentsCard process={process} canManage={permissions.canManagePropertyDocuments} stages={constants.stages} />
                            </TabsContent>

                            {detailTabs.includes("marketing") && (
                                <TabsContent value="marketing" forceMount className="mt-6 space-y-6 data-[state=inactive]:hidden">
                                    <MarketingCard process={process} canManage={permissions.canManageMarketing} stages={constants.stages} />
                                    {/* LF-100243 — a etapa «Anúncio do Imóvel» e o que vive nela. */}
                                    <AdvertisingCard process={process} constants={constants} canManage={permissions.canManageMarketing} />
                                    <CampaignsCard process={process} constants={constants} canManage={permissions.canManageCampaigns} />
                                    <FlyersCard process={process} constants={constants} canManage={permissions.canManageFlyers} />
                                    {/* LF-100460 — publicações para redes sociais (imagem no tamanho da rede + legenda). */}
                                    <SocialPostsCard process={process} constants={constants} canManage={permissions.canManageSocialPosts} />
                                </TabsContent>
                            )}

                            {detailTabs.includes("propostas") && (
                                <TabsContent value="propostas" forceMount className="mt-6 space-y-6 data-[state=inactive]:hidden">
                                    {/* LF-100244 — propostas, CPCV e a ligação à análise de crédito. */}
                                    <OffersCard process={process} constants={constants} canManage={permissions.canManageOffers} />
                                    <CpcvCard process={process} constants={constants} canManage={permissions.canManageCpcv} />
                                    <CreditAnalysisCard process={process} constants={constants} canManage={permissions.canManageCredit} />
                                </TabsContent>
                            )}

                            {detailTabs.includes("comunicacoes") && (
                                <TabsContent value="comunicacoes" forceMount className="mt-6 space-y-6 data-[state=inactive]:hidden">
                                    {/* LF-100389 — conversa WhatsApp da equipa de Imobiliário (flag; fase 1 sem envio).
                                        Email e Zoom chegam com o LF-1772. */}
                                    <TeamWhatsAppPanel panel={teamWhatsApp} userId={auth?.user?.id} className="" />
                                </TabsContent>
                            )}

                            <TabsContent value="notas" forceMount className="mt-6 space-y-6 data-[state=inactive]:hidden">
                                <NotesCard process={process} canAdd={permissions.canAddNote} />
                                <RemindersCard process={process} canManage={permissions.canManageReminders} />
                                <StageHistoryCard history={process.stage_history} />
                            </TabsContent>
                        </Tabs>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

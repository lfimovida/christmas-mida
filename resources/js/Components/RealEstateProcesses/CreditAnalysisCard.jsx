import { useEffect, useRef, useState } from "react";
import { router } from "@inertiajs/react";
import { FaChevronDown, FaExclamationTriangle, FaExternalLinkAlt, FaFilePdf, FaUserTie } from "react-icons/fa";
import { handleToast, toastFlash } from "@/Components/toast";
import { useAskDialog } from "@/Components/AskDialog";
import FileInput from "@/Components/FileInput";
import { formatEuros, hasReachedStage } from "@/lib/realEstateProcess";

/**
 * «Processo em Análise de Crédito» — LF-100244 (ecrãs 55 e 56 do XD).
 *
 * Resposta da Margarida (09/09, Q7): ao entrar nesta etapa mostra-se o que um
 * consultor vê numa análise de crédito, e **o trabalho passa para a Gestora de
 * Crédito**, como se abrisse um processo de crédito novo.
 *
 * Duas vias, os dois ecrãs:
 *  - **dentro da empresa**: abre-se um processo no módulo de Financiamentos e
 *    este cartão passa a mostrar o estado **ao vivo** dele. Não há cópia do
 *    funil do crédito aqui — há a ligação.
 *  - **fora da empresa**: o comprador traz o crédito aprovado do banco dele, e
 *    o que entra é o documento.
 *
 * O «Aceder aqui» só aparece a quem o módulo de Financiamentos deixa entrar
 * (`can_open_module`). A um Agente Imobiliário, que hoje não entra lá, mostra-se
 * o resumo e diz-se com quem falar — um botão que dava 404 seria o «Ver» sem
 * destino da F3 outra vez.
 */
const toastErrors = (errors, fallback) => handleToast({ message: Object.values(errors || {})[0] || fallback, type: "error" });
const eur = (v) => formatEuros(v);

export default function CreditAnalysisCard({ process, constants = {}, canManage }) {
    const [ask, askDialog] = useAskDialog();
    const credit = process.credit || {};
    // Collapsed until the process reaches «Processo em Análise de Crédito»,
    // like the F2–F4 cards; a chosen route or an opened credit process opens it
    // earlier so no work is hidden.
    const reached = hasReachedStage(process.stage, "Processo em Análise de Crédito", constants.stages || [])
        || !!credit.mode || !!credit.proposal;
    const [collapsed, setCollapsed] = useState(!reached);
    useEffect(() => { if (reached) setCollapsed(false); }, [reached]);
    const [busy, setBusy] = useState(false);
    const [capital, setCapital] = useState("");

    const setMode = (mode) => {
        setBusy(true);
        router.patch(route("real-estate.process.update-credit-mode", { id: process.id }), { credit_mode: mode || null }, {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Via da análise de crédito atualizada."),
            onError: (e) => toastErrors(e, "Não foi possível mudar a via."),
            onFinish: () => setBusy(false),
        });
    };

    const openAnalysis = async () => {
        if (!(await ask({ title: "Abrir o processo de crédito e entregá-lo à Gestora de Crédito?", message: "É criado um processo novo no módulo de Financiamentos, em nome do comprador.", confirmLabel: "Abrir processo de crédito" }))) return;
        setBusy(true);
        router.post(route("real-estate.process.open-credit-analysis", { id: process.id }), capital ? { requested_capital: capital } : {}, {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Processo de crédito aberto."),
            onError: (e) => toastErrors(e, "Não foi possível abrir o processo de crédito."),
            onFinish: () => setBusy(false),
        });
    };

    // The file's name shows only while it is being sent: after a failed upload
    // the input is empty again, so nothing looks attached that was not saved.
    const [sendingFile, setSendingFile] = useState(null);
    const fileRef = useRef(null);
    const uploadApproval = (file) => {
        if (!file) return;
        setSendingFile(file);
        setBusy(true);
        router.post(route("real-estate.process.upload-credit-approval", { id: process.id }), { file }, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Documento registado."),
            onError: (e) => toastErrors(e, "Não foi possível carregar o documento."),
            onFinish: () => {
                setBusy(false);
                setSendingFile(null);
                if (fileRef.current) fileRef.current.value = "";
            },
        });
    };

    const proposal = credit.proposal;

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm">
            {askDialog}
            <div className="flex items-center justify-between gap-3 mb-4">
                <h3 className="text-primary font-extrabold text-lg sm:text-xl">Análise de Crédito</h3>
                <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent p-1" title={collapsed ? "Expandir" : "Recolher"}>
                    <FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} />
                </button>
            </div>

            {!collapsed && (
                <div className="space-y-5">
                    {/* Opening the credit process does not move this process's stage — say so instead of "not there yet".
                        LF-100416: the sentence comes from the server (the same rule as the stage card's hint), so
                        before «CPCV» it says «CPCV», and past the credit stage it says nothing. */}
                    {!credit.is_at_stage && (credit.proposal ? credit.open_hint : true) && (
                        <p className="text-sm text-neutral-700">
                            {credit.proposal
                                ? credit.open_hint
                                : <>Este cartão é a etapa «{credit.stage}». O processo ainda não lá está — podes preparar a via na mesma.</>}
                        </p>
                    )}

                    {/* ---------------------------------------- o comprador */}
                    {credit.deal ? (
                        <div className="rounded-2xl bg-neutral-50 px-4 py-3">
                            <p className="text-sm text-neutral-900">
                                Comprador: <span className="font-bold">{credit.deal.buyer_name}</span> · proposta de <span className="font-bold">{credit.deal.amount_formatted}</span>
                                {/* Mesma razão do CpcvCard: o `accepted` fica onde estava
                                    quando se recusa, por isso quem manda é o estado. */}
                                {credit.deal.is_live === false
                                    ? ` (${(credit.deal.status_label || "").toLowerCase()})`
                                    : credit.deal.accepted ? " (aceite)" : " (escolhida, ainda não aceite)"}.
                            </p>
                            {/* Sem pronome, de propósito: a plataforma não sabe o género
                                do comprador — não há campo, e um nome não o determina.
                                A frase fala da PROPOSTA, que é o que nós sabemos. */}
                            <p className="text-xs text-neutral-600 mt-1">
                                {credit.deal.wants_our_credit === null || credit.deal.wants_our_credit === undefined
                                    ? "A proposta não indica se o crédito é para tratar connosco."
                                    : credit.deal.wants_our_credit
                                        ? "A proposta indica que o crédito é para tratar connosco."
                                        : "A proposta indica que o crédito NÃO é para tratar connosco."}
                            </p>
                            {credit.deal.pinned_by_credit && !credit.deal.is_live && (
                                <p className="mt-2 text-sm text-red-700 flex items-start gap-2">
                                    <FaExclamationTriangle className="w-3 h-3 mt-1 flex-shrink-0" />
                                    {/* One span: bare text + <strong> as direct flex children became three columns. */}
                                    <span>Esta proposta está <strong>{(credit.deal.status_label || "").toLowerCase()}</strong> — mas o processo de crédito foi aberto em nome deste comprador e continua aberto. Fala com a Gestora de Crédito.</span>
                                </p>
                            )}
                        </div>
                    ) : (
                        <p className="text-sm text-amber-700 bg-amber-50 rounded-lg px-3 py-2 flex items-start gap-2">
                            <FaExclamationTriangle className="w-3 h-3 mt-1 flex-shrink-0" />
                            Ainda não há proposta aceite nem escolhida pelo proprietário. A análise de crédito é sobre o comprador de uma proposta.
                        </p>
                    )}

                    {/* ------------------------------------------- a via */}
                    <div>
                        <p className="font-extrabold text-primary text-sm sm:text-base mb-2">O crédito é tratado onde?</p>
                        <div className="flex flex-col sm:flex-row gap-2">
                            {(credit.modes || []).map((mode) => (
                                <button
                                    key={mode}
                                    type="button"
                                    onClick={() => canManage && setMode(credit.mode === mode ? null : mode)}
                                    disabled={!canManage || busy}
                                    className={`w-full sm:w-auto px-5 py-2.5 rounded-full text-sm font-bold transition ${
                                        credit.mode === mode ? "bg-accent text-white" : "bg-neutral-50 text-primary hover:bg-neutral-100"
                                    } ${!canManage ? "cursor-default opacity-80" : ""}`}
                                >
                                    {credit.mode_labels?.[mode] || mode}
                                </button>
                            ))}
                        </div>
                    </div>

                    {/* ------------------------- dentro da empresa (ecrã 56) */}
                    {credit.mode === "interna" && (
                        <div className="rounded-2xl bg-neutral-50 p-4">
                            {proposal ? (
                                <>
                                    <p className="font-extrabold text-primary text-sm sm:text-base">Processo de crédito {proposal.number}</p>
                                    <div className="mt-3 grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-2 text-sm">
                                        <Row label="Etapa" value={proposal.stage} />
                                        <Row label="Pendência" value={proposal.pending_side} />
                                        <Row label="Capital pedido" value={eur(proposal.requested_capital)} />
                                        <Row label="Aberto em" value={proposal.created_at_formatted} />
                                        <Row label="Última alteração" value={proposal.last_change_formatted} />
                                    </div>

                                    <div className="mt-4 rounded-2xl bg-white px-4 py-3">
                                        <p className="text-sm font-bold text-primary flex items-center gap-2"><FaUserTie className="w-3 h-3" />Gestora de Crédito</p>
                                        {proposal.credit_manager ? (
                                            <>
                                                <p className="text-sm text-neutral-900 mt-1">{proposal.credit_manager}</p>
                                                <p className="text-xs text-neutral-600 break-all">{[proposal.credit_manager_phone, proposal.credit_manager_email].filter(Boolean).join(" · ") || "—"}</p>
                                            </>
                                        ) : (
                                            <p className="text-sm text-amber-800 mt-1">Ainda por atribuir — o processo está na fila de triagem das Gestoras.</p>
                                        )}
                                    </div>

                                    <p className="text-xs text-neutral-600 mt-3">
                                        Estes dados são lidos do processo de crédito no momento em que abres este ecrã — não são uma cópia guardada aqui.
                                    </p>

                                    {/* O link só aparece a quem consegue mesmo entrar. */}
                                    {credit.can_open_module ? (
                                        <a href={proposal.detail_url} className="mt-4 w-full sm:w-auto inline-flex items-center justify-center gap-2 bg-accent text-accent-foreground px-6 py-2.5 rounded-full text-sm font-bold hover:bg-accent-hover">
                                            <FaExternalLinkAlt className="w-3 h-3" />Aceder aqui
                                        </a>
                                    ) : (
                                        <p className="mt-4 text-sm text-neutral-800 bg-white rounded-2xl px-4 py-3">
                                            Não tens acesso ao módulo de Financiamentos, por isso não há link a abrir daqui. Para falar da análise, contacta
                                            {proposal.credit_manager ? <> a Gestora de Crédito, <strong>{proposal.credit_manager}</strong></> : " a equipa de crédito"}.
                                        </p>
                                    )}

                                    {credit.handoff_at_formatted && (
                                        <p className="text-xs text-neutral-600 mt-3">Entregue à Gestora de Crédito em {credit.handoff_at_formatted}{credit.handoff_by ? ` por ${credit.handoff_by}` : ""}.</p>
                                    )}
                                </>
                            ) : (
                                <>
                                    <p className="font-extrabold text-primary text-sm sm:text-base">Entregar à Gestora de Crédito</p>
                                    <p className="text-sm text-neutral-800 mt-1">
                                        Abre um processo de crédito em nome do comprador, no módulo de Financiamentos, e entrega-o à Gestora de Crédito pelas regras habituais. A análise é feita lá; aqui ficas a ver o estado.
                                    </p>
                                    <div className="mt-3 max-w-xs">
                                        <label className="mb-1 block text-xs font-bold text-neutral-800">Capital a financiar (€) — opcional</label>
                                        <input
                                            type="number" min="1" step="0.01" inputMode="decimal"
                                            value={capital} onChange={(e) => setCapital(e.target.value)}
                                            placeholder={credit.deal ? String(credit.deal.amount) : ""}
                                            className="w-full rounded-2xl border-0 bg-white px-4 py-2.5 text-sm focus:ring-2 focus:ring-accent"
                                        />
                                        <p className="text-xs text-neutral-600 mt-1">Em branco, entra o valor da proposta. A Gestora acerta depois.</p>
                                    </div>
                                    <button type="button" onClick={openAnalysis} disabled={busy || !credit.deal || !canManage} className="mt-4 w-full sm:w-auto bg-accent text-accent-foreground px-6 py-2.5 rounded-full text-sm font-bold hover:bg-accent-hover disabled:opacity-40">
                                        {busy ? "A abrir…" : "Abrir processo de crédito"}
                                    </button>
                                </>
                            )}
                        </div>
                    )}

                    {/* --------------------------- fora da empresa (ecrã 55) */}
                    {credit.mode === "externa" && (
                        <div className="rounded-2xl bg-neutral-50 p-4">
                            <p className="font-extrabold text-primary text-sm sm:text-base">Carregamento de Crédito Aprovado</p>
                            <p className="text-sm text-neutral-800 mt-1">O comprador trata do crédito fora da L&amp;F. O que precisamos é da aprovação.</p>

                            {credit.approval_document ? (
                                <div className="mt-3 flex flex-col sm:flex-row sm:items-center gap-3">
                                    <FaFilePdf className="w-6 h-6 text-accent flex-shrink-0" />
                                    <div className="min-w-0 flex-1">
                                        <a href={credit.approval_document.url} target="_blank" rel="noopener noreferrer" className="text-sm font-bold text-primary hover:underline break-all">{credit.approval_document.name}</a>
                                        <p className="text-xs text-neutral-600">Registado em {credit.approval_document.registered_at_formatted}.</p>
                                    </div>
                                </div>
                            ) : (
                                <p className="text-sm text-neutral-700 mt-2">Ainda não há documento de crédito aprovado.</p>
                            )}

                            {canManage && (
                                <div className="mt-4">
                                    <label className="block text-xs font-bold text-neutral-800 mb-1">Carregar o documento</label>
                                    <FileInput
                                        ref={fileRef}
                                        file={sendingFile}
                                        accept={(credit.accepted_formats || "pdf,jpg,jpeg,png").split(",").map((f) => `.${f.trim()}`).join(",")}
                                        onChange={(e) => uploadApproval(e.target.files?.[0])}
                                        disabled={busy}
                                    />
                                    <p className="text-xs text-neutral-600 mt-1">PDF ou fotografia. Fica no disco privado.</p>
                                </div>
                            )}
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}

function Row({ label, value }) {
    return (
        <div className="flex flex-wrap items-baseline gap-2">
            <span className="text-xs font-bold text-neutral-600 uppercase tracking-wide">{label}</span>
            <span className="text-sm text-neutral-900 break-words">{value || "—"}</span>
        </div>
    );
}

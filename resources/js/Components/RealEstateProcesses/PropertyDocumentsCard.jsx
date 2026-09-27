import { useRef, useState, useEffect } from "react";
import { router } from "@inertiajs/react";
import { FaCheck, FaChevronDown, FaExclamationTriangle, FaFileAlt, FaInbox, FaLock, FaPaperPlane, FaSpinner, FaTimes, FaTrash, FaUndo } from "react-icons/fa";
import { handleToast, toastFlash } from "@/Components/toast";
import { useAskDialog } from "@/Components/AskDialog";
import { hasReachedStage } from "@/lib/realEstateProcess";

/**
 * «Requisição de Documentos do Imóvel» (LF-100242, LF-100383).
 *
 * The same flow as the credit documents (Ricardo, 28/09/2026): each row lists
 * every file sent for it — the team's (counts straight away, out of the round)
 * and the owner's. The owner's submitted files are validated by selection
 * («Aprovar seleção» / «Rejeitar seleção», a note per document), and one
 * button closes the round: «Devolver ao proprietário» (one email with every
 * note) or «Concluir e aprovar» — the only thing that moves the process to
 * «Marketing do Imóvel».
 *
 * A lista vem da base (property_required_documents), não daqui — editá-la é um
 * clique em Admin → Documentos Exigidos.
 */
const STATUS = {
    approved: { label: "Aprovado", cls: "bg-green-100 text-green-800" },
    pending: { label: "Por validar", cls: "bg-amber-100 text-amber-800" },
    rejected: { label: "Rejeitado", cls: "bg-red-100 text-red-700" },
};

/**
 * What removing a file does, said in the confirmation before it happens
 * (Ricardo, 28/09/2026) — the same rules the server applies in
 * deletePropertyDocument: the only approved file of a required document puts
 * it back to missing and reopens a concluded round; the stage never moves back.
 */
export function removalWarning(item, file, { approvedRound = false, stage = "" } = {}) {
    const lines = [`Remover «${file.name}» de «${item.title}»?`];
    const approvedFiles = (item.files || []).filter((f) => f.status === "approved");
    const lastApproved = file.status === "approved" && approvedFiles.length === 1;

    if (lastApproved && item.is_required) {
        lines.push(`«${item.title}» volta a ficar em falta.`);
        if (approvedRound) {
            lines.push("Os documentos deixam de estar concluídos: vais ter de voltar a «Concluir e aprovar».");
        }
        if (stage && stage !== "Requisição de Documentos do Imóvel") {
            lines.push("O processo não recua de etapa.");
        }
    } else if (lastApproved) {
        lines.push(`«${item.title}» fica sem ficheiro aprovado (é opcional).`);
    } else if (file.status === "approved") {
        lines.push(`«${item.title}» continua aceite pelo outro ficheiro aprovado.`);
    } else if (!file.staff_upload) {
        lines.push(file.status === "rejected"
            ? "É um ficheiro rejeitado do proprietário. Ele não é avisado de que o removeste."
            : "O proprietário enviou-o e está por validar. Ele não é avisado de que o removeste.");
    }

    lines.push("O ficheiro é apagado e não pode ser recuperado.");
    return lines.join("\n\n");
}

const toastError = (e, fallback) => handleToast({ message: Object.values(e || {})[0] || fallback, type: "error" });

/** One file on a row, as the consultant sees it. */
function FileLine({ file, canManage, selectable, checked, onToggle, onRemove, onInvalidate, busy }) {
    const status = STATUS[file.status] || STATUS.pending;

    return (
        <li className="flex flex-col sm:flex-row sm:items-center gap-2 sm:gap-3 rounded-lg bg-gray-50 px-3 py-2">
            <div className="flex items-start gap-2 min-w-0 flex-1">
                {selectable ? (
                    <input type="checkbox" checked={checked} onChange={onToggle} className="mt-0.5 w-4 h-4 rounded text-accent focus:ring-accent flex-shrink-0" aria-label={`Selecionar ${file.name}`} />
                ) : (
                    <span className="w-4 flex-shrink-0" />
                )}
                <div className="min-w-0">
                    <p className="text-xs text-black break-all">
                        <a href={file.url} target="_blank" rel="noopener noreferrer" className="font-bold hover:underline">{file.name}</a>
                    </p>
                    <p className="text-[11px] text-gray-500 mt-0.5">
                        {file.staff_upload ? `Equipa${file.uploaded_by ? ` · ${file.uploaded_by}` : ""}` : "Proprietário"} · {file.uploaded_at_formatted}
                    </p>
                    {file.status === "rejected" && file.note && <p className="text-[11px] text-red-700 mt-0.5">Motivo: {file.note}</p>}
                </div>
            </div>
            <div className="flex items-center gap-2 pl-6 sm:pl-0 flex-shrink-0">
                <span className={`text-[10px] font-bold uppercase tracking-wide px-2 py-0.5 rounded-full ${status.cls}`}>{status.label}</span>
                {canManage && onInvalidate && (
                    <button type="button" onClick={onInvalidate} disabled={busy} className="text-[11px] font-bold text-red-700 px-3 py-1 rounded-full bg-red-50 hover:bg-red-100 disabled:opacity-50 inline-flex items-center gap-1">
                        <FaUndo className="w-2.5 h-2.5" />Invalidar
                    </button>
                )}
                {canManage && (
                    <button type="button" onClick={onRemove} disabled={busy} className="text-gray-400 hover:text-red-600 p-1 disabled:opacity-50" title="Remover ficheiro" aria-label={`Remover ${file.name}`}>
                        <FaTrash className="w-3.5 h-3.5" />
                    </button>
                )}
            </div>
        </li>
    );
}

/**
 * Why «Concluir e aprovar» is off even with everything validated: the round
 * only closes from «Requisição de Documentos do Imóvel» on, after the owner
 * was sent the link (Ricardo, 28/09/2026) — staff may still upload ahead.
 * Null when the server allows concluding (`can_conclude`).
 */
export function concludeBlockedReason(round, reachedDocumentsStage) {
    if (round.can_conclude !== false) return null;
    return reachedDocumentsStage
        ? "O pedido ao proprietário ainda não saiu — envia-o («Reenviar pedido de documentos») antes de concluir."
        : "Podes adiantar documentos. O pedido ao proprietário sai quando o processo chegar a «Requisição de Documentos do Imóvel», e só aí se concluem.";
}

export default function PropertyDocumentsCard({ process, canManage, stages = [] }) {
    const [ask, askDialog] = useAskDialog();
    const items = process.property_documents || [];
    // Starts collapsed until the process reaches «Requisição de Documentos do Imóvel» — the stage this
    // block belongs to — and opens by itself when it does. Collapsed, not
    // hidden: the title stays, so the whole route is visible, and one click
    // opens it early for anyone who wants to get ahead.
    const reached = hasReachedStage(process.stage, "Requisição de Documentos do Imóvel", stages);
    const [collapsed, setCollapsed] = useState(!reached);
    // Actions on this page do not remount it, so the initial state above is
    // not recomputed when the process moves on. This opens the block at the
    // moment the stage is reached; it only ever opens, never closes.
    useEffect(() => { if (reached) setCollapsed(false); }, [reached]);
    const [busy, setBusy] = useState(false);
    const [uploadingRow, setUploadingRow] = useState(null);
    const inputs = useRef({});
    const [selected, setSelected] = useState([]);
    // «Rejeitar seleção»: one note per document, and «aplicar a todos».
    const [rejectOpen, setRejectOpen] = useState(false);
    const [notes, setNotes] = useState({});
    const [allNote, setAllNote] = useState("");
    // «Invalidar»: the approved owner file and the note he will read.
    const [invalidating, setInvalidating] = useState(null);
    const [invalidateNote, setInvalidateNote] = useState("");
    const [requesting, setRequesting] = useState(false);

    if (items.length === 0) {
        return (
            <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below">
                <h3 className="text-primary font-extrabold text-lg sm:text-xl">Documentos do Imóvel</h3>
                <p className="text-gray-500 text-sm mt-2">
                    Ainda não há checklist de documentos definida para este tipo de imóvel. Define-a em
                    Administração &rsaquo; Documentos Exigidos.
                </p>
            </div>
        );
    }

    const round = process.property_documents_round || {};
    const docsRequest = process.property_documents_request;
    const inDocumentsStage = process.stage === "Requisição de Documentos do Imóvel";
    const awaitingReview = process.property_documents_awaiting_review ?? 0;
    const missing = process.property_documents_missing ?? 0;
    const approvedRound = !!round.approved;
    // Linhas que a lista atual já não pede mas o proprietário entregou. Ficam
    // visíveis e descarregáveis, fora da contagem (M1).
    const current = items.filter((i) => i.applies_now !== false);
    const delivered = items.filter((i) => i.applies_now === false);
    // The owner's drafts are his until he presses «Submeter» — the consultant
    // does not see them (as in credit).
    const visibleFiles = (item) => (item.files || []).filter((f) => f.staff_upload || f.submitted);
    const isSelectable = (f) => !f.staff_upload && f.submitted && f.status === "pending";
    const selectableIds = new Set(current.flatMap((i) => visibleFiles(i).filter(isSelectable).map((f) => f.id)));
    const picked = selected.filter((id) => selectableIds.has(id));
    const pickedFiles = current.flatMap((i) => visibleFiles(i).filter((f) => picked.includes(f.id)).map((f) => ({ ...f, rowTitle: i.title })));

    const toggle = (id) => setSelected((s) => (s.includes(id) ? s.filter((x) => x !== id) : [...s, id]));

    const send = (method, routeName, params, payload, fallback, onOk) => {
        setBusy(true);
        router[method](route(routeName, params), payload, {
            preserveScroll: true,
            onSuccess: (page) => { toastFlash(page, "Guardado."); onOk?.(); },
            onError: (e) => toastError(e, fallback),
            onFinish: () => setBusy(false),
        });
    };

    const upload = (itemId, file) => {
        if (!file) return;
        setUploadingRow(itemId);
        router.post(
            route("real-estate.process.upload-property-document", { id: process.id }),
            { property_required_document_id: itemId, file },
            {
                preserveScroll: true,
                forceFormData: true,
                onSuccess: (page) => toastFlash(page, "Documento carregado."),
                onError: (e) => toastError(e, "Não foi possível carregar o documento."),
                onFinish: () => {
                    setUploadingRow(null);
                    if (inputs.current[itemId]) inputs.current[itemId].value = "";
                },
            }
        );
    };

    const remove = async (item, file) => {
        const [title, ...rest] = removalWarning(item, file, { approvedRound: !!round.approved, stage: process.stage }).split("\n\n");
        if (!(await ask({ title, message: rest.join("\n\n"), confirmLabel: "Remover ficheiro", tone: "danger" }))) return;
        setBusy(true);
        router.delete(route("real-estate.process.delete-property-document", { id: process.id, documentId: file.id }), {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Documento removido."),
            onError: (e) => toastError(e, "Não foi possível remover o documento."),
            onFinish: () => setBusy(false),
        });
    };

    const approveSelected = () => send("post", "real-estate.process.approve-property-documents", { id: process.id }, { document_ids: picked }, "Não foi possível aprovar.", () => setSelected([]));

    const openReject = () => { setNotes({}); setAllNote(""); setRejectOpen(true); };
    const noteFor = (id) => (notes[id] ?? "").trim() || allNote.trim();
    const rejectReady = pickedFiles.length > 0 && pickedFiles.every((f) => noteFor(f.id).length >= 3);
    const rejectSelected = () => send(
        "post",
        "real-estate.process.reject-property-documents",
        { id: process.id },
        { document_ids: picked, notes: Object.fromEntries(pickedFiles.map((f) => [f.id, noteFor(f.id)])) },
        "Não foi possível rejeitar.",
        () => { setRejectOpen(false); setSelected([]); }
    );

    const finalize = async () => {
        const question = round.ready === "approve"
            ? { title: "Concluir e aprovar os documentos do imóvel?", message: "O link do proprietário fecha e o processo segue para «Marketing do Imóvel».", confirmLabel: "Concluir e aprovar" }
            : { title: "Devolver os documentos ao proprietário?", message: "Recebe um email com o que tem de corrigir e o link volta a aceitar envios.", confirmLabel: "Devolver ao proprietário" };
        if (!(await ask(question))) return;
        send("post", "real-estate.process.finalize-property-documents", { id: process.id }, {}, "Não foi possível concluir.");
    };

    const invalidate = () => send(
        "post",
        "real-estate.process.invalidate-property-document",
        { id: process.id, documentId: invalidating.id },
        { note: invalidateNote },
        "Não foi possível invalidar.",
        () => { setInvalidating(null); setInvalidateNote(""); }
    );

    const resendRequest = () => {
        setRequesting(true);
        router.post(route("real-estate.process.request-property-documents", { id: process.id }), {}, {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Pedido de documentos enviado ao proprietário."),
            onError: (e) => toastError(e, "Não foi possível enviar o pedido."),
            onFinish: () => setRequesting(false),
        });
    };

    // Why the closing button is not available, said in the same words the
    // server refuses with.
    const canConclude = round.can_conclude !== false;
    const notReadyReason = concludeBlockedReason(round, reached) ?? (round.pending > 0
        ? (round.pending === 1 ? "Ainda há 1 documento por validar." : `Ainda há ${round.pending} documentos por validar.`)
        : round.missing_required > 0
            ? (round.missing_required === 1 ? "Falta 1 documento obrigatório." : `Faltam ${round.missing_required} documentos obrigatórios.`)
            : null);
    const readyToConclude = round.ready === "approve" && canConclude;

    const approvedCount = current.filter((i) => i.is_required && i.document).length;
    const requiredCount = current.filter((i) => i.is_required).length;

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below">
            {askDialog}
            <div className="flex items-center justify-between gap-3 mb-4">
                <div className="min-w-0">
                    <h3 className="text-primary font-extrabold text-lg sm:text-xl">
                        Documentos do Imóvel
                        <span className="ml-2 text-neutral-600 text-sm font-normal" title="Documentos obrigatórios com ficheiro aprovado">
                            ({approvedCount}/{requiredCount})
                        </span>
                    </h3>
                    {/* O cartão do Marketing fica logo a seguir e tem botões de
                        carregar parecidos, mas as fotografias do anúncio são
                        PÚBLICAS — por isso cada cartão diz onde o ficheiro vai parar. */}
                    <p className="text-xs font-bold text-green-700 mt-1 flex items-center gap-1.5">
                        <FaLock className="w-3 h-3" />
                        Privados — só quem tem acesso a este processo os consegue abrir.
                    </p>
                </div>
                <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent-ink p-1" title={collapsed ? "Expandir" : "Recolher"}>
                    <FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} />
                </button>
            </div>

            {!collapsed && (
                <>
                    {/* The round's state. For whoever can close it, the closing
                        block below says it (with the button) — not repeated here. */}
                    {(approvedRound || !canManage) && (
                        <div className={`rounded-xl px-4 py-2.5 mb-4 text-sm flex items-start gap-2 ${approvedRound ? "bg-green-50 text-green-800" : "bg-yellow-50 text-amber-800"}`}>
                            {approvedRound ? <FaCheck className="w-3.5 h-3.5 mt-0.5 flex-shrink-0" /> : <FaExclamationTriangle className="w-3.5 h-3.5 mt-0.5 flex-shrink-0" />}
                            <span>
                                {approvedRound
                                    ? `Documentos concluídos e aprovados${round.approved_at_formatted ? ` em ${round.approved_at_formatted}` : ""}.`
                                    : missing > 0
                                        ? `${missing === 1 ? "Falta 1 documento obrigatório" : `Faltam ${missing} documentos obrigatórios`} com ficheiro aprovado.`
                                        : "Todos os documentos obrigatórios têm ficheiro aprovado. Falta concluir."}
                            </span>
                        </div>
                    )}

                    {/* The owner's link: when it went out, and a way to send it
                        again (same token, so a link he already has keeps working). */}
                    {(inDocumentsStage || docsRequest) && (
                        <div className="rounded-xl px-4 py-2.5 mb-4 text-sm bg-gray-50 flex flex-col sm:flex-row sm:flex-wrap sm:items-center justify-between gap-3">
                            <span className="flex items-start gap-2 text-gray-700">
                                <FaPaperPlane className="w-3.5 h-3.5 mt-0.5 flex-shrink-0 text-accent-ink" />
                                <span>
                                    {docsRequest && (approvedRound || !inDocumentsStage)
                                        ? `Documentos pedidos ao proprietário por link em ${docsRequest.sent_at_formatted || "—"}. Pedido concluído — o link já não aceita envios.`
                                        : !docsRequest
                                            ? "O pedido de documentos ainda não foi enviado ao proprietário."
                                            : docsRequest.email_failed
                                                ? "O pedido de documentos não chegou a sair — confirma o email do proprietário e reenvia."
                                                : `Pedido de documentos enviado ao proprietário em ${docsRequest.sent_at_formatted}. Ele envia-os pelo link e tu validas.`}
                                </span>
                            </span>
                            {canManage && inDocumentsStage && !approvedRound && (
                                <button type="button" onClick={resendRequest} disabled={requesting} className="w-full sm:w-auto text-xs font-bold text-accent-ink px-4 py-1.5 rounded-full bg-accent/10 hover:bg-accent/20 disabled:opacity-50 inline-flex items-center justify-center gap-2">
                                    {requesting && <FaSpinner className="animate-spin w-3 h-3" />}
                                    {docsRequest && !docsRequest.email_failed ? "Reenviar pedido de documentos" : "Enviar pedido de documentos"}
                                </button>
                            )}
                        </div>
                    )}

                    {/* Turned down and not sent back yet: the owner knows nothing
                        until «Devolver». On top, not only at the bottom of the
                        list, so it is not forgotten (Ricardo, 28/09/2026). */}
                    {canManage && !approvedRound && round.ready === "return" && (
                        <div className="rounded-xl px-4 py-3 mb-4 text-sm bg-red-50 ring-1 ring-red-200 text-red-800 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                            <span className="flex items-start gap-2">
                                <FaExclamationTriangle className="w-3.5 h-3.5 mt-0.5 flex-shrink-0" />
                                <span>
                                    <strong>{round.rejected === 1 ? "1 documento rejeitado por devolver ao proprietário." : `${round.rejected} documentos rejeitados por devolver ao proprietário.`}</strong>{" "}
                                    {round.can_return
                                        ? "O proprietário só é avisado quando devolveres."
                                        : "Só se devolvem na etapa «Requisição de Documentos do Imóvel»."}
                                </span>
                            </span>
                            {round.can_return && (
                                <button type="button" onClick={finalize} disabled={busy} className="w-full sm:w-auto flex-shrink-0 text-xs font-bold text-white px-4 py-1.5 rounded-full bg-red-600 hover:bg-red-700 disabled:opacity-40">
                                    Devolver ao proprietário
                                </button>
                            )}
                        </div>
                    )}

                    {/* Closing the round, on top like the rejections alert
                        (Ricardo, 28/09/2026): «Concluir e aprovar», or why it is
                        not available yet. Hidden while rejections wait to be
                        returned — the red alert above is then the next step. */}
                    {canManage && !approvedRound && round.ready !== "return" && (
                        <div className={`rounded-xl px-4 py-3 mb-4 text-sm flex flex-col sm:flex-row sm:items-center justify-between gap-3 ${readyToConclude ? "bg-green-50 ring-1 ring-green-200 text-green-900" : "bg-gray-50 text-gray-700"}`}>
                            <span>
                                {readyToConclude
                                    ? "Tudo validado. Concluir fecha o link do proprietário e leva o processo para «Marketing do Imóvel»."
                                    : notReadyReason || "Ainda não há nada para concluir."}
                            </span>
                            <button
                                type="button"
                                onClick={finalize}
                                disabled={busy || !readyToConclude}
                                className="w-full sm:w-auto flex-shrink-0 text-xs font-bold text-white px-4 py-1.5 rounded-full disabled:opacity-40 bg-green-600 hover:bg-green-700"
                            >
                                Concluir e aprovar
                            </button>
                        </div>
                    )}

                    {!approvedRound && round.return_open && round.returned_at_formatted && (
                        <div className="rounded-xl px-4 py-2.5 mb-4 text-sm bg-red-50 text-red-800 flex items-start gap-2">
                            <FaUndo className="w-3.5 h-3.5 mt-0.5 flex-shrink-0" />
                            <span className="min-w-0">
                                <strong>Devolvidos ao proprietário em {round.returned_at_formatted}.</strong>
                                {round.return_note && <span className="block mt-1 whitespace-pre-line break-words">{round.return_note}</span>}
                            </span>
                        </div>
                    )}

                    {awaitingReview > 0 && (
                        <div className="rounded-xl px-4 py-2.5 mb-4 text-sm bg-amber-50 ring-1 ring-amber-200 text-amber-900 flex items-start gap-2">
                            <FaInbox className="w-3.5 h-3.5 mt-0.5 flex-shrink-0" />
                            <span>
                                <strong>{awaitingReview} {awaitingReview === 1 ? "documento recebido" : "documentos recebidos"} do proprietário por validar.</strong>{" "}
                                {awaitingReview === 1 ? "Seleciona-o" : "Seleciona-os"} e aprova ou rejeita. O proprietário só é avisado quando devolveres.
                            </span>
                        </div>
                    )}

                    {canManage && selectableIds.size > 0 && (
                        <div className="sticky top-2 z-10 rounded-xl px-4 py-2.5 mb-4 bg-white ring-1 ring-gray-200 shadow-sm flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                            <span className="text-sm text-gray-700">
                                {picked.length === 0 ? "Seleciona os documentos por validar." : picked.length === 1 ? "1 documento selecionado." : `${picked.length} documentos selecionados.`}
                            </span>
                            <div className="flex flex-col sm:flex-row gap-2">
                                <button type="button" onClick={approveSelected} disabled={busy || picked.length === 0} className="w-full sm:w-auto text-xs font-bold text-white px-4 py-1.5 rounded-full bg-green-600 hover:bg-green-700 disabled:opacity-40">Aprovar seleção</button>
                                <button type="button" onClick={openReject} disabled={busy || picked.length === 0} className="w-full sm:w-auto text-xs font-bold text-red-700 px-4 py-1.5 rounded-full bg-red-50 hover:bg-red-100 disabled:opacity-40">Rejeitar seleção</button>
                            </div>
                        </div>
                    )}

                    {rejectOpen && (
                        <div className="rounded-xl p-4 mb-4 bg-red-50 ring-1 ring-red-200">
                            <div className="flex items-start justify-between gap-3">
                                <p className="text-sm font-bold text-red-900">Rejeitar {pickedFiles.length === 1 ? "1 documento" : `${pickedFiles.length} documentos`}</p>
                                <button type="button" onClick={() => setRejectOpen(false)} className="text-red-700 p-1" aria-label="Fechar"><FaTimes className="w-3 h-3" /></button>
                            </div>
                            <p className="text-xs text-red-800 mt-1">O proprietário lê estes motivos no email da devolução.</p>
                            {pickedFiles.length > 1 && (
                                <>
                                    <label htmlFor="rejeitar-todos" className="block text-[11px] font-bold text-red-900 mt-3 mb-1">Aplicar a todos</label>
                                    <input id="rejeitar-todos" type="text" value={allNote} onChange={(e) => setAllNote(e.target.value)} className="w-full rounded-lg border-none ring-1 ring-red-200 text-sm px-3 py-2 focus:ring-2 focus:ring-accent" placeholder="Ex.: a fotografia está desfocada, não se lê." />
                                </>
                            )}
                            <ul className="mt-3 space-y-2">
                                {pickedFiles.map((f) => (
                                    <li key={f.id}>
                                        <label htmlFor={`rejeitar-${f.id}`} className="block text-[11px] font-bold text-red-900 mb-1 break-all">{f.rowTitle} — {f.name}</label>
                                        <textarea id={`rejeitar-${f.id}`} rows={2} value={notes[f.id] ?? ""} onChange={(e) => setNotes((n) => ({ ...n, [f.id]: e.target.value }))} placeholder={allNote || "Ex.: a fotografia está desfocada, não se lê."} className="w-full rounded-lg border-none ring-1 ring-red-200 text-sm px-3 py-2 focus:ring-2 focus:ring-accent" />
                                    </li>
                                ))}
                            </ul>
                            <div className="mt-3 flex flex-col sm:flex-row sm:justify-end gap-2">
                                <button type="button" onClick={() => setRejectOpen(false)} className="w-full sm:w-auto text-xs font-bold text-gray-700 px-4 py-1.5 rounded-full bg-white">Anular</button>
                                <button type="button" onClick={rejectSelected} disabled={busy || !rejectReady} className="w-full sm:w-auto text-xs font-bold text-white px-4 py-1.5 rounded-full bg-red-600 hover:bg-red-700 disabled:opacity-50">Rejeitar</button>
                            </div>
                        </div>
                    )}

                    {invalidating && (
                        <div className="rounded-xl p-4 mb-4 bg-red-50 ring-1 ring-red-200">
                            <p className="text-sm font-bold text-red-900 break-all">Invalidar «{invalidating.name}»</p>
                            <p className="text-xs text-red-800 mt-1">
                                O documento passa a rejeitado, com este motivo. O proprietário é avisado quando carregares em «Devolver ao proprietário».
                                {process.stage === "Marketing do Imóvel" ? " O processo volta a «Requisição de Documentos do Imóvel»." : ""}
                            </p>
                            <textarea rows={2} value={invalidateNote} onChange={(e) => setInvalidateNote(e.target.value)} aria-label="Motivo da invalidação" placeholder="Ex.: a certidão já passou do prazo de validade." className="mt-2 w-full rounded-lg border-none ring-1 ring-red-200 text-sm px-3 py-2 focus:ring-2 focus:ring-accent" />
                            <div className="mt-2 flex flex-col sm:flex-row sm:justify-end gap-2">
                                <button type="button" onClick={() => setInvalidating(null)} className="w-full sm:w-auto text-xs font-bold text-gray-700 px-4 py-1.5 rounded-full bg-white">Anular</button>
                                <button type="button" onClick={invalidate} disabled={busy || invalidateNote.trim().length < 3} className="w-full sm:w-auto text-xs font-bold text-white px-4 py-1.5 rounded-full bg-red-600 hover:bg-red-700 disabled:opacity-50">Invalidar</button>
                            </div>
                        </div>
                    )}

                    <ul className="space-y-3">
                        {current.map((item) => {
                            const files = visibleFiles(item);

                            return (
                                <li key={item.id} className="border border-gray-100 rounded-xl p-3 sm:p-4">
                                    <div className="flex flex-col sm:flex-row sm:items-start justify-between gap-3">
                                        <div className="min-w-0">
                                            <p className="font-bold text-black text-sm flex items-center gap-2 flex-wrap">
                                                {item.document
                                                    ? <FaCheck className="w-3.5 h-3.5 text-green-600 flex-shrink-0" />
                                                    : <FaFileAlt className="w-3.5 h-3.5 text-gray-400 flex-shrink-0" />}
                                                {item.title}
                                                {!item.is_required && <span className="text-[10px] font-bold uppercase tracking-wide px-2 py-0.5 rounded-full bg-gray-100 text-gray-600">Opcional</span>}
                                            </p>
                                            {item.subtitle && <p className="text-xs text-gray-500 mt-0.5 ml-5">{item.subtitle}</p>}
                                        </div>
                                        {canManage && (
                                            <div className="flex-shrink-0">
                                                <input
                                                    ref={(el) => { inputs.current[item.id] = el; }}
                                                    id={`doc-imovel-${item.id}`}
                                                    type="file"
                                                    accept=".pdf,.jpg,.jpeg,.png"
                                                    className="hidden"
                                                    onChange={(e) => upload(item.id, e.target.files?.[0] || null)}
                                                />
                                                <label
                                                    htmlFor={`doc-imovel-${item.id}`}
                                                    className="cursor-pointer w-full sm:w-auto justify-center text-xs font-bold text-accent-foreground px-4 py-1.5 rounded-full bg-accent hover:bg-accent-hover inline-flex items-center gap-2"
                                                >
                                                    {uploadingRow === item.id ? <FaSpinner className="animate-spin w-3 h-3" /> : null}
                                                    {files.length ? "Acrescentar ficheiro" : "Carregar"}
                                                </label>
                                            </div>
                                        )}
                                    </div>

                                    {files.length > 0 && (
                                        <ul className="mt-3 space-y-2">
                                            {files.map((file) => (
                                                <FileLine
                                                    key={file.id}
                                                    file={file}
                                                    canManage={canManage}
                                                    busy={busy}
                                                    selectable={canManage && isSelectable(file)}
                                                    checked={picked.includes(file.id)}
                                                    onToggle={() => toggle(file.id)}
                                                    onRemove={() => remove(item, file)}
                                                    onInvalidate={round.can_invalidate && !file.staff_upload && file.status === "approved"
                                                        ? () => { setInvalidating(file); setInvalidateNote(""); }
                                                        : null}
                                                />
                                            ))}
                                        </ul>
                                    )}
                                </li>
                            );
                        })}
                    </ul>

                    {delivered.length > 0 && (
                        <div className="mt-5 pt-4 border-t border-gray-100">
                            <p className="text-sm font-bold text-black">
                                Já entregues, fora da checklist atual
                                <span className="ml-2 text-neutral-600 text-xs font-normal">({delivered.length})</span>
                            </p>
                            <p className="text-xs text-gray-500 mt-0.5 mb-3">
                                O proprietário entregou estes documentos quando a checklist deste imóvel era outra.
                                Continuam guardados e não contam para a checklist de agora.
                            </p>
                            <ul className="space-y-2">
                                {delivered.map((item) => {
                                    const file = (item.files || [])[0];

                                    return (
                                        <li key={`entregue-${item.id}-${file?.id}`} className="flex flex-wrap items-center justify-between gap-3 bg-gray-50 rounded-xl px-4 py-2.5">
                                            <div className="min-w-0">
                                                <p className="text-sm font-bold text-gray-700 break-words">{item.title}</p>
                                                <p className="text-[11px] text-gray-500 break-all">
                                                    {file?.name} · {file?.uploaded_by ? `carregado por ${file.uploaded_by}` : "enviado pelo proprietário"} em {file?.uploaded_at_formatted}
                                                </p>
                                                {/* Títulos que só diferem em acentos não são cruzados de
                                                    propósito — mas quem olha tem de ver a parecença. */}
                                                {item.near_match_title && (
                                                    <p className="text-[11px] text-amber-700 mt-1 flex items-start gap-1.5">
                                                        <FaExclamationTriangle className="w-3 h-3 mt-0.5 flex-shrink-0" />
                                                        <span>
                                                            Parecido com «{item.near_match_title}», que continua por aprovar.
                                                            Se for o mesmo documento, muda o nome na checklist ou volta a
                                                            carregá-lo na linha certa.
                                                        </span>
                                                    </p>
                                                )}
                                            </div>
                                            {file?.url && (
                                                <a href={file.url} target="_blank" rel="noopener noreferrer" className="text-xs font-bold text-accent hover:underline flex-shrink-0">Ver</a>
                                            )}
                                        </li>
                                    );
                                })}
                            </ul>
                        </div>
                    )}

                    <p className="text-[11px] text-neutral-600 mt-4">
                        Esta lista é gerida em Administração &rsaquo; Documentos Exigidos.
                        {process.property_documents_initial_list ? " Lista inicial, a confirmar pela L&F." : ""}
                    </p>
                </>
            )}
        </div>
    );
}

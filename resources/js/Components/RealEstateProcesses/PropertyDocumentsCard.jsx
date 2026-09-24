import { useRef, useState, useEffect } from "react";
import { router } from "@inertiajs/react";
import { FaCheck, FaChevronDown, FaExclamationTriangle, FaFileAlt, FaInbox, FaLock, FaPaperPlane, FaSpinner, FaTrash } from "react-icons/fa";
import { handleToast, toastFlash } from "@/Components/toast";
import { hasReachedStage } from "@/lib/realEstateProcess";


/**
 * «Requisição de Documentos do Imóvel» (LF-100242).
 *
 * A etapa não tem ecrã no XD (confirmado a 15/09), por isso segue o cartão de
 * documentos do processo de crédito: uma linha por documento pedido, com o
 * estado, o botão de carregar e quem carregou e quando.
 *
 * A lista vem da base (property_required_documents), não daqui — editá-la é um
 * clique em Admin → Documentos Exigidos.
 */
export default function PropertyDocumentsCard({ process, canManage, stages = [] }) {
    const items = process.property_documents || [];
    // Starts collapsed until the process reaches «Requisição de Documentos do Imóvel» — the stage this
    // block belongs to — and opens by itself when it does. Collapsed, not
    // hidden: the title stays, so the whole route is visible, and one click
    // opens it early for anyone who wants to get ahead.
    const reached = hasReachedStage(process.stage, "Requisição de Documentos do Imóvel", stages);
    const [collapsed, setCollapsed] = useState(!reached);
    // Actions on this page do not remount it, so the initial state above is
    // not recomputed when the process moves on — measured: after validating
    // the contract the checklist stayed collapsed until a reload. This opens
    // the block at the moment the stage is reached. It only ever opens, never
    // closes, so it does not undo what the consultant chose by hand.
    useEffect(() => { if (reached) setCollapsed(false); }, [reached]);
    const [busyId, setBusyId] = useState(null);
    const inputs = useRef({});
    // The owner's file being rejected, and the reason he will read.
    const [rejecting, setRejecting] = useState(null);
    const [rejectNote, setRejectNote] = useState("");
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

    const upload = (itemId, file) => {
        if (!file) return;
        setBusyId(itemId);
        router.post(
            route("real-estate.process.upload-property-document", { id: process.id }),
            { property_required_document_id: itemId, file },
            {
                preserveScroll: true,
                forceFormData: true,
                onSuccess: (page) => toastFlash(page, "Documento carregado."),
                onError: (e) => handleToast({ message: Object.values(e || {})[0] || "Não foi possível carregar o documento.", type: "error" }),
                onFinish: () => {
                    setBusyId(null);
                    if (inputs.current[itemId]) inputs.current[itemId].value = "";
                },
            }
        );
    };

    const remove = (item) => {
        if (!window.confirm(`Remover o ficheiro de «${item.title}»?`)) return;
        setBusyId(item.id);
        router.delete(
            route("real-estate.process.delete-property-document", { id: process.id, documentId: item.document.id }),
            {
                preserveScroll: true,
                onSuccess: (page) => toastFlash(page, "Documento removido."),
                onError: (e) => handleToast({ message: Object.values(e || {})[0] || "Não foi possível remover o documento.", type: "error" }),
                onFinish: () => setBusyId(null),
            }
        );
    };

    const review = (item, action) => {
        const isReject = action === "reject";
        setBusyId(item.id);
        router.post(
            route(isReject ? "real-estate.process.reject-property-document" : "real-estate.process.approve-property-document", { id: process.id, documentId: item.received.id }),
            isReject ? { note: rejectNote } : {},
            {
                preserveScroll: true,
                onSuccess: (page) => { toastFlash(page, isReject ? "Documento rejeitado." : "Documento aceite."); setRejecting(null); setRejectNote(""); },
                onError: (e) => handleToast({ message: Object.values(e || {})[0] || "Não foi possível guardar a decisão.", type: "error" }),
                onFinish: () => setBusyId(null),
            }
        );
    };

    const resendRequest = () => {
        setRequesting(true);
        router.post(route("real-estate.process.request-property-documents", { id: process.id }), {}, {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Pedido de documentos enviado ao proprietário."),
            onError: (e) => handleToast({ message: Object.values(e || {})[0] || "Não foi possível enviar o pedido.", type: "error" }),
            onFinish: () => setRequesting(false),
        });
    };

    const docsRequest = process.property_documents_request;
    const inDocumentsStage = process.stage === "Requisição de Documentos do Imóvel";
    const awaitingReview = process.property_documents_awaiting_review ?? 0;
    const missing = process.property_documents_missing ?? 0;
    const complete = !!process.property_documents_complete;
    // Linhas que a lista atual já não pede mas o proprietário entregou. Ficam
    // visíveis e descarregáveis, fora da contagem (M1).
    const current = items.filter((i) => i.applies_now !== false);
    const delivered = items.filter((i) => i.applies_now === false);

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below">
            <div className="flex items-center justify-between gap-3 mb-4">
                <div className="min-w-0">
                    <h3 className="text-primary font-extrabold text-lg sm:text-xl">
                        Documentos do Imóvel
                        <span className="ml-2 text-gray-400 text-sm font-normal">
                            ({items.filter((i) => i.applies_now !== false && i.document).length}/{items.filter((i) => i.applies_now !== false).length})
                        </span>
                    </h3>
                    {/* O cartão do Marketing fica logo a seguir e tem botões de
                        carregar parecidos, mas as fotografias do anúncio são
                        PÚBLICAS. Uma fotografia da caderneta predial carregada
                        no sítio errado fica visível para toda a gente — por isso
                        cada cartão diz, em letra bem visível, onde é que o
                        ficheiro vai parar. */}
                    <p className="text-xs font-bold text-green-700 mt-1 flex items-center gap-1.5">
                        <FaLock className="w-3 h-3" />
                        Privados — só quem tem acesso a este processo os consegue abrir.
                    </p>
                </div>
                <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent p-1" title={collapsed ? "Expandir" : "Recolher"}>
                    <FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} />
                </button>
            </div>

            {!collapsed && (
                <>
                    <div className={`rounded-xl px-4 py-2.5 mb-4 text-sm flex items-start gap-2 ${complete ? "bg-green-50 text-green-800" : "bg-yellow-50 text-amber-800"}`}>
                        {complete ? <FaCheck className="w-3.5 h-3.5 mt-0.5 flex-shrink-0" /> : <FaExclamationTriangle className="w-3.5 h-3.5 mt-0.5 flex-shrink-0" />}
                        <span>
                            {complete
                                ? (inDocumentsStage
                                    ? "Checklist completa — o processo já pode seguir para o Marketing do Imóvel."
                                    : "Checklist completa.")
                                : `${missing === 1 ? "Falta 1 documento obrigatório" : `Faltam ${missing} documentos obrigatórios`}.`}
                        </span>
                    </div>

                    {/* The owner's link (23/09/2026): when it went out, and a way
                        to send it again. The same token, so a link he already
                        has keeps working. */}
                    {(inDocumentsStage || docsRequest) && (
                        <div className="rounded-xl px-4 py-2.5 mb-4 text-sm bg-gray-50 flex flex-wrap items-center justify-between gap-3">
                            <span className="flex items-start gap-2 text-gray-700">
                                <FaPaperPlane className="w-3.5 h-3.5 mt-0.5 flex-shrink-0 text-accent" />
                                <span>
                                    {docsRequest && (complete || !inDocumentsStage)
                                        // Past tense once it is over: the owner has nothing left
                                        // to send and his link no longer accepts files.
                                        ? `Documentos pedidos ao proprietário por link em ${docsRequest.sent_at_formatted || "—"}. Pedido concluído — o link já não aceita envios.`
                                        : !docsRequest
                                        ? "O pedido de documentos ainda não foi enviado ao proprietário."
                                        : docsRequest.email_failed
                                            ? "O pedido de documentos não chegou a sair — confirma o email do proprietário e reenvia."
                                            : `Pedido de documentos enviado ao proprietário em ${docsRequest.sent_at_formatted}. Ele envia-os pelo link e tu validas cada um.`}
                                </span>
                            </span>
                            {canManage && inDocumentsStage && !complete && (
                                <button type="button" onClick={resendRequest} disabled={requesting} className="text-xs font-bold text-accent px-4 py-1.5 rounded-full bg-accent/10 hover:bg-accent/20 disabled:opacity-50 inline-flex items-center gap-2">
                                    {requesting && <FaSpinner className="animate-spin w-3 h-3" />}
                                    {docsRequest && !docsRequest.email_failed ? "Reenviar pedido de documentos" : "Enviar pedido de documentos"}
                                </button>
                            )}
                        </div>
                    )}

                    {awaitingReview > 0 && (
                        <div className="rounded-xl px-4 py-2.5 mb-4 text-sm bg-amber-50 ring-1 ring-amber-200 text-amber-900 flex items-start gap-2">
                            <FaInbox className="w-3.5 h-3.5 mt-0.5 flex-shrink-0" />
                            <span><strong>{awaitingReview} {awaitingReview === 1 ? "documento recebido" : "documentos recebidos"} do proprietário por validar.</strong> {awaitingReview === 1 ? "Só conta para a checklist depois de o aceitares." : "Só contam para a checklist depois de os aceitares."}</span>
                        </div>
                    )}

                    <ul className="space-y-3">
                        {current.map((item) => (
                            <li key={item.id} className="border border-gray-100 rounded-xl p-3 sm:p-4">
                                <div className="flex flex-wrap items-start justify-between gap-3">
                                    <div className="min-w-0">
                                        <p className="font-bold text-black text-sm flex items-center gap-2">
                                            {item.document
                                                ? <FaCheck className="w-3.5 h-3.5 text-green-600 flex-shrink-0" />
                                                : <FaFileAlt className="w-3.5 h-3.5 text-gray-400 flex-shrink-0" />}
                                            {item.title}
                                            {!item.is_required && <span className="text-[10px] font-bold uppercase tracking-wide px-2 py-0.5 rounded-full bg-gray-100 text-gray-600">Opcional</span>}
                                        </p>
                                        {item.subtitle && <p className="text-xs text-gray-500 mt-0.5 ml-5">{item.subtitle}</p>}
                                        {item.document && (
                                            <p className="text-[11px] text-gray-500 mt-1 ml-5 break-all">
                                                {item.document.name} · {item.document.uploaded_by ? `carregado por ${item.document.uploaded_by}` : "enviado pelo proprietário"} em {item.document.uploaded_at_formatted}
                                            </p>
                                        )}
                                        {item.received?.status === "rejected" && (
                                            <p className="text-[11px] text-red-700 mt-1 ml-5">
                                                Rejeitado: {item.received.note} — à espera que o proprietário envie outro.
                                            </p>
                                        )}
                                    </div>

                                    <div className="flex items-center gap-2 flex-shrink-0">
                                        {item.document && (
                                            <a href={item.document.url} target="_blank" rel="noopener noreferrer" className="text-xs font-bold text-accent hover:underline">Ver</a>
                                        )}
                                        {canManage && (
                                            <>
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
                                                    className="cursor-pointer text-xs font-bold text-white px-4 py-1.5 rounded-full bg-accent hover:bg-accent-hover inline-flex items-center gap-2"
                                                >
                                                    {busyId === item.id ? <FaSpinner className="animate-spin w-3 h-3" /> : null}
                                                    {item.document ? "Substituir" : "Carregar"}
                                                </label>
                                                {item.document && (
                                                    <button type="button" onClick={() => remove(item)} className="text-gray-400 hover:text-red-600 p-1" title="Remover ficheiro" aria-label={`Remover o ficheiro de ${item.title}`}>
                                                        <FaTrash className="w-3.5 h-3.5" />
                                                    </button>
                                                )}
                                            </>
                                        )}
                                    </div>
                                </div>

                                {/* Received from the owner, not yet counted: a wrong
                                    file must not close the checklist on its own. */}
                                {item.received?.status === "pending" && item.received?.submitted && (
                                    <div className="mt-3 rounded-xl bg-amber-50 ring-1 ring-amber-200 p-3">
                                        <p className="text-xs font-bold text-amber-900">Recebido do proprietário — por validar</p>
                                        <p className="text-[11px] text-amber-800 mt-0.5 break-all">{item.received.name} · enviado em {item.received.uploaded_at_formatted}</p>
                                        <div className="mt-2 flex flex-wrap items-center gap-3">
                                            <a href={item.received.url} target="_blank" rel="noopener noreferrer" className="text-xs font-bold text-accent hover:underline">Ver ficheiro</a>
                                            {canManage && rejecting !== item.id && (
                                                <>
                                                    <button type="button" onClick={() => review(item, "approve")} disabled={busyId === item.id} className="text-xs font-bold text-white px-4 py-1.5 rounded-full bg-green-600 hover:bg-green-700 disabled:opacity-50">Aceitar</button>
                                                    <button type="button" onClick={() => { setRejecting(item.id); setRejectNote(""); }} className="text-xs font-bold text-red-700 px-4 py-1.5 rounded-full bg-red-50 hover:bg-red-100">Rejeitar</button>
                                                </>
                                            )}
                                        </div>
                                        {canManage && rejecting === item.id && (
                                            <div className="mt-2">
                                                <label htmlFor={`rejeitar-${item.id}`} className="block text-[11px] font-bold text-amber-900 mb-1">Motivo — o proprietário vai lê-lo no email</label>
                                                <textarea id={`rejeitar-${item.id}`} value={rejectNote} onChange={(e) => setRejectNote(e.target.value)} rows={2} className="w-full rounded-lg border-none ring-1 ring-amber-200 text-sm px-3 py-2 focus:ring-2 focus:ring-accent" placeholder="Ex.: a fotografia está desfocada, não se lê o artigo matricial." />
                                                <div className="mt-2 flex justify-end gap-2">
                                                    <button type="button" onClick={() => setRejecting(null)} className="text-xs font-bold text-gray-600 px-4 py-1.5 rounded-full bg-gray-100">Anular</button>
                                                    <button type="button" onClick={() => review(item, "reject")} disabled={busyId === item.id || rejectNote.trim().length < 3} className="text-xs font-bold text-white px-4 py-1.5 rounded-full bg-red-600 hover:bg-red-700 disabled:opacity-50">Rejeitar e avisar</button>
                                                </div>
                                            </div>
                                        )}
                                    </div>
                                )}
                            </li>
                        ))}
                    </ul>

                    {delivered.length > 0 && (
                        <div className="mt-5 pt-4 border-t border-gray-100">
                            <p className="text-sm font-bold text-black">
                                Já entregues, fora da checklist atual
                                <span className="ml-2 text-gray-400 text-xs font-normal">({delivered.length})</span>
                            </p>
                            <p className="text-xs text-gray-500 mt-0.5 mb-3">
                                O proprietário entregou estes documentos quando a checklist deste imóvel era outra.
                                Continuam guardados e não contam para a checklist de agora.
                            </p>
                            <ul className="space-y-2">
                                {delivered.map((item) => (
                                    <li key={`entregue-${item.id}`} className="flex flex-wrap items-center justify-between gap-3 bg-gray-50 rounded-xl px-4 py-2.5">
                                        <div className="min-w-0">
                                            <p className="text-sm font-bold text-gray-700 break-words">{item.title}</p>
                                            <p className="text-[11px] text-gray-500 break-all">
                                                {item.document?.name} · carregado por {item.document?.uploaded_by || "—"} em {item.document?.uploaded_at_formatted}
                                            </p>
                                            {/* Títulos que só diferem em acentos não são cruzados de
                                                propósito — juntá-los arriscava dar por entregue um
                                                documento que não é o mesmo. Mas quem olha tem de ver a
                                                parecença, senão é o proprietário que paga a entregar
                                                outra vez o que já entregou. */}
                                            {item.near_match_title && (
                                                <p className="text-[11px] text-amber-700 mt-1 flex items-start gap-1.5">
                                                    <FaExclamationTriangle className="w-3 h-3 mt-0.5 flex-shrink-0" />
                                                    <span>
                                                        Parecido com «{item.near_match_title}», que continua por entregar.
                                                        Se for o mesmo documento, muda o nome na checklist ou volta a
                                                        carregá-lo na linha certa.
                                                    </span>
                                                </p>
                                            )}
                                        </div>
                                        {item.document?.url && (
                                            <a href={item.document.url} target="_blank" rel="noopener noreferrer" className="text-xs font-bold text-accent hover:underline flex-shrink-0">Ver</a>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}

                    <p className="text-[11px] text-gray-400 mt-4">
                        Esta lista é gerida em Administração &rsaquo; Documentos Exigidos.
                        {process.property_documents_initial_list ? " Lista inicial, a confirmar pela L&F." : ""}
                    </p>
                </>
            )}
        </div>
    );
}

import { useState } from "react";
import { router, usePage } from "@inertiajs/react";
import SeoHead from "@/Components/SeoHead";
import { useAskDialog } from "@/Components/AskDialog";
import Modal from "@/Components/Modal";
import { Button } from "@/Components/ui/button";

const STATE_META = {
    missing: { label: "Em falta", className: "bg-neutral-100 text-black" },
    draft: { label: "Carregado — por submeter", className: "bg-sky-100 text-sky-900" },
    waiting: { label: "Enviado — a aguardar validação", className: "bg-amber-100 text-amber-900" },
    rejected: { label: "Rejeitado — envia outro", className: "bg-red-100 text-red-800" },
    accepted: { label: "Aceite", className: "bg-green-100 text-green-800" },
};

// One file on a row, as the owner sees it (LF-100383, as the credit page).
const FILE_META = {
    team: { label: "Adicionado pela nossa equipa — não pode ser removido.", className: "text-neutral-600" },
    accepted: { label: "Aceite", className: "text-green-700" },
    draft: { label: "Por submeter", className: "text-sky-800" },
    waiting: { label: "A aguardar validação", className: "text-amber-800" },
    rejected: { label: "Rejeitado", className: "text-red-700" },
    // Extra file on a row already accepted, turned down: informative only.
    not_needed: { label: "Não aceite — este documento já está aceite, não precisas de fazer nada.", className: "text-neutral-600" },
};

/**
 * The public page where the owner sends the property documents asked of him
 * (LF-100242, 23/09/2026) — same frame and tone as
 * Public/RealEstateListingContract.jsx.
 *
 * One line per document, each listing every file already on it (LF-100383):
 * what the team added (locked, «Adicionado pela nossa equipa»), what he sent
 * and its state. He can always add another file, and remove one of his own
 * that the consultant has not accepted. What he sends waits for the
 * consultant; rejections reach him together, with the note on top.
 */
export default function RealEstatePropertyDocuments({ state, token, clientName, propertyLabel, consultantName, documents = [], draftCount = 0, missingRequired = 0, lastSubmittedAt = null, returnNote = null, returnedAt = null, acceptedFormats }) {
    const [ask, askDialog] = useAskDialog();
    const { errors = {}, flash = {} } = usePage().props;
    const [busyId, setBusyId] = useState(null);
    const [progress, setProgress] = useState(null);
    const [showConfirm, setShowConfirm] = useState(false);
    const [submitting, setSubmitting] = useState(false);

    // «Submeter documentos», as in credit: uploads stay drafts until then, and
    // submitting with required documents still missing asks first.
    const postSubmit = () => {
        setSubmitting(true);
        router.post(route("public.real-estate-property-docs.submit", { token }), {}, {
            preserveScroll: true,
            onFinish: () => { setSubmitting(false); setShowConfirm(false); },
        });
    };
    const requestSubmit = () => (missingRequired > 0 ? setShowConfirm(true) : postSubmit());

    const accepted = (acceptedFormats || "pdf,jpg,jpeg,png").split(",").map((f) => `.${f.trim()}`).join(",");
    const done = documents.filter((d) => d.state === "accepted").length;
    // Sent back by the consultant and not replaced yet — credit's «A corrigir».
    const toFix = documents.filter((d) => d.state === "rejected");

    const formatDate = (iso) => { try { return iso ? new Date(iso).toLocaleString("pt-PT", { dateStyle: "short", timeStyle: "short" }) : ""; } catch { return iso; } };

    const upload = (doc, file, input) => {
        if (!file) return;
        setBusyId(doc.id);
        router.post(
            route("public.real-estate-property-docs.upload", { token }),
            { property_required_document_id: doc.id, file },
            {
                forceFormData: true,
                preserveScroll: true,
                onProgress: (p) => setProgress(p?.percentage ?? null),
                onFinish: () => {
                    setBusyId(null);
                    setProgress(null);
                    // As in credit: clear the input, or picking the same file
                    // again fires no change event and nothing happens.
                    if (input) input.value = "";
                },
            }
        );
    };

    const remove = async (doc, file) => {
        if (!(await ask({
            title: `Remover «${file.name}»?`,
            message: "O ficheiro é apagado e não pode ser recuperado. Se precisares dele, envia-o outra vez.",
            confirmLabel: "Remover",
            tone: "danger",
        }))) return;
        setBusyId(doc.id);
        router.delete(route("public.real-estate-property-docs.delete", { token, documentId: file.id }), {
            preserveScroll: true,
            onFinish: () => setBusyId(null),
        });
    };

    return (
        <div className="relative flex min-h-screen w-full items-center justify-center overflow-hidden bg-neutral-100 px-4 py-10 font-sans">
            <SeoHead title="Documentos do imóvel — Imobiliário" noindex />
            {askDialog}
            <img src="/img/rgpd-flame.webp" alt="" aria-hidden="true" className="pointer-events-none absolute bottom-0 right-[2%] z-0 w-[42%] max-w-[560px] translate-y-[16%] select-none" />

            <div className="relative z-10 mx-auto w-full max-w-5xl rounded-2xl bg-white px-5 py-10 text-left shadow-[0_12px_40px_rgba(0,0,0,0.08)] sm:px-16 sm:py-16">
                {state === "open" && (
                    <>
                        <h1 className="text-2xl font-black text-black sm:text-4xl">Documentos do teu imóvel</h1>
                        <h2 className="mt-5 text-xl font-bold text-black sm:text-2xl">Olá{clientName ? `, ${clientName}` : ""}!</h2>
                        <p className="mt-4 leading-relaxed text-neutral-700">
                            Para podermos promover o teu imóvel{propertyLabel ? <> (<span className="font-bold text-black">{propertyLabel}</span>)</> : ""} precisamos dos documentos abaixo.
                            Carrega-os um a um, em PDF ou numa fotografia legível, e no fim carrega em «Submeter documentos» — não precisas de ter tudo de uma vez.
                            {consultantName ? <> O teu consultor, <span className="font-bold text-black">{consultantName}</span>, confirma cada um.</> : " O teu consultor confirma cada um."}
                        </p>

                        <p className="mt-6 text-sm font-bold text-black">{done} de {documents.length} {documents.length === 1 ? "documento aceite" : "documentos aceites"}</p>

                        {flash?.success && <p className="mt-3 rounded-2xl bg-green-50 px-4 py-2.5 text-sm text-green-800">{flash.success}</p>}
                        {(errors.file || errors.submit) && <p className="mt-3 rounded-2xl bg-red-50 px-4 py-2.5 text-sm text-red-700">{errors.file || errors.submit}</p>}
                        {/* As in credit: the devolution is the owner's next move, so
                            it leads the page, with the consultant's note. */}
                        {(returnNote || toFix.length > 0) && (
                            <div className="mt-3 rounded-2xl bg-red-50 px-4 py-3 text-sm text-red-800">
                                <p className="font-bold">
                                    {toFix.length === 1 ? "Tens 1 documento a corrigir" : toFix.length > 1 ? `Tens ${toFix.length} documentos a corrigir` : "O teu consultor devolveu os documentos"}
                                </p>
                                {returnedAt && <p className="mt-1 text-xs">Devolvidos em {formatDate(returnedAt)}:</p>}
                                {returnNote && <p className="mt-1 whitespace-pre-line break-words">{returnNote}</p>}
                                <p className="mt-1">
                                    Em cada um, carrega em <strong>«Enviar outro»</strong> (o ficheiro rejeitado sai) e no fim volta a carregar em <strong>«Submeter documentos»</strong>.
                                </p>
                            </div>
                        )}
                        {!returnNote && toFix.length === 0 && draftCount === 0 && lastSubmittedAt && (
                            <div className="mt-3 rounded-2xl bg-blue-50 px-4 py-3 text-sm text-blue-800">
                                <p className="font-bold">Recebido — o teu consultor já pode começar a validar</p>
                                <p className="mt-1">
                                    Enviaste os documentos em <strong>{formatDate(lastSubmittedAt)}</strong>.{" "}
                                    {missingRequired > 0
                                        ? <>Ainda podes <strong>carregar os restantes</strong> abaixo e submetê-los quando quiseres.</>
                                        : "Já entregaste tudo. Se te enganaste num ficheiro, podes removê-lo enquanto o teu consultor não o aceitar."}
                                </p>
                            </div>
                        )}
                        {draftCount > 0 && (
                            <p className="mt-3 rounded-2xl bg-sky-50 px-4 py-2.5 text-sm text-sky-900">
                                Carregaste {draftCount === 1 ? "1 documento" : `${draftCount} documentos`} que ainda <strong>não {draftCount === 1 ? "foi enviado" : "foram enviados"}</strong> ao teu consultor. Carrega em <strong>«Submeter documentos»</strong>, em baixo, para {draftCount === 1 ? "o enviares" : "os enviares"}.
                            </p>
                        )}

                        <ul className="mt-4 space-y-3">
                            {documents.map((doc) => {
                                const meta = STATE_META[doc.state] || STATE_META.missing;
                                const files = doc.files || [];
                                return (
                                    <li key={doc.id} className="rounded-2xl border border-neutral-100 p-4">
                                        <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                            <div className="min-w-0">
                                                <p className="font-bold text-black">
                                                    {doc.title}
                                                    {!doc.isRequired && <span className="ml-2 text-xs font-normal text-neutral-600">(opcional)</span>}
                                                </p>
                                                {doc.subtitle && <p className="mt-0.5 text-sm text-neutral-600">{doc.subtitle}</p>}
                                                <span className={`mt-2 inline-block rounded-full px-3 py-1 text-xs font-bold ${meta.className}`}>{meta.label}</span>
                                            </div>
                                            <div className="flex-shrink-0">
                                                <input id={`doc-${doc.id}`} type="file" accept={accepted} className="hidden" onChange={(e) => upload(doc, e.target.files?.[0] || null, e.target)} />
                                                <label
                                                    htmlFor={`doc-${doc.id}`}
                                                    className={`inline-flex w-full cursor-pointer items-center justify-center rounded-full px-5 py-2.5 text-sm font-bold text-black sm:w-auto ${doc.state === "missing" || doc.state === "rejected" ? "bg-accent hover:bg-accent-hover" : "bg-neutral-100 hover:bg-neutral-200"} ${busyId !== null ? "pointer-events-none opacity-50" : ""}`}
                                                >
                                                    {busyId === doc.id
                                                        ? (progress !== null ? `A enviar… ${Math.round(progress)}%` : "A enviar…")
                                                        : doc.state === "rejected" ? "Enviar outro" : files.length ? "Acrescentar ficheiro" : "Carregar"}
                                                </label>
                                            </div>
                                        </div>

                                        {files.length > 0 && (
                                            <ul className="mt-3 space-y-2">
                                                {files.map((file) => {
                                                    const fm = FILE_META[file.state] || FILE_META.waiting;
                                                    return (
                                                        <li key={file.id} className="flex flex-col gap-1 rounded-lg bg-[#F5F5F5] px-3 py-2 sm:flex-row sm:items-center sm:justify-between sm:gap-3">
                                                            <div className="min-w-0">
                                                                <p className="break-all text-sm text-black">{file.name}</p>
                                                                {/* The row badge already says «Aceite»: not repeated per file. */}
                                                                {file.state !== "accepted" && <p className={`text-xs ${fm.className}`}>{fm.label}</p>}
                                                                {(file.state === "rejected" || file.state === "not_needed") && file.note && (
                                                                    <p className={`mt-0.5 text-xs ${file.state === "rejected" ? "text-red-700" : "text-neutral-600"}`}><span className="font-bold">Motivo:</span> {file.note}</p>
                                                                )}
                                                            </div>
                                                            {file.canRemove && (
                                                                <button type="button" onClick={() => remove(doc, file)} disabled={busyId !== null} className="self-start text-xs font-bold text-red-700 underline disabled:opacity-50 sm:self-center">
                                                                    Remover
                                                                </button>
                                                            )}
                                                        </li>
                                                    );
                                                })}
                                            </ul>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>

                        <div className="mt-8 flex flex-col items-start gap-3 sm:flex-row sm:items-center sm:justify-between">
                            <p className="text-sm text-neutral-600">Enviaste o ficheiro errado? Podes removê-lo enquanto o teu consultor não o aceitar.</p>
                            <button
                                type="button"
                                onClick={requestSubmit}
                                disabled={draftCount === 0 || submitting || busyId !== null}
                                className="w-full flex-shrink-0 rounded-full bg-accent px-8 py-3 text-sm font-bold text-black hover:bg-accent-hover disabled:cursor-not-allowed disabled:opacity-40 sm:w-auto"
                            >
                                {submitting ? "A submeter…" : draftCount > 0 ? `Submeter documentos (${draftCount})` : "Submeter documentos"}
                            </button>
                        </div>

                        {/* Modal partilhado (LF-100369 B4): Esc e clique fora = «Continuar a carregar», nunca a meio do envio. */}
                        <Modal
                            show={showConfirm}
                            onClose={() => setShowConfirm(false)}
                            closeable={!submitting}
                            maxWidth="md"
                            labelledBy="property-docs-confirm-title"
                            panelClassName="mb-0 p-6 sm:p-8"
                        >
                                    <h3 id="property-docs-confirm-title" className="mb-2 text-center text-lg font-bold text-neutral-900">
                                        Ainda {missingRequired === 1 ? "falta 1 documento" : `faltam ${missingRequired} documentos`}
                                    </h3>
                                    <p className="text-center text-sm leading-relaxed text-neutral-700">
                                        Vais submeter <strong>{draftCount === 1 ? "1 documento" : `${draftCount} documentos`}</strong>. O teu consultor pode começar a validá-{draftCount === 1 ? "lo" : "los"} já, e podes voltar pelo mesmo link para enviar os restantes mais tarde.
                                    </p>
                                    <p className="mt-2 text-center text-sm text-neutral-700">Queres submeter assim?</p>
                                    <div className="mt-6 flex flex-col gap-3 sm:flex-row">
                                        <Button type="button" variant="secondary" size="lg" onClick={() => setShowConfirm(false)} className="flex-1">
                                            Continuar a carregar
                                        </Button>
                                        <Button type="button" variant="primary" size="lg" onClick={postSubmit} disabled={submitting} className="flex-1">
                                            {submitting ? "A submeter…" : "Submeter assim mesmo"}
                                        </Button>
                                    </div>
                        </Modal>
                    </>
                )}

                {state === "closed" && (
                    <>
                        <h1 className="text-2xl font-black text-black sm:text-4xl">Este link já não está ativo</h1>
                        <p className="mt-5 leading-relaxed text-neutral-700">
                            Os documentos do imóvel já ficaram tratados, ou o processo avançou. Se precisares de enviar mais alguma coisa, fala com o teu consultor.
                        </p>
                    </>
                )}
            </div>
        </div>
    );
}

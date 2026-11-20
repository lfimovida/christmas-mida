import { useCallback, useEffect, useRef, useState } from "react";
import axios from "axios";
import { router } from "@inertiajs/react";
import { FaEnvelope, FaPaperclip, FaTimes } from "react-icons/fa";
import Modal from "@/Components/Modal";
import { handleToast } from "@/Components/toast";
import {
    attachmentProblems,
    defaultRecipients,
    sendPayload,
    sizeLabel,
    replyStateLabel,
    consultantCopyWarning,
    holderKeys,
} from "@/lib/clientEmail";
import { useHolderNouns } from "@/lib/holderNouns";

// LF-1459 — «Enviar email ao cliente» no cartão «Notas sobre o processo».
//
// LF-1469: com a timeline ligada, o botão solto desaparece e o MESMO modal
// abre do «Enviar email» da caixa «Comunicação do processo» (ProcessTimeline),
// que usa os exports nomeados daqui: ComposeModal, useClientEmailState e
// ClientEmailLinks. O painel por omissão só resta para a timeline desligada
// (PROCESS_TIMELINE_ENABLED=false, cartão das notas).
//
// Em qualquer etapa: os titulares (o 1.º por omissão), o consultor em cópia,
// assunto pré-preenchido, texto livre, anexos carregados na hora ou escolhidos
// dos documentos do processo que quem escreve pode ver. O email leva o botão
// «Responder com o documento assinado»; o que o cliente devolver aparece aqui,
// pendente de validação. O servidor volta a verificar tudo (quem escreve, que
// documentos, limites, processo fechado, RGPD, Definições de Email).

const errorMessage = (e, fallback) => {
    const errors = e?.response?.data?.errors;
    if (errors) {
        const first = Object.values(errors)[0];
        if (Array.isArray(first) && first[0]) return first[0];
    }
    return e?.response?.data?.message || fallback;
};

const REVIEW_LABELS = {
    pending: { text: "Por validar", cls: "bg-amber-100 text-amber-800" },
    approved: { text: "Validado", cls: "bg-green-100 text-green-800" },
    rejected: { text: "Rejeitado", cls: "bg-red-100 text-red-800" },
    purged: { text: "Removido (RGPD)", cls: "bg-neutral-50 text-neutral-600" },
};

export function ComposeModal({ open, state, proposalId, onClose, onSent, initialSubject = null }) {
    const holderNouns = useHolderNouns();
    const [chosen, setChosen] = useState({ holder1: false, holder2: false, consultant: false });
    const [subject, setSubject] = useState("");
    const [body, setBody] = useState("");
    const [files, setFiles] = useState([]);
    const [docIds, setDocIds] = useState([]);
    const [sending, setSending] = useState(false);
    const [error, setError] = useState(null);
    const fileRef = useRef(null);

    useEffect(() => {
        if (open && state) {
            setChosen({ ...defaultRecipients(state.recipients), banks: [] });
            // «Responder» numa entrada de email ao cliente (LF-1469): o assunto vem preenchido.
            setSubject(initialSubject || state.subject_default || "");
            setBody("");
            setFiles([]);
            setDocIds([]);
            setError(null);
        }
    }, [open, state, initialSubject]);

    if (!state) return null;
    const { recipients, documents = [], limits = {} } = state;
    const chosenDocs = documents.filter((d) => docIds.includes(d.id));
    const problems = attachmentProblems(files, chosenDocs, limits);
    const bankOptions = state.banks || [];
    const chosenBanks = chosen.banks || [];
    const toggleBank = (id) => setChosen((c) => ({ ...c, banks: (c.banks || []).includes(id) ? c.banks.filter((x) => x !== id) : [...(c.banks || []), id] }));
    // Titulares, bancos do processo, ou os dois (LF-1469, ronda 4).
    const noHolder = !holderKeys(chosen).some((key) => chosen[key] === true) && chosenBanks.length === 0;
    const blocked = !!state.refusal;
    const copyWarning = consultantCopyWarning(chosen, docIds, state.consultant_document_ids);

    const toggleDoc = (id) => setDocIds((ids) => (ids.includes(id) ? ids.filter((x) => x !== id) : [...ids, id]));

    const send = async () => {
        setError(null);
        if (noHolder) return setError(`Escolhe pelo menos um ${holderNouns.one} ou um banco.`);
        if (problems.length) return setError(problems[0]);
        setSending(true);
        try {
            const payload = sendPayload({ chosen, subject, body, documentIds: docIds });
            const form = new FormData();
            payload.to.forEach((t) => form.append("to[]", t));
            payload.banks.forEach((b) => form.append("banks[]", String(b)));
            form.append("cc_consultant", payload.cc_consultant ? "1" : "0");
            form.append("subject", payload.subject);
            form.append("body", payload.body);
            payload.document_ids.forEach((id) => form.append("document_ids[]", String(id)));
            files.forEach((f) => form.append("files[]", f));
            const res = await axios.post(route("process.client-email.send", { id: proposalId }), form);
            handleToast({
                message: res?.data?.message || "Email enviado ao cliente.",
                description: res?.data?.warning || undefined,
                type: res?.data?.warning ? "warning" : "success",
            });
            onSent();
        } catch (e) {
            if (e?.response?.status === 409 && e?.response?.data?.in_progress) {
                // Envio em curso (duplo clique): não é erro nem confirmação.
                handleToast({ message: e.response.data.message, type: "warning" });
                onSent();
                return;
            }
            setError(errorMessage(e, "Não foi possível enviar o email. Tenta de novo."));
        } finally {
            setSending(false);
        }
    };

    const recipientRow = (key, opt, note) => {
        if (!opt) return null;
        const disabled = !opt.email;
        return (
            <label key={key} className={`flex items-start gap-2 text-sm ${disabled ? "text-neutral-600" : "text-neutral-800 cursor-pointer"}`}>
                <input
                    type="checkbox"
                    disabled={disabled}
                    checked={!disabled && chosen[key]}
                    onChange={(e) => setChosen((c) => ({ ...c, [key]: e.target.checked }))}
                    className="mt-0.5 w-5 h-5 rounded-lg border-neutral-200 text-accent focus:ring-accent disabled:opacity-50"
                />
                <span className="min-w-0">
                    <span className="font-semibold">{opt.label}</span>
                    {note ? <span className="text-neutral-600"> ({note})</span> : null}
                    <span className="block text-xs text-neutral-600 break-all">
                        {opt.name ? `${opt.name} · ` : ""}{opt.email || "sem email válido no processo"}
                    </span>
                </span>
            </label>
        );
    };

    return (
        <Modal show={open} onClose={sending ? () => {} : onClose} maxWidth="2xl">
            <div className="p-5 sm:p-6">
                <h4 className="text-primary font-extrabold text-base sm:text-lg mb-1">Enviar email ao cliente</h4>
                <p className="text-xs text-neutral-600 mb-4">
                    {state.mailbox
                        ? <>Sai pela tua caixa de email (<strong>{state.mailbox.address}</strong>) e fica nos teus Enviados.</>
                        : state.sender
                        ? <>Sai pela plataforma, em nome de <strong>{state.sender.name || state.sender.address}</strong> ({state.sender.address}){state.sender.is_gc ? "" : " — o processo não tem Gestora de Crédito atribuída"}.</>
                        : "Sai pelo remetente de clientes da plataforma."}
                    {" "}Cada {holderNouns.one} recebe o seu email, com o seu botão «Responder com o documento assinado» (válido {state.reply_days} dias, sem login). A cópia ao consultor segue à parte, sem esse botão.
                    {bankOptions.length > 0 && " Cada banco recebe o seu email, com a referência do processo no assunto (a resposta volta ao processo) e sem esse botão."}
                </p>

                {blocked && (
                    <p className="mb-4 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800" role="alert">{state.refusal}</p>
                )}

                <div className="space-y-2.5 rounded-2xl bg-neutral-50 px-4 py-3">
                    <p className="text-xs font-bold text-neutral-700">Para</p>
                    {holderKeys(recipients).map((key) => recipientRow(key, recipients[key], key === "holder1" ? null : "opcional"))}
                    {bankOptions.length > 0 && (
                        <div data-testid="client-email-banks">
                            <p className="text-xs font-bold text-neutral-600 pt-1">Bancos do processo</p>
                            {bankOptions.map((b) => (
                                <label key={b.id} className="mt-1.5 flex items-start gap-2 text-sm text-neutral-700 cursor-pointer">
                                    <input
                                        type="checkbox"
                                        name="bank"
                                        value={b.id}
                                        checked={chosenBanks.includes(b.id)}
                                        onChange={() => toggleBank(b.id)}
                                        className="mt-0.5 w-5 h-5 rounded-lg border-neutral-300 text-accent focus:ring-accent"
                                    />
                                    <span className="min-w-0">
                                        <span className="font-semibold">{b.bank_name}</span>
                                        <span className="block text-xs text-neutral-500 break-all">{b.gestor_nome ? `${b.gestor_nome} · ` : ""}{b.email}</span>
                                    </span>
                                </label>
                            ))}
                        </div>
                    )}
                    {recipients?.consultant && (
                        <>
                            <p className="text-xs font-bold text-neutral-700 pt-1">Cópia</p>
                            {recipientRow("consultant", recipients.consultant, "opcional")}
                        </>
                    )}
                </div>

                <label className="mt-4 block text-xs font-bold text-neutral-700">
                    Assunto
                    <input
                        type="text"
                        value={subject}
                        maxLength={200}
                        onChange={(e) => setSubject(e.target.value)}
                        className="mt-1 block w-full rounded-lg border-neutral-200 text-sm"
                    />
                </label>
                <label className="mt-3 block text-xs font-bold text-neutral-700">
                    Mensagem
                    <textarea
                        value={body}
                        rows={7}
                        maxLength={10000}
                        onChange={(e) => setBody(e.target.value)}
                        placeholder="Escreve aqui a mensagem ao cliente…"
                        className="mt-1 block w-full rounded-lg border-neutral-200 text-sm resize-y"
                    />
                </label>

                <div className="mt-4">
                    {state.can_attach_documents && (
                        <p className="text-xs font-bold text-neutral-700 mb-1">Anexos <span className="font-normal text-neutral-600">— {limits.label}</span></p>
                    )}
                    <input
                        ref={fileRef}
                        type="file"
                        multiple
                        accept={limits.accept}
                        className="hidden"
                        onChange={(e) => {
                            const picked = Array.from(e.target.files || []);
                            setFiles((prev) => [...prev, ...picked]);
                            e.target.value = "";
                        }}
                    />
                    {state.can_attach_documents && (
                        <button
                            type="button"
                            onClick={() => fileRef.current?.click()}
                            className="inline-flex items-center gap-1.5 rounded-full border border-neutral-200 px-3 py-1.5 text-xs font-bold text-neutral-800 hover:bg-neutral-50"
                        >
                            <FaPaperclip /> Carregar ficheiro
                        </button>
                    )}
                    {files.length > 0 && (
                        <ul className="mt-2 space-y-1">
                            {files.map((f, i) => (
                                <li key={`${f.name}-${i}`} className="flex items-center gap-2 text-xs text-neutral-800">
                                    <span className="truncate" title={f.name}>{f.name}</span>
                                    <span className="text-neutral-600 shrink-0">{sizeLabel(f.size)}</span>
                                    <button type="button" onClick={() => setFiles((prev) => prev.filter((_, j) => j !== i))} className="text-neutral-600 hover:text-red-600 shrink-0" title="Tirar">
                                        <FaTimes />
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}

                    {state.can_attach_documents && documents.length > 0 && (
                        <div className="mt-3">
                            <p className="text-xs font-bold text-neutral-700 mb-1">Documentos do processo</p>
                            <div className="max-h-48 overflow-y-auto rounded-lg border border-neutral-100 divide-y divide-neutral-50">
                                {documents.map((d) => (
                                    <label key={d.id} className="flex items-center gap-2 px-3 py-1.5 text-xs text-neutral-800 cursor-pointer hover:bg-neutral-50">
                                        <input
                                            type="checkbox"
                                            checked={docIds.includes(d.id)}
                                            onChange={() => toggleDoc(d.id)}
                                            className="w-4 h-4 rounded-lg border-neutral-200 text-accent focus:ring-accent"
                                        />
                                        <span className="truncate flex-1" title={d.label}>{d.label}</span>
                                        <span className="text-neutral-600 shrink-0">{sizeLabel(d.size)}</span>
                                    </label>
                                ))}
                            </div>
                        </div>
                    )}
                    {!state.can_attach_documents && (
                        <p className="mt-2 text-xs text-neutral-600">Podes escrever ao cliente só com texto: anexar ficheiros (carregados ou do processo) é para quem vê os documentos do processo.</p>
                    )}
                    {copyWarning && (
                        <p className="mt-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800" role="alert">{copyWarning}</p>
                    )}
                    {problems.length > 0 && (
                        <ul className="mt-2 text-xs text-red-700 space-y-0.5">
                            {problems.map((p) => <li key={p}>{p}</li>)}
                        </ul>
                    )}
                </div>

                {error && <p className="mt-3 text-sm font-semibold text-red-700" role="alert">{error}</p>}

                <div className="mt-5 flex justify-end gap-2">
                    <button type="button" onClick={onClose} disabled={sending} className="px-5 py-2 rounded-lg border border-neutral-200 text-neutral-700 font-bold hover:bg-neutral-50 text-sm">Cancelar</button>
                    <button
                        type="button"
                        onClick={send}
                        disabled={sending || blocked || noHolder || !body.trim() || !subject.trim() || problems.length > 0}
                        className="bg-primary text-white px-5 py-2 rounded-lg text-sm font-bold hover:bg-primary/90 disabled:opacity-60"
                    >
                        {sending ? "A enviar…" : "Enviar"}
                    </button>
                </div>
            </div>
        </Modal>
    );
}

/**
 * O estado do compositor (titulares, documentos, recusa, caixa) e as ações
 * sobre os links e as respostas — partilhado pelo painel antigo e pela caixa
 * «Comunicação do processo» (LF-1469). `enabled` = falso não pede nada.
 */
export function useClientEmailState(proposalId, enabled = true, onChanged = null) {
    const holderNouns = useHolderNouns();
    const [state, setState] = useState(null);
    const [validating, setValidating] = useState(null);
    const [closing, setClosing] = useState(null);

    const load = useCallback(async () => {
        try {
            const res = await axios.get(route("process.client-email.state", { id: proposalId }));
            setState(res.data);
            return res.data;
        } catch {
            setState(null);
            return null;
        }
    }, [proposalId]);

    useEffect(() => {
        if (proposalId && enabled) load();
    }, [proposalId, enabled, load]);

    const validate = (docId) => {
        setValidating(docId);
        router.post(
            route("process.docs.approve-selected", { proposalId }),
            { document_ids: [docId] },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => {
                    handleToast({ message: "Documento validado.", type: "success" });
                    load();
                    onChanged?.();
                },
                onError: (errors) => handleToast({ message: "Não foi possível validar", description: Object.values(errors)[0], type: "error" }),
                onFinish: () => setValidating(null),
            }
        );
    };

    const closeLink = async (linkId) => {
        if (!window.confirm(`Fechar este link? O ${holderNouns.one} deixa de poder enviar ficheiros por ele.`)) return;
        setClosing(linkId);
        try {
            await axios.post(route("process.client-email.close-link", { id: proposalId, linkId }));
            handleToast({ message: "Link de resposta fechado.", type: "success" });
            load();
            onChanged?.();
        } catch (e) {
            handleToast({ message: "Não foi possível fechar o link", description: errorMessage(e, "Tenta de novo."), type: "error" });
        } finally {
            setClosing(null);
        }
    };

    const emails = state?.emails || [];
    const pending = emails.reduce((n, e) => n + (e.links || []).reduce((m, l) => m + (l.documents || []).filter((d) => d.review_status === "pending").length, 0), 0);

    return { state, load, validate, closeLink, validating, closing, pending };
}

/** Um documento devolvido pelo titular: nome, estado, «Ver» e «Validar». */
export function ReplyDocument({ doc, canValidate, validating, onValidate }) {
    const badge = REVIEW_LABELS[doc.review_status] || REVIEW_LABELS.pending;
    return (
        <li className="flex flex-wrap items-center gap-2">
            <span className="truncate max-w-[60%]" title={doc.name}>{doc.name}</span>
            <span className={`rounded-full px-2 py-0.5 text-[11px] font-bold ${badge.cls}`}>{badge.text}</span>
            {doc.view_url && (
                <a href={doc.view_url} target="_blank" rel="noreferrer" className="rounded-full border border-neutral-200 px-2 py-0.5 font-semibold text-neutral-700 hover:bg-neutral-50">Ver</a>
            )}
            {canValidate && onValidate && doc.review_status === "pending" && (
                <button type="button" disabled={validating === doc.id} onClick={() => onValidate(doc.id)} className="rounded-full bg-green-600 px-2.5 py-0.5 font-bold text-white hover:bg-green-700 disabled:opacity-60">
                    {validating === doc.id ? "A validar…" : "Validar"}
                </button>
            )}
        </li>
    );
}

/** Por titular: o estado do link de resposta, «Fechar link» e o que ele devolveu. */
export function ClientEmailLinks({ links = [], canValidate = false, validating = null, closing = null, onValidate = null, onClose = null }) {
    return (links || []).map((l) => (
        <div key={l.id} className="mt-1.5 rounded-lg bg-neutral-50 px-2.5 py-1.5 text-xs text-neutral-600">
            <div className="flex flex-wrap items-center gap-2">
                <span className="text-neutral-600">{replyStateLabel(l)}</span>
                {l.can_close && onClose && (
                    <button type="button" disabled={closing === l.id} onClick={() => onClose(l.id)} className="rounded-full border border-neutral-300 px-2 py-0.5 font-bold text-neutral-600 hover:bg-white disabled:opacity-60">
                        {closing === l.id ? "A fechar…" : "Fechar link"}
                    </button>
                )}
            </div>
            {(l.documents || []).length > 0 && (
                <ul className="mt-1 space-y-1">
                    {l.documents.map((d) => <ReplyDocument key={d.id} doc={d} canValidate={canValidate} validating={validating} onValidate={onValidate} />)}
                </ul>
            )}
        </div>
    ));
}

export default function ClientEmailPanel({ proposalId }) {
    const [open, setOpen] = useState(false);
    const { state, load, validate, closeLink, validating, closing, pending } = useClientEmailState(proposalId);

    if (!state) return null;
    const emails = state.emails || [];

    return (
        <div className="mb-5">
            <div className="flex flex-wrap items-center gap-2">
                <button
                    type="button"
                    onClick={async () => { await load(); setOpen(true); }}
                    className="inline-flex items-center gap-2 rounded-full bg-primary px-4 py-2 text-xs sm:text-sm font-bold text-white hover:bg-primary/90"
                >
                    <FaEnvelope /> Enviar email ao cliente
                </button>
                {pending > 0 && (
                    <span className="rounded-full bg-amber-100 px-2.5 py-1 text-xs font-bold text-amber-800">
                        {pending} {pending === 1 ? "documento assinado por validar" : "documentos assinados por validar"}
                    </span>
                )}
            </div>

            {emails.length > 0 && (
                <div className="mt-3 rounded-2xl border border-neutral-50 divide-y divide-neutral-50">
                    {emails.map((e) => (
                        <div key={e.id} className="px-3 py-2.5 text-xs text-neutral-700">
                            <p className="font-semibold text-neutral-900 break-words">{e.subject}</p>
                            <p className="break-words">
                                {e.sent_at}{e.sent_by ? ` · ${e.sent_by}` : ""} · Para: {e.to.join(", ")}
                                {e.attachments_count > 0 ? ` · ${e.attachments_count} ${e.attachments_count === 1 ? "anexo" : "anexos"}` : ""}
                            </p>
                            {e.attachments.length > 0 && <p className="text-neutral-500 break-words">📎 {e.attachments.join(", ")}</p>}
                            <ClientEmailLinks links={e.links} canValidate={state.can_validate} validating={validating} closing={closing} onValidate={validate} onClose={closeLink} />
                        </div>
                    ))}
                </div>
            )}

            <ComposeModal
                open={open}
                state={state}
                proposalId={proposalId}
                onClose={() => setOpen(false)}
                onSent={() => {
                    setOpen(false);
                    load();
                    router.reload({ preserveScroll: true, preserveState: true });
                }}
            />
        </div>
    );
}

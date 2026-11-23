import React, { useEffect, useRef, useState } from "react";
import axios from "axios";
import { router } from "@inertiajs/react";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/Components/ui/dialog";
import { Button } from "@/Components/ui/button";
import { useAskDialog } from "@/Components/AskDialog";
import { handleToast } from "@/Components/toast";
import { citizenCardRefusalMessage } from "@/lib/citizenCardOcr";
import { REASON_ERROR, changedPersonFields, consentBadge, displayDate, emissionCcReadLine, reasonIsValid, rejectedAlert, rgpdSendLabel } from "@/lib/insuranceRgpd";

const TONES = {
    ok: "bg-emerald-100 text-emerald-900",
    sent: "bg-blue-100 text-blue-900",
    no: "bg-red-100 text-red-900",
    pending: "bg-neutral-100 text-neutral-700",
};

const unavailable = "A leitura está indisponível. Pode corrigir os dados manualmente.";

const EDIT_REASON_ID = "insurance-person-edit-reason";
const READ_REASON_ID = "insurance-person-read-reason";

const personUrl = (name, proposalId, person, extra = {}) =>
    route(name, { id: proposalId, type: person.type, personId: person.id, ...extra });

/**
 * LF-1113 fase 1b — «Consentimento RGPD» e «Corrigir nome / data» por pessoa no
 * detalhe da proposta de seguro. O servidor decide o que cada pessoa pode fazer
 * (can_resend / can_edit / can_read_cc); aqui só se mostra. O Coordenador
 * (anonimizado) recebe o estado sem nome nem email.
 */
export default function InsurancePeopleRgpd({ proposalId, data }) {
    const [busy, setBusy] = useState(null);
    const [ask, askDialog] = useAskDialog();
    // LF-1773 (A) — the erasure waiting for the team: it may already be with Real Vida.
    const erasure = data?.erasure ?? null;
    const ERASE_ACTIONS = [
        ["not_sent", "Não foi enviada à Real Vida — apagar os dados agora", "Confirma que esta proposta não foi enviada à Real Vida? Os dados e documentos das pessoas desta proposta são apagados e não é possível anular."],
        ["insurer_withdrew", "A Real Vida retirou a proposta — apagar os dados", "Confirma que a Real Vida já retirou esta proposta? Os dados e documentos das pessoas desta proposta são apagados e não é possível anular."],
    ];
    const confirmErasure = async (choice, label, message) => {
        if (!(await ask({ title: "Apagar os dados desta proposta?", message, confirmLabel: label, tone: "danger" }))) return;
        setBusy(`erase-${choice}`);
        try {
            const { data: res } = await axios.post(route("proposal.insurance-rgpd.erase", { id: proposalId }), { choice });
            handleToast({ message: res.message, type: "success" });
            router.reload({ preserveScroll: true });
        } catch (error) {
            handleToast({ message: error?.response?.data?.message || "Não foi possível apagar os dados.", type: "error" });
        } finally {
            setBusy(null);
        }
    };
    const [editing, setEditing] = useState(null);
    const [draft, setDraft] = useState({ name: "", birth_date: "", reason: "" });
    const [editError, setEditError] = useState(null);
    const [reading, setReading] = useState(null);
    // The «no reason» error of each dialog sits under its reason field.
    const [editReasonError, setEditReasonError] = useState(null);
    const [readReasonError, setReadReasonError] = useState(null);
    // The button that opened a dialog gets the focus back when it closes (Escape, Cancelar, ×).
    const opener = useRef(null);
    const returnFocus = (event) => {
        if (opener.current?.isConnected) {
            event.preventDefault();
            opener.current.focus();
        }
    };

    if (!data) return null;
    const { people = [], consent_enabled: consentOn, edit_enabled: editOn, any_rejected: anyRejected } = data;
    if (people.length === 0) return null;

    // LF-101093 (UX review): the button is disabled while the request runs, which
    // drops the keyboard focus on <body>; it comes back once the card is usable
    // again — to the button, or to the person's state when it is gone.
    const refocusKey = useRef(null);
    const refocus = () => {
        const key = refocusKey.current;
        if (!key || (document.activeElement && document.activeElement !== document.body)) return;
        (document.getElementById(`insurance-rgpd-resend-${key}`) || document.getElementById(`insurance-rgpd-state-${key}`))?.focus();
    };
    useEffect(() => {
        if (busy === null) refocus();
    }, [busy]);

    const resend = async (person) => {
        const key = `${person.type}-${person.id}`;
        refocusKey.current = key;
        setBusy(`resend-${key}`);
        const reload = () => router.reload({ preserveScroll: true, onFinish: () => { refocus(); refocusKey.current = null; } });
        try {
            const { data: res } = await axios.post(personUrl("proposal.insurance-rgpd.resend", proposalId, person));
            handleToast({ message: res.message, type: "success" });
            reload();
        } catch (error) {
            handleToast({ message: error?.response?.data?.message || "Não foi possível reenviar o pedido.", type: "error" });
            // LF-101093: a request that did not go out changed the person's state (and its reason).
            if (error?.response?.status === 422) reload();
        } finally {
            setBusy(null);
        }
    };

    const openEdit = (person, event) => {
        opener.current = event?.currentTarget ?? null;
        setEditing(person);
        setDraft({ name: person.name || "", birth_date: String(person.birth_date || "").slice(0, 10), reason: "" });
        setEditError(null);
        setEditReasonError(null);
    };

    const saveEdit = async () => {
        const fields = changedPersonFields(editing, draft);
        if (Object.keys(fields).length === 0) return setEditError("Nada a corrigir: os valores são iguais aos atuais.");
        if (!reasonIsValid(draft.reason)) {
            setEditReasonError(REASON_ERROR);
            document.getElementById(EDIT_REASON_ID)?.focus();
            return;
        }
        setBusy("edit");
        try {
            const { data: res } = await axios.post(personUrl("proposal.insurance-person.edit", proposalId, editing), { ...fields, reason: draft.reason.trim() });
            handleToast({ message: res.message, type: "success", description: res.warning });
            setEditing(null);
            router.reload({ preserveScroll: true });
        } catch (error) {
            const first = Object.values(error?.response?.data?.errors ?? {})[0]?.[0];
            setEditError(first || error?.response?.data?.message || "Não foi possível guardar a correção.");
        } finally {
            setBusy(null);
        }
    };

    // --- leitura do CC (#691): sugere, a pessoa confirma ---
    const startRead = async (person, event) => {
        opener.current = event?.currentTarget ?? null;
        setReadReasonError(null);
        setReading({ person, processing: true });
        try {
            const url = personUrl("proposal.insurance-cc-ocr.extract", proposalId, person, { documentId: person.cc_document_id });
            const { data: res } = await axios.post(url, {});
            const suggested = {};
            for (const field of ["name", "birth_date"]) {
                const s = res.suggestions?.[field];
                suggested[field] = ["readable", "low_confidence"].includes(s?.status) ? s : null;
            }
            setReading({ person, result: res, suggested, selected: {}, reason: "" });
        } catch (error) {
            setReading({ person, error: citizenCardRefusalMessage(error) || unavailable });
        }
    };

    const applyRead = async () => {
        const { person, result, suggested, selected, reason } = reading;
        const fields = Object.fromEntries(Object.keys(selected).filter((f) => selected[f] && suggested[f]).map((f) => [f, suggested[f].value]));
        if (Object.keys(fields).length === 0) return;
        if (!reasonIsValid(reason)) {
            setReadReasonError(REASON_ERROR);
            document.getElementById(READ_REASON_ID)?.focus();
            return;
        }
        setReading({ ...reading, saving: true, error: null });
        try {
            const url = personUrl("proposal.insurance-cc-ocr.confirm", proposalId, person, { documentId: person.cc_document_id });
            await axios.post(url, { fields, reason: reason.trim(), confirmed: true, revision: result.revision, document_revision: result.document_revision });
            handleToast({ message: "Correção registada.", type: "success" });
            setReading(null);
            router.reload({ preserveScroll: true });
        } catch (error) {
            setReading({ ...reading, saving: false, error: citizenCardRefusalMessage(error) || "Não foi possível aplicar. Os dados ou o documento podem ter mudado: repita a leitura." });
        }
    };

    const labels = { name: "Nome", birth_date: "Data de nascimento" };
    const shown = (field, value) => (field === "birth_date" && value ? displayDate(value) : value || "Por preencher");
    const rejectedCount = people.filter((p) => ["rejected", "withdrawn"].includes(p.state)).length;

    return (
        <div className="rounded-2xl bg-white p-4 sm:p-6 lg:p-8" data-testid="insurance-people-rgpd">
            <h2 className="mb-1 text-xl font-bold uppercase text-primary">{consentOn ? "Consentimento RGPD" : "Dados das pessoas"}</h2>
            {!(consentOn && data?.erased_on) && (
                <p className="mb-4 text-sm text-neutral-600">
                    {consentOn
                        ? "Estado do consentimento de cada pessoa. A leitura automática do CC só fica disponível depois de ela assinar."
                        : "Corrigir o nome ou a data de nascimento depois de submetida."}
                </p>
            )}

            {/* U4 — the erasure is done: one line, no anonymised details. */}
            {consentOn && data?.erased_on ? (
                <p className="rounded-lg bg-neutral-100 px-3 py-2 text-sm font-bold text-neutral-900" data-testid="insurance-rgpd-erased">Dados apagados (RGPD) a {data.erased_on}</p>
            ) : (
            <div className="divide-y divide-neutral-200">
                {people.map((person) => {
                    const badge = consentBadge(person);
                    const key = `${person.type}-${person.id}`;
                    return (
                        // Side by side only where the card is wide (full width below lg, a half column from lg): the actions stack under the text otherwise.
                        <div key={key} className="flex flex-col gap-3 py-4 sm:flex-row sm:items-start sm:justify-between lg:flex-col lg:justify-start 2xl:flex-row 2xl:justify-between">
                            <div className="min-w-0">
                                <div className="font-bold text-black">{person.name || "Cliente (Anónimo)"}</div>
                                <div className="text-xs text-neutral-600">{person.role}</div>
                                {person.email && <div className="break-all text-sm text-neutral-600">{person.email}</div>}
                                {person.birth_date && <div className="mt-1 text-sm text-neutral-700">Data de nascimento: <strong className="whitespace-nowrap">{shown("birth_date", person.birth_date)}</strong></div>}
                                {consentOn && (
                                    <div className="mt-1 flex flex-wrap items-center gap-2 text-sm text-neutral-700">
                                        Consentimento RGPD:
                                        <span id={`insurance-rgpd-state-${key}`} tabIndex={-1} className={`inline-flex rounded-full px-2.5 py-0.5 text-xs font-bold ${TONES[badge.tone]}`}>{badge.label}</span>
                                    </div>
                                )}
                                {/* LF-101093 — why the request did not go out (the relay's message); never to the coordinator. */}
                                {consentOn && person.state === "send_failed" && person.send_failure && (
                                    <p className="mt-1 break-words text-xs text-fg-negative" data-testid="insurance-rgpd-send-failure">Motivo: {person.send_failure}</p>
                                )}
                                {/* LF-1773 (D) — the person contested the emission reading: their CC copy is gone. */}
                                {consentOn && person.cc_read_contested_alert && (
                                    <p role="alert" className="mt-2 rounded-lg bg-red-100 px-3 py-2 text-sm text-red-900" data-testid="insurance-rgpd-cc-read-contested">{person.cc_read_contested_alert}</p>
                                )}
                                {/* U2 — the emission reading (confirmed / contested). */}
                                {consentOn && person.emission_read && (
                                    <div className="mt-1 text-xs font-bold text-neutral-800" data-testid="insurance-rgpd-emission-read">Leitura na emissão: {person.emission_read === "contested" ? "contestada" : "confirmada"}</div>
                                )}
                                {/* LF-1925 — only a contested wizard reading blocks the person's automatic CC reading. */}
                                {consentOn && person.cc_reading_block && person.can_edit && (
                                    <div className="mt-1 text-xs text-neutral-600">{person.cc_reading_block}</div>
                                )}
                                {/* LF-1773 — the wizard read this person's CC on the consultant's declaration. */}
                                {consentOn && person.emission_cc_read && (
                                    <div className="mt-1 text-xs text-neutral-600" data-testid="insurance-rgpd-emission-cc-read">
                                        {emissionCcReadLine(person.emission_cc_read)}
                                    </div>
                                )}
                            </div>
                            <div className="flex flex-wrap gap-2 sm:flex-col sm:items-end lg:flex-row lg:items-start 2xl:flex-col 2xl:items-end">
                                {person.can_resend && (
                                    <Button id={`insurance-rgpd-resend-${key}`} variant="secondary" size="sm" type="button" className="whitespace-nowrap" disabled={busy !== null} onClick={() => resend(person)}>
                                        {rgpdSendLabel(person, busy === `resend-${key}`)}
                                    </Button>
                                )}
                                {person.can_read_cc && (
                                    <Button variant="primary" size="sm" type="button" className="whitespace-nowrap" disabled={busy !== null} onClick={(e) => startRead(person, e)}>Ler dados do CC</Button>
                                )}
                                {person.can_edit && (
                                    <Button variant="secondary" size="sm" type="button" className="whitespace-nowrap" disabled={busy !== null} onClick={(e) => openEdit(person, e)}>Corrigir nome / data</Button>
                                )}
                            </div>
                        </div>
                    );
                })}
            </div>
            )}

            {askDialog}
            {consentOn && erasure && (
                <div role="alert" className="mt-3 rounded-lg bg-red-100 px-3 py-3 text-sm text-red-900" data-testid="insurance-rgpd-erasure-pending">
                    <strong>Dados por apagar — {erasure.role} {erasure.withdrawn ? "retirou" : "recusou"} o consentimento RGPD{erasure.date ? ` a ${erasure.date}` : ""}.</strong>
                    {erasure.can_confirm && <p className="mt-2">Se a proposta já foi enviada e a Real Vida ainda não a retirou, pede primeiro a anulação à seguradora e só depois confirma aqui.</p>}
                    {erasure.can_confirm && (
                        <div className="mt-2 flex flex-col gap-2 sm:flex-row sm:flex-wrap">
                            {ERASE_ACTIONS.map(([choice, label, message]) => (
                                <Button key={choice} variant="secondary" size="sm" type="button" disabled={busy !== null} onClick={() => confirmErasure(choice, label, message)}>
                                    {busy === `erase-${choice}` ? "A apagar…" : label}
                                </Button>
                            ))}
                        </div>
                    )}
                </div>
            )}
            {consentOn && anyRejected && !erasure && !data?.erased_on && (
                <p role="alert" className="mt-3 rounded-lg bg-red-100 px-3 py-2 text-sm text-red-900">
                    <strong>{rejectedAlert(rejectedCount)}</strong> A leitura automática do CC fica indisponível nesta proposta, para todas as pessoas. Não é possível reenviar o pedido a quem recusou.
                </p>
            )}
            {consentOn && !anyRejected && people.some((p) => p.state !== "signed" && p.can_edit) && (
                <p className="mt-3 rounded-lg bg-blue-100 px-3 py-2 text-sm text-blue-900">A leitura automática do CC de cada pessoa fica disponível quando ela assinar o consentimento.</p>
            )}

            <Dialog open={editing !== null} onOpenChange={(open) => !open && setEditing(null)}>
                <DialogContent onCloseAutoFocus={returnFocus}>
                    <DialogHeader>
                        <DialogTitle>Corrigir nome / data de nascimento</DialogTitle>
                        <DialogDescription>{editing?.name} · {editing?.role}. A alteração fica registada com o seu nome e o motivo.</DialogDescription>
                    </DialogHeader>
                    <div className="space-y-3 text-sm">
                        <label className="block font-bold text-neutral-700">Nome completo
                            <input type="text" value={draft.name} maxLength={255} onChange={(e) => setDraft({ ...draft, name: e.target.value })} className="mt-1 w-full rounded-lg border border-neutral-300 px-3 py-2 font-normal" />
                            <span className="text-xs font-normal text-neutral-500">Atual: {editing?.name}</span>
                        </label>
                        <label className="block font-bold text-neutral-700">Data de nascimento
                            <input type="date" value={draft.birth_date} onChange={(e) => setDraft({ ...draft, birth_date: e.target.value })} className="mt-1 w-full rounded-lg border border-neutral-300 px-3 py-2 font-normal" />
                            <span className="text-xs font-normal text-neutral-500">Atual: {shown("birth_date", editing?.birth_date)}</span>
                        </label>
                        <div>
                            <label htmlFor={EDIT_REASON_ID} className="block font-bold text-neutral-700">Motivo (obrigatório)</label>
                            <textarea
                                id={EDIT_REASON_ID}
                                rows={2}
                                value={draft.reason}
                                maxLength={255}
                                onChange={(e) => {
                                    setDraft({ ...draft, reason: e.target.value });
                                    if (reasonIsValid(e.target.value)) setEditReasonError(null);
                                }}
                                aria-invalid={editReasonError ? "true" : undefined}
                                aria-describedby={editReasonError ? `${EDIT_REASON_ID}-error` : undefined}
                                placeholder="Ex.: data trocada no assistente, confirmada pelo cliente por telefone"
                                className={`mt-1 w-full rounded-lg border px-3 py-2 font-normal ${editReasonError ? "border-red-600" : "border-neutral-300"}`}
                            />
                            {editReasonError && <p id={`${EDIT_REASON_ID}-error`} className="mt-1 text-xs font-bold text-red-600">{editReasonError}</p>}
                        </div>
                        <p className="rounded-lg bg-orange-100 px-3 py-2 text-orange-900">Se a proposta já foi passada à seguradora, comunique a correção à Real Vida.</p>
                        {editError && <p role="alert" className="text-sm font-bold text-red-700">{editError}</p>}
                    </div>
                    <DialogFooter>
                        <Button variant="secondary" type="button" onClick={() => setEditing(null)} disabled={busy === "edit"}>Cancelar</Button>
                        <Button variant="primary" type="button" onClick={saveEdit} disabled={busy === "edit"}>{busy === "edit" ? "A guardar…" : "Guardar correção"}</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={reading !== null} onOpenChange={(open) => !open && setReading(null)}>
                <DialogContent onCloseAutoFocus={returnFocus}>
                    <DialogHeader>
                        <DialogTitle>Dados lidos do CC · {reading?.person?.name}</DialogTitle>
                        <DialogDescription>Leitura automática com o consentimento assinado. A imagem e a leitura não ficam guardadas. Escolha o que aplicar.</DialogDescription>
                    </DialogHeader>
                    {reading?.processing && <p role="status" className="text-sm">A ler o CC…</p>}
                    {reading?.error && <p role="alert" className="text-sm font-bold text-red-700">{reading.error}</p>}
                    {reading?.result && (
                        <div className="space-y-3 text-sm">
                            {["name", "birth_date"].map((field) => {
                                const s = reading.suggested[field];
                                const current = reading.result.current?.[field];
                                // The name compares exactly (a capitals-only fix is a change, as on the server); the date by its yyyy-mm-dd.
                                const same = s && (field === "birth_date"
                                    ? String(s.value).slice(0, 10) === String(current ?? "").slice(0, 10)
                                    : String(s.value).trim().replace(/\s+/g, " ") === String(current ?? "").trim().replace(/\s+/g, " "));
                                return (
                                    <label key={field} className="flex items-start gap-2">
                                        <input type="checkbox" className="mt-1 accent-accent" disabled={!s || same || reading.saving} checked={!!reading.selected[field]}
                                            onChange={(e) => setReading({ ...reading, selected: { ...reading.selected, [field]: e.target.checked } })} />
                                        <span>
                                            <strong>{labels[field]}</strong>: na proposta «{shown(field, current)}»; lido no CC {s ? `«${shown(field, s.value)}»` : "— ilegível, não é proposto"}
                                            {s && same && <span className="text-neutral-500"> (igual à proposta)</span>}
                                            {s && !same && <span className="block text-xs text-neutral-600">{s.status === "low_confidence" ? "Leitura com baixa confiança: confirme com cuidado." : "Sugestão sujeita à sua confirmação."}</span>}
                                        </span>
                                    </label>
                                );
                            })}
                            <div>
                                <label htmlFor={READ_REASON_ID} className="block font-bold text-neutral-700">Motivo da correção</label>
                                <input
                                    id={READ_REASON_ID}
                                    type="text"
                                    maxLength={255}
                                    value={reading.reason}
                                    onChange={(e) => {
                                        setReading({ ...reading, reason: e.target.value });
                                        if (reasonIsValid(e.target.value)) setReadReasonError(null);
                                    }}
                                    aria-invalid={readReasonError ? "true" : undefined}
                                    aria-describedby={readReasonError ? `${READ_REASON_ID}-error` : undefined}
                                    className={`mt-1 w-full rounded-lg border px-3 py-2 font-normal ${readReasonError ? "border-red-600" : "border-neutral-300"}`}
                                />
                                {readReasonError && <p id={`${READ_REASON_ID}-error`} className="mt-1 text-xs font-bold text-red-600">{readReasonError}</p>}
                            </div>
                            <p className="rounded-lg bg-amber-50 px-3 py-2 text-amber-900">A correção atualiza a pessoa (e a linha gémea, quando o tomador é a 1.ª pessoa segura) e fica no registo de correções.</p>
                        </div>
                    )}
                    <DialogFooter>
                        <Button variant="secondary" type="button" onClick={() => setReading(null)} disabled={reading?.saving}>Cancelar</Button>
                        {reading?.result && (
                            <Button variant="primary" type="button" onClick={applyRead} disabled={reading.saving || !Object.values(reading.selected).some(Boolean)}>
                                {reading.saving ? "A guardar…" : "Confirmar e aplicar"}
                            </Button>
                        )}
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}

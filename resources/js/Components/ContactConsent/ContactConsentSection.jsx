import { useState } from "react";
import { router } from "@inertiajs/react";
import Modal from "@/Components/Modal";
import { Button } from "@/Components/ui/button";
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";
import YesNoToggle from "@/Components/ContactConsent/YesNoToggle";

const PILL = {
    true: { cls: "bg-surface-positive-subtle text-fg-positive", mark: "✓", text: "autorizado" },
    false: { cls: "bg-surface-negative-subtle text-fg-negative", mark: "✗", text: "não autorizado" },
    null: { cls: "bg-surface-muted text-fg-secondary", mark: "?", text: "por perguntar" },
    // LF-1773 (19/11): email is authorised until the client answers.
    default: { cls: "bg-surface-positive-subtle text-fg-positive", mark: "✓", text: "autorizado (por omissão)" },
};

// The server's sentence for both «Não» (ContactPreferences::NONE_TEAM).
const NONE_TEAM = "Mantém pelo menos uma forma de contacto. Se o cliente não quer nenhuma, cancela a proposta.";

const yesNo = (value) => (value === true ? "Sim" : value === false ? "Não" : "—");

function Pill({ label, value, byDefault = false }) {
    const p = byDefault ? PILL.default : PILL[String(value ?? null)];
    return (
        <span className={`inline-flex items-center gap-1.5 rounded-full px-3.5 py-1.5 text-sm font-bold ${p.cls}`} data-testid={`contact-consent-${label.toLowerCase()}`} data-value={byDefault ? "default" : String(value ?? null)}>
            {label} <span aria-hidden="true">{p.mark}</span> {p.text}
        </span>
    );
}

/**
 * LF-1773 — the client's authorisation to be contacted by email and WhatsApp,
 * on the policy (and proposal) page: the answer in force, where it came from,
 * «Alterar» for who may write to the client, and the history.
 */
// The host page's card and heading look, so the section matches its neighbours.
const LOOKS = {
    policy: { card: "mb-6 rounded-2xl bg-white p-6 shadow-sm", title: "text-lg font-semibold text-accent-ink" },
    // Its own card on the proposal page, under the notes and status.
    proposal: { card: "rounded-2xl bg-white p-4 sm:p-6 lg:p-8", title: "text-xl font-bold uppercase text-primary" },
};

export default function ContactConsentSection({ consent, look = "policy" }) {
    const [open, setOpen] = useState(false);
    const [email, setEmail] = useState(null);
    const [whatsapp, setWhatsapp] = useState(null);
    const [note, setNote] = useState("");
    const [error, setError] = useState(null);
    const [saving, setSaving] = useState(false);

    if (!consent) return null;

    const openDialog = () => {
        // Starts from the answer in force (email «Sim» by default until the client answers).
        setEmail(consent.email_by_default ? true : consent.email);
        setWhatsapp(consent.whatsapp);
        setNote("");
        setError(null);
        setOpen(true);
    };

    const save = (event) => {
        event.preventDefault();
        if (email === null || whatsapp === null) {
            setError("Responde às duas perguntas.");
            return;
        }
        // The team never SETS both «Não»; when the client chose both, saving
        // them unchanged (with a note) is allowed.
        if (email === false && whatsapp === false && !consent.refused_all) {
            setError(NONE_TEAM);
            return;
        }
        setSaving(true);
        router.post(consent.update_url, { email, whatsapp, note: note.trim() || null }, {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
            onError: (errors) => setError(errors.contact || errors.email || errors.whatsapp || errors.note || "Não foi possível guardar."),
            onFinish: () => setSaving(false),
        });
    };

    return (
        <section className={LOOKS[look].card} aria-labelledby="contact-consent-title" data-testid="contact-consent-section">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <h2 id="contact-consent-title" className={LOOKS[look].title}>Autorização de contacto</h2>
                {consent.can_edit && (
                    <Button type="button" variant="secondary" size="sm" className="min-h-[44px]" onClick={openDialog}>
                        Alterar
                    </Button>
                )}
            </div>

            {/* LF-1773 (W4): the RGPD erasure deleted the answers — nothing else is true to show. */}
            {consent.erased ? (
                <p className="mt-2 text-sm text-fg-secondary" data-testid="contact-consent-erased">Dados apagados (RGPD).</p>
            ) : (<>
            <div className="mt-3 flex flex-wrap gap-2">
                <Pill label="Email" value={consent.email} byDefault={consent.email_by_default} />
                <Pill label="WhatsApp" value={consent.whatsapp} />
            </div>

            {consent.refused_all && (
                <p role="alert" className="mt-3 rounded-lg bg-surface-negative-subtle px-3 py-2 text-sm font-bold text-fg-negative" data-testid="contact-consent-refused-all">
                    O cliente recusou todas as formas de contacto.
                </p>
            )}

            <p className="mt-2 text-xs text-fg-secondary" data-testid="contact-consent-origin">
                {consent.never_asked
                    ? `Proposta criada antes desta pergunta: os emails continuam a sair como até aqui.${consent.can_edit ? " Pergunta ao cliente e usa «Alterar»." : ""}`
                    : consent.origin}
            </p>
            {!consent.never_asked && !consent.client_answered && (
                <p className="mt-1 text-xs font-bold text-fg-secondary" data-testid="contact-consent-no-client-answer">Sem resposta do cliente</p>
            )}
            </>)}
            {consent.email === false && (
                <p className="mt-1 text-xs text-fg-secondary">Os emails automáticos a este cliente não são enviados.</p>
            )}

            {consent.history.length > 0 && (
                <div className="mt-5 border-t border-line-subtle pt-4">
                    <h3 className="text-sm font-bold text-fg-primary">Histórico da autorização</h3>
                    <ol className="mt-2 flex flex-col gap-2" data-testid="contact-consent-history">
                        {consent.history.map((line, index) => (
                            <li key={`${line.at}-${index}`} className="text-sm">
                                {/* A new proposal's wizard line answers only WhatsApp: email was authorised by default. */}
                                <span className="font-semibold">Email {line.email === null ? "por omissão" : yesNo(line.email)} · WhatsApp {yesNo(line.whatsapp)}</span>
                                <span className="block text-xs text-fg-secondary">
                                    {line.source_label} · {line.at_formatted}
                                    {line.note ? ` · «${line.note}»` : ""}
                                </span>
                            </li>
                        ))}
                    </ol>
                </div>
            )}

            <Modal show={open} onClose={() => !saving && setOpen(false)} maxWidth="lg" labelledBy="contact-consent-dialog-title">
                <form onSubmit={save} className="p-6" noValidate>
                    <h3 id="contact-consent-dialog-title" className="text-lg font-bold text-fg-primary">Alterar autorização de contacto</h3>
                    <p className="mt-1 text-sm text-fg-secondary">Usa isto quando o cliente te pede para mudar. Fica registado em teu nome.</p>

                    {[
                        { key: "email", label: consent.questions.email, value: email, set: setEmail },
                        { key: "whatsapp", label: consent.questions.whatsapp, value: whatsapp, set: setWhatsapp },
                    ].map((q) => (
                        <div key={q.key} className="flex flex-col gap-2 border-t border-line-subtle py-3 first-of-type:border-t-0 sm:flex-row sm:items-center sm:justify-between">
                            <span id={`contact-consent-dialog-${q.key}`} className="text-sm font-bold">{q.label}</span>
                            <YesNoToggle
                                value={q.value}
                                onChange={(v) => { q.set(v); setError(null); }}
                                labelledBy={`contact-consent-dialog-${q.key}`}
                                invalid={!!error && q.value === null}
                                disabled={saving}
                            />
                        </div>
                    ))}

                    <label htmlFor="contact-consent-note" className="mt-2 block text-sm font-bold">Nota (opcional)</label>
                    <textarea
                        id="contact-consent-note"
                        value={note}
                        maxLength={500}
                        onChange={(e) => setNote(e.target.value)}
                        placeholder="Ex.: o cliente pediu por telefone a 16/11"
                        className={cn(fieldClass({ multiline: true }), "mt-1 min-h-[72px] w-full")}
                    />

                    {error && (
                        <p role="alert" className="mt-3 inline-block rounded-lg bg-surface-negative-subtle px-3 py-1.5 text-sm font-bold text-fg-negative">{error}</p>
                    )}

                    <div className="mt-5 flex flex-wrap justify-end gap-2">
                        <Button type="button" variant="secondary" onClick={() => setOpen(false)} disabled={saving} className="min-h-[44px]">Cancelar</Button>
                        <Button type="submit" disabled={saving} className="min-h-[44px]">{saving ? "A guardar…" : "Guardar"}</Button>
                    </div>
                </form>
            </Modal>
        </section>
    );
}

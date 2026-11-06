import GenericResponsibilityLayout from "@/Layouts/GenericResponsibilityLayout";
import { router } from "@inertiajs/react";
import { useState } from "react";
import { Button } from "@/Components/ui/button";

// LF-1132 — «WhatsApp por associar»: as mensagens que o webhook não conseguiu
// ligar a um processo (whatsapp_unmatched_messages). A gestão de crédito
// associa-as a um titular (passam para a conversa do processo) ou descarta-as.

const TYPE_LABELS = {
    text: "Texto",
    image: "Imagem",
    audio: "Áudio",
    voice: "Áudio",
    video: "Vídeo",
    document: "Documento",
    sticker: "Autocolante",
    location: "Localização",
    contacts: "Contacto",
};

export const typeLabel = (type) => TYPE_LABELS[type] ?? (type || "Desconhecido");

export const formatReceivedAt = (iso) => {
    if (!iso) return "—";
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return "—";
    return d.toLocaleString("pt-PT", { timeZone: "Europe/Lisbon", dateStyle: "short", timeStyle: "short" });
};

function AssociatePanel({ message, onClose }) {
    const [q, setQ] = useState("");
    const [results, setResults] = useState(null);
    const [searching, setSearching] = useState(false);
    const [searchError, setSearchError] = useState("");
    const [selected, setSelected] = useState(null);
    const [updatePhone, setUpdatePhone] = useState(false);
    const [submitting, setSubmitting] = useState(false);

    const search = async (e) => {
        e.preventDefault();
        if (q.trim().length < 2) return;
        setSearching(true);
        setSearchError("");
        setResults(null);
        setSelected(null);
        try {
            const res = await window.axios.get(route("whatsapp-unmatched.search"), { params: { q: q.trim() } });
            setResults(res.data?.results ?? []);
        } catch {
            setSearchError("Não foi possível pesquisar. Tenta novamente.");
        } finally {
            setSearching(false);
        }
    };

    const submit = () => {
        if (!selected) return;
        setSubmitting(true);
        router.post(
            route("whatsapp-unmatched.associate", message.id),
            { account_holder_id: selected, update_phone: updatePhone },
            { preserveScroll: true, onFinish: () => setSubmitting(false), onSuccess: onClose },
        );
    };

    return (
        <div className="mt-3 border-t pt-3 space-y-3">
            <form onSubmit={search} className="flex flex-col sm:flex-row gap-2">
                <label className="sr-only" htmlFor={`wa-search-${message.id}`}>Procurar titular</label>
                <input
                    id={`wa-search-${message.id}`}
                    type="search"
                    value={q}
                    onChange={(e) => setQ(e.target.value)}
                    placeholder="N.º do processo, nome ou telefone do titular"
                    className="flex-1 rounded-lg border border-neutral-300 px-3 py-2 text-sm"
                />
                <Button type="submit" size="sm" disabled={searching || q.trim().length < 2}>
                    {searching ? "A procurar…" : "Procurar"}
                </Button>
            </form>
            {searchError && (
                <p role="alert" className="text-sm text-danger">{searchError}</p>
            )}

            {results !== null && results.length === 0 && (
                <p className="text-sm text-neutral-700">Nenhum titular encontrado nos processos que pode ver.</p>
            )}

            {results !== null && results.length > 0 && (
                <fieldset className="space-y-1">
                    <legend className="text-sm font-semibold text-neutral-900 mb-1">Escolha o titular</legend>
                    {results.map((r) => (
                        <label key={r.account_holder_id} className="flex items-start gap-2 text-sm cursor-pointer">
                            <input
                                type="radio"
                                name={`wa-holder-${message.id}`}
                                value={r.account_holder_id}
                                checked={selected === r.account_holder_id}
                                onChange={() => setSelected(r.account_holder_id)}
                                className="mt-1"
                            />
                            <span>
                                <strong>{r.name || "Titular sem nome"}</strong>
                                {r.first_holder ? " (1.º titular)" : " (2.º titular)"}
                                {" — processo "}{r.process_number ?? r.proposal_id}
                                {r.phone ? ` — telefone na ficha: ${r.phone}` : " — sem telefone na ficha"}
                            </span>
                        </label>
                    ))}
                </fieldset>
            )}

            {message.phone_usable && (
                <label className="flex items-start gap-2 text-sm">
                    <input type="checkbox" checked={updatePhone} onChange={(e) => setUpdatePhone(e.target.checked)} className="mt-1" />
                    <span>Passar a usar {message.phone} como telefone deste titular (as mensagens seguintes deste número entram sozinhas no processo)</span>
                </label>
            )}

            <div className="flex gap-2">
                <Button type="button" size="sm" onClick={submit} disabled={!selected || submitting}>
                    {submitting ? "A associar…" : "Associar ao processo"}
                </Button>
                <Button type="button" size="sm" variant="secondary" onClick={onClose}>Cancelar</Button>
            </div>
        </div>
    );
}

export default function WhatsAppUnmatched({ auth, messages, retentionDays = 90 }) {
    const rows = messages?.data ?? [];
    const [openId, setOpenId] = useState(null);

    const discard = (m) => {
        if (!window.confirm("Descartar esta mensagem? Ela é apagada e não volta a aparecer.")) return;
        router.delete(route("whatsapp-unmatched.destroy", m.id), { preserveScroll: true });
    };

    return (
        <GenericResponsibilityLayout auth={auth} headerTitle="WhatsApp por associar" title="WhatsApp por associar" news={false}>
            <div className="mt-8 py-6 lg:py-10 px-4 sm:px-8 lg:px-12 bg-white rounded-2xl space-y-6">
                <p className="text-sm text-neutral-800">
                    Mensagens que chegaram por WhatsApp e não foi possível ligar a nenhum processo — por exemplo, um
                    cliente que escreve de outro telemóvel ou um número mal escrito na ficha. Associe-as ao titular
                    certo para entrarem na conversa do processo, ou descarte o que for ruído. As que ninguém tratar
                    são apagadas ao fim de {retentionDays} dias.
                </p>

                {rows.length === 0 ? (
                    <p className="text-neutral-700">Não há mensagens à espera.</p>
                ) : (
                    <ul className="space-y-4">
                        {rows.map((m) => (
                            <li key={m.id} className="border border-neutral-200 rounded-lg p-4">
                                <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-2">
                                    <div className="space-y-1 min-w-0">
                                        <p className="text-sm text-neutral-700">
                                            {formatReceivedAt(m.received_at)} · <span className="font-semibold text-neutral-900">{m.phone || "sem número"}</span> · {typeLabel(m.message_type)} · {m.reason_label}
                                        </p>
                                        <p className="text-neutral-900 whitespace-pre-wrap break-words">
                                            {m.body ? m.body : <em className="text-neutral-600">Sem texto (o ficheiro não é guardado para números desconhecidos).</em>}
                                        </p>
                                    </div>
                                    <div className="flex gap-2 shrink-0">
                                        <Button type="button" size="sm" onClick={() => setOpenId(openId === m.id ? null : m.id)} aria-expanded={openId === m.id}>
                                            Associar
                                        </Button>
                                        <Button type="button" size="sm" variant="secondary" onClick={() => discard(m)}>
                                            Descartar
                                        </Button>
                                    </div>
                                </div>
                                {openId === m.id && <AssociatePanel message={m} onClose={() => setOpenId(null)} />}
                            </li>
                        ))}
                    </ul>
                )}

                {messages?.last_page > 1 && (
                    <nav aria-label="Paginação" className="flex justify-between text-sm">
                        <Button type="button" size="sm" variant="secondary" disabled={!messages.prev_page_url}
                            onClick={() => router.get(messages.prev_page_url, {}, { preserveScroll: true })}>
                            Anterior
                        </Button>
                        <span>Página {messages.current_page} de {messages.last_page}</span>
                        <Button type="button" size="sm" variant="secondary" disabled={!messages.next_page_url}
                            onClick={() => router.get(messages.next_page_url, {}, { preserveScroll: true })}>
                            Seguinte
                        </Button>
                    </nav>
                )}
            </div>
        </GenericResponsibilityLayout>
    );
}

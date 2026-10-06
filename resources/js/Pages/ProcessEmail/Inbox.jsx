import { useEffect, useId, useState } from "react";
import { Head, Link, router, useForm } from "@inertiajs/react";
import axios from "axios";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { handleToast, toastFlash } from "@/Components/toast";
import ReconnectBanner from "@/Components/ProcessEmail/ReconnectBanner";
import AiSummary from "@/Components/ProcessEmail/AiSummary";

// LF-100372 + LF-100393 — a caixa inteligente da gestora: ligar a SUA caixa
// @lfimovida.pt e ver, por dia e por processo, os emails dos processos dela,
// com um resumo por IA quando está ligado. Só os emails ligados a processos
// chegam aqui; o resto da caixa nunca sai do servidor de email.

function MailboxPanel({ mailbox }) {
    const [editing, setEditing] = useState(!mailbox.connected || !!mailbox.needs_reconnect);
    const [syncing, setSyncing] = useState(false);
    const form = useForm({ password: "" });

    const connect = (e) => {
        e.preventDefault();
        form.post(route("process-email.connect"), {
            preserveScroll: true,
            onSuccess: (page) => {
                form.reset("password");
                setEditing(false);
                toastFlash(page, "Caixa de email ligada.");
            },
            // A palavra-passe nunca fica no formulário depois de uma tentativa.
            onFinish: () => form.reset("password"),
        });
    };

    const disconnect = () => {
        if (!window.confirm("Desligar a caixa? A palavra-passe é apagada da plataforma e os emails deixam de ser lidos. Os emails já ligados aos processos ficam.")) return;
        router.delete(route("process-email.disconnect"), {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Caixa de email desligada."),
        });
    };

    const sync = () => {
        setSyncing(true);
        router.post(route("process-email.sync"), {}, {
            preserveScroll: true,
            // O servidor diz o que aconteceu (emails novos, leitura em curso,
            // espera depois de uma falha): sem isto o botão voltava ao normal
            // sem dizer nada.
            onSuccess: (page) => toastFlash(page, "Caixa lida."),
            onError: (errors) => handleToast({ message: errors.sync || "Não foi possível ler a caixa agora.", type: "error" }),
            onFinish: () => setSyncing(false),
        });
    };

    const failed = mailbox.status === "auth_failed";

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-below mb-6">
            <h2 className="text-primary font-extrabold text-base sm:text-lg mb-2">A tua caixa de email</h2>
            {mailbox.connected ? (
                <div className="text-sm text-gray-700 space-y-1">
                    <p>
                        <strong>{mailbox.email}</strong>{" "}
                        {failed ? (
                            <span className="font-bold text-red-700">— deixou de aceitar a palavra-passe. Volta a ligá-la.</span>
                        ) : (
                            <span className="text-emerald-700 font-semibold">— ligada</span>
                        )}
                    </p>
                    <p className="text-xs text-gray-500">
                        {mailbox.last_success_at ? `Última leitura: ${mailbox.last_success_at}.` : "À espera da primeira leitura (até um minuto)."}
                        {mailbox.last_error && !failed ? ` Última tentativa falhou: ${mailbox.last_error}.` : ""}
                    </p>
                </div>
            ) : (
                <p className="text-sm text-gray-700">
                    Liga a tua caixa <strong>{mailbox.email}</strong> para veres e responderes aos emails dos teus processos aqui.
                </p>
            )}

            {editing ? (
                <form onSubmit={connect} className="mt-3 max-w-md">
                    <label className="block text-xs font-bold text-gray-600">
                        Palavra-passe do email ({mailbox.email})
                        <input
                            type="password"
                            autoComplete="off"
                            value={form.data.password}
                            onChange={(e) => form.setData("password", e.target.value)}
                            className="mt-1 block w-full rounded-lg border-gray-300 text-sm"
                        />
                    </label>
                    {form.errors.password && <p className="mt-1 text-xs font-semibold text-red-700" role="alert">{form.errors.password}</p>}
                    <p className="mt-2 text-xs text-gray-500">
                        A ligação é testada no servidor de email ({mailbox.imap_host}) antes de ser guardada. A palavra-passe fica cifrada e nunca volta a ser mostrada;
                        ao desligar, é apagada. Só entram na plataforma os emails com o token <strong>[LF-…]</strong> de um processo teu no assunto e as respostas
                        aos emails dos processos — o resto da caixa nem é descarregado.
                    </p>
                    <div className="mt-3 flex gap-2">
                        <button type="submit" disabled={form.processing || !form.data.password} className="bg-primary text-white px-5 py-2 rounded-lg text-sm font-bold hover:bg-primary/90 disabled:opacity-60">
                            {form.processing ? "A testar a ligação…" : mailbox.connected ? "Guardar a palavra-passe nova" : "Ligar a caixa"}
                        </button>
                        {mailbox.connected && (
                            <button type="button" onClick={() => setEditing(false)} className="px-5 py-2 rounded-lg border border-gray-300 text-gray-600 font-bold hover:bg-gray-50 text-sm">Cancelar</button>
                        )}
                    </div>
                </form>
            ) : (
                <div className="mt-3 flex flex-wrap gap-2">
                    {!failed && (
                        <button type="button" onClick={sync} disabled={syncing} className="text-xs font-bold text-gray-600 border border-gray-300 rounded-full px-3 py-1.5 hover:bg-gray-50 disabled:opacity-60">
                            {syncing ? "A ler a caixa…" : "Sincronizar agora"}
                        </button>
                    )}
                    <button type="button" onClick={() => setEditing(true)} className="text-xs font-bold text-gray-600 border border-gray-300 rounded-full px-3 py-1.5 hover:bg-gray-50">
                        {failed ? "Voltar a ligar" : "Mudar a palavra-passe"}
                    </button>
                    <button type="button" onClick={disconnect} className="text-xs font-bold text-red-700 border border-red-200 rounded-full px-3 py-1.5 hover:bg-red-50">
                        Desligar
                    </button>
                </div>
            )}
        </div>
    );
}

function ProcessDayCard({ process, day, aiEnabled, aiNotice, userId }) {
    const [loading, setLoading] = useState(false);

    const summarize = async () => {
        setLoading(true);
        try {
            await axios.post(route("process.email.summarize", { id: process.proposal_id }), { day });
            router.reload({ only: ["days"], preserveScroll: true });
        } catch (e) {
            const errors = e?.response?.data?.errors;
            const msg = (errors && Object.values(errors)[0]?.[0]) || e?.response?.data?.message || "Não foi possível resumir os emails.";
            handleToast({ message: msg, type: "error" });
        } finally {
            setLoading(false);
        }
    };

    return (
        <div className="rounded-xl border border-gray-200 p-3 sm:p-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <a href={process.url} className="font-bold text-primary hover:underline">
                    Processo {process.number}{process.holder ? ` — ${process.holder}` : ""}
                </a>
                {process.unread_count > 0 && (
                    <span className="rounded-full bg-accent px-2 py-0.5 text-xs font-bold text-white">{process.unread_count} por ler</span>
                )}
            </div>

            {(process.summary || aiEnabled) && (
                <div className="mt-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">
                    {process.summary && (
                        <>
                            <p className="font-bold">Resumo da MIDA{process.summary.stale ? " — há emails novos desde este resumo" : ""}</p>
                            <p className="mt-1 whitespace-pre-wrap">{process.summary.text}</p>
                        </>
                    )}
                    {aiEnabled && (!process.summary || process.summary.stale) && (
                        <button type="button" onClick={summarize} disabled={loading} className="mt-1 font-bold underline disabled:opacity-60" title={aiNotice}>
                            {loading ? "A resumir…" : process.summary ? "Resumir de novo" : "Resumir os emails deste dia"}
                        </button>
                    )}
                </div>
            )}

            <ul className="mt-2 divide-y divide-gray-100">
                {process.emails.map((e) => (
                    <li key={e.id} className="text-sm">
                        <a href={`${process.url.split("#")[0]}#email-${e.id}`} className="-mx-2 block rounded-lg px-2 py-2 hover:bg-gray-50 focus:bg-gray-50 focus:outline-none" title="Abrir no processo">
                            <div className="flex flex-wrap items-baseline gap-x-2">
                                <span className="text-xs text-gray-500">{e.time}</span>
                                <span className={`font-semibold ${e.unread ? "text-gray-900" : "text-gray-600"}`}>
                                    {e.unread && <span className="mr-1 inline-block h-2 w-2 rounded-full bg-accent" aria-label="por ler" />}
                                    {e.direction === "out" ? "Tu" : e.from}
                                </span>
                                {e.bank_name && <span className="rounded-full bg-amber-100 px-1.5 py-0.5 text-[11px] text-amber-800">{e.bank_name}</span>}
                                {e.attachments_count > 0 && <span className="text-[11px] text-gray-500">📎 {e.attachments_count}</span>}
                            </div>
                            <p className="text-gray-800 break-words">{e.subject}</p>
                            {e.snippet && <p className="text-xs text-gray-500 break-words">{e.snippet}</p>}
                        </a>
                        {aiEnabled && !e.purged && <AiSummary userId={userId} payload={{ type: "single_email", source_type: e.source_type || "process_email", source_id: e.id }} label="Resumir com a MIDA" className="mb-2" />}
                    </li>
                ))}
            </ul>
        </div>
    );
}

export default function Inbox({ auth, mailbox, days, onlyUnread, aiEnabled, aiNotice, inboxDays, summaryPeriod = null }) {
    const markAllRead = () => router.post(route("process-email.read-all"), {}, {
        preserveScroll: true,
        onSuccess: (page) => toastFlash(page, "Emails marcados como lidos."),
    });

    return (
        <>
            <Head title="Email dos processos" />
            <AuthenticatedLayout user={auth.user} news={false}>
                <div className="py-8 px-4 sm:px-6 lg:px-8">
                    <div className="max-w-4xl mx-auto">
                        <h1 className="text-2xl sm:text-3xl font-bold text-primary mb-1">Email dos processos</h1>
                        <p className="text-sm text-gray-500 mb-6">
                            Os emails dos teus processos dos últimos {inboxDays} dias, por dia e por processo. Para responder, abre o processo.
                        </p>

                        <ReconnectBanner mailbox={mailbox} />
                        <MailboxPanel mailbox={mailbox} />

                        {aiEnabled && <MailboxSummary key={auth?.user?.id} period={summaryPeriod} userId={auth?.user?.id} />}

                        <div className="flex flex-wrap items-center justify-between gap-2 mb-3">
                            <div className="flex gap-2 text-sm">
                                <Link href={route("process-email.inbox")} className={`rounded-full px-3 py-1 font-bold ${!onlyUnread ? "bg-primary text-white" : "border border-gray-300 text-gray-600"}`}>Todos</Link>
                                <Link href={route("process-email.inbox", { por_ler: 1 })} className={`rounded-full px-3 py-1 font-bold ${onlyUnread ? "bg-primary text-white" : "border border-gray-300 text-gray-600"}`}>Só por ler</Link>
                            </div>
                            <button type="button" onClick={markAllRead} className="text-xs font-bold text-gray-600 border border-gray-300 rounded-full px-3 py-1.5 hover:bg-gray-50">
                                Marcar tudo como lido
                            </button>
                        </div>

                        {aiEnabled && (
                            <details className="mb-4 text-xs text-gray-500">
                                <summary className="inline-flex min-h-[32px] sm:min-h-0 cursor-pointer select-none items-center gap-1 font-semibold text-gray-600 hover:text-gray-800">ⓘ O que vai para a IA</summary>
                                <p className="mt-1">{aiNotice}</p>
                            </details>
                        )}

                        {days.length === 0 ? (
                            <div className="bg-white rounded-2xl p-6 shadow-below text-sm text-gray-500">
                                {onlyUnread ? "Não há emails por ler." : "Ainda não há emails dos teus processos."}
                            </div>
                        ) : (
                            <div className="space-y-6">
                                {days.map((d) => (
                                    <section key={d.day} className="bg-white rounded-2xl p-4 sm:p-6 shadow-below">
                                        <h2 className="text-primary font-extrabold text-base mb-3">{d.label}</h2>
                                        <div className="space-y-3">
                                            {d.processes.map((p) => (
                                                <ProcessDayCard key={p.proposal_id} process={p} day={d.day} aiEnabled={aiEnabled} aiNotice={aiNotice} userId={auth?.user?.id} />
                                            ))}
                                        </div>
                                    </section>
                                ))}
                            </div>
                        )}
                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}

export function MailboxSummary({ period: currentPeriod, userId = null }) {
    const [period] = useState(currentPeriod);
    useEffect(() => {
        if (!period?.snapshot || typeof window === "undefined") return;
        const url = new URL(window.location.href);
        url.searchParams.set("summary_visit", period.snapshot);
        window.history.replaceState(window.history.state, "", url);
    }, [period]);
    const localDate = (value) => {
        const date = new Date(value);
        return new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
    };
    const rangeKey = userId == null ? null : `lf-email-manual-period:${userId}:${period?.from}:${period?.to}`;
    const [range, setRange] = useState(() => {
        if (rangeKey) try {
            const saved = JSON.parse(sessionStorage.getItem(rangeKey));
            if (typeof saved?.from === "string" && typeof saved?.to === "string") return saved;
        } catch (_) {}
        return { from: period?.from ? localDate(period.from) : "", to: localDate(period?.to || Date.now()) };
    });
    const { from, to } = range;
    const setFrom = from => setRange(previous => ({ ...previous, from }));
    const setTo = to => setRange(previous => ({ ...previous, to }));
    useEffect(() => { if (rangeKey) try { sessionStorage.setItem(rangeKey, JSON.stringify(range)); } catch (_) {} }, [rangeKey, range]);
    const iso = (value) => value && Number.isFinite(new Date(value).getTime()) ? new Date(value).toISOString() : null;
    const validRange = !!iso(from) && !!iso(to) && new Date(from).getTime() < new Date(to).getTime();
    const rangeErrorId = useId();
    const rangeInvalid = !!from && !!to && !validRange;
    return <section className="mb-6 rounded-2xl bg-white p-4 shadow-below sm:p-6" aria-label="Resumo da caixa">
        <h2 className="text-primary font-extrabold text-base sm:text-lg">Resumo da caixa</h2>
        <div className="mt-4 grid min-w-0 gap-5 lg:grid-cols-2 lg:gap-6">
            <div className="min-w-0 rounded-xl border border-gray-200 bg-gray-50 p-3 sm:p-4">
                <h3 className="text-sm font-bold text-primary">Desde a última visita</h3>
                <p className="mt-1 break-words text-xs leading-relaxed text-gray-600">{period?.from ? `${new Intl.DateTimeFormat("pt-PT", { dateStyle: "medium", timeStyle: "short" }).format(new Date(period.from))} → ${new Intl.DateTimeFormat("pt-PT", { dateStyle: "medium", timeStyle: "short" }).format(new Date(period.to || new Date()))}` : "Ainda não existe uma visita anterior. Escolhe um período para criar o primeiro resumo."}</p>
                <AiSummary userId={userId} payload={{ type: "period", from: period?.from || null, to: period?.to || null }} label="Resumir novos emails com a MIDA" disabled={!period?.from || new Date(period.from).getTime() >= new Date(period.to).getTime()} className="[&_button]:w-full sm:[&_button]:w-auto" />
            </div>
            <div className="min-w-0 p-3 sm:p-4">
                <h3 className="text-sm font-bold text-primary">Outro período</h3>
                <div className="mt-2 grid min-w-0 gap-3 sm:grid-cols-2">
                    <label className="min-w-0 text-xs font-semibold text-gray-600">Desde<input type="datetime-local" value={from} onChange={e => setFrom(e.target.value)} aria-invalid={rangeInvalid || undefined} aria-describedby={rangeInvalid ? rangeErrorId : undefined} className="mt-1 block min-w-0 w-full max-w-full rounded-lg border-gray-300 text-sm focus:border-primary focus:ring-primary" /></label>
                    <label className="min-w-0 text-xs font-semibold text-gray-600">Até<input type="datetime-local" value={to} onChange={e => setTo(e.target.value)} aria-invalid={rangeInvalid || undefined} aria-describedby={rangeInvalid ? rangeErrorId : undefined} className="mt-1 block min-w-0 w-full max-w-full rounded-lg border-gray-300 text-sm focus:border-primary focus:ring-primary" /></label>
                </div>
                {rangeInvalid && <p id={rangeErrorId} className="mt-2 text-xs text-red-800">A data inicial tem de ser anterior à data final.</p>}
                <AiSummary userId={userId} payload={{ type: "period", from: iso(from), to: iso(to) }} label="Resumir período com a MIDA" disabled={!from || !to || !validRange} className="[&_button]:w-full sm:[&_button]:w-auto" />
            </div>
        </div>
        <details className="mt-4 border-t border-gray-100 pt-3 text-[11px] text-gray-600">
            <summary className="w-fit cursor-pointer rounded font-semibold focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary">O que é incluído no resumo?</summary>
            <p className="mt-2">São usados os emails visíveis dos teus processos, incluindo o fio partilhado e os envios da plataforma. Anexos não são incluídos.</p>
            <p className="mt-1">O Azure OpenAI recebe assunto e texto, sem mensagens citadas e com os dados pessoais substituídos. Os envios da plataforma podem conter apenas uma prévia.</p>
        </details>
    </section>;
}

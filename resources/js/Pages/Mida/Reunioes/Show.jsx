import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import PrimaryButton from "@/Components/PrimaryButton";
import SecondaryButton from "@/Components/SecondaryButton";
import DangerButton from "@/Components/DangerButton";
import MeetingCosts from "@/Components/Mida/MeetingCosts";
import MeetingMinutes from "@/Components/Mida/MeetingMinutes";
import { handleToast } from "@/Components/toast";
import { Head, Link, router, usePage } from "@inertiajs/react";
import { useEffect, useRef, useState } from "react";
import axios from "axios";
import { KIND_LABELS, eventTime, meetingControls, meetingDate, meetingEvents, meetingSpeakers, mergeEvents, nextTab, pollInterval, statusClass, usageRows } from "@/lib/midaMeetings";

const TABS = [["ata", "Ata"], ["transcricao", "Transcrição"], ["consumos", "Consumos"]];

// LF-100512 — uma reunião da Mida: estado, comandos (Silenciar/Ativar som,
// Sugestões, Tirar da reunião, Dizer, Simular), transcrição e decisões ao vivo
// (polling de 3 s a /estado enquanto não termina), ata e artefactos.
export default function MidaReunioesShow({ auth, meeting: initialMeeting, finance: initialFinance = null, events: initialEvents = [], has_more: initialHasMore = false, workerConfigured = false, sayMax = 600 }) {
    const { flash } = usePage().props;
    const [meeting, setMeeting] = useState(initialMeeting);
    const [finance, setFinance] = useState({ userId: auth.user.id, value: initialFinance });
    const [events, setEvents] = useState(initialEvents);
    // Uma reunião terminada com mais de uma página de eventos: «Mostrar mais».
    const [hasMore, setHasMore] = useState(initialHasMore);
    const [loadingMore, setLoadingMore] = useState(false);
    const [sayText, setSayText] = useState("");
    const [simulateText, setSimulateText] = useState("");
    const [busy, setBusy] = useState(false);
    // LF-100740: paragem pedida depois do fim, nesta página (um `blocked` não muda de estado).
    // Só com sucesso real: um erro do worker volta como redirect com flash.error (onSuccess no Inertia).
    const [stopRequestedAfterEnd, setStopRequestedAfterEnd] = useState(false);
    const [tab, setTab] = useState(initialMeeting.minutes ? "ata" : "transcricao");
    const captureRequest = useRef(null);
    const lastId = useRef(initialEvents.length ? initialEvents[initialEvents.length - 1].id : 0);

    useEffect(() => setMeeting(initialMeeting), [initialMeeting]);
    useEffect(() => setFinance({ userId: auth.user.id, value: initialFinance }), [initialFinance, initialMeeting.uuid]);

    useEffect(() => {
        if (flash?.success) handleToast({ message: flash.success, type: "success" });
        if (flash?.error) handleToast({ message: flash.error, type: "error" });
    }, [flash]);

    useEffect(() => {
        const interval = pollInterval(meeting);
        if (interval === null) return undefined;
        let stopped = false;
        const tick = async () => {
            try {
                const { data } = await axios.get(route("mida-meetings.state", meeting.uuid), { params: { after: lastId.current } });
                if (stopped) return;
                setMeeting(data.meeting);
                setFinance({ userId: auth.user.id, value: data.finance ?? null });
                if (data.events?.length) {
                    lastId.current = data.events[data.events.length - 1].id;
                    setEvents((current) => mergeEvents(current, data.events));
                }
                setHasMore(!!data.has_more);
            } catch {
                // Uma falha de rede não pára o painel: tenta outra vez daqui a 3 s.
            }
        };
        const timer = setInterval(tick, interval);
        return () => {
            stopped = true;
            clearInterval(timer);
        };
    }, [meeting?.uuid, meeting?.is_finished, meeting?.has_minutes, meeting?.minutes_retry_pending, meeting?.capture?.state, meeting?.capture?.reason, auth.user.id]);

    const showMore = async () => {
        setLoadingMore(true);
        try {
            const { data } = await axios.get(route("mida-meetings.state", meeting.uuid), { params: { after: lastId.current } });
            setFinance({ userId: auth.user.id, value: data.finance ?? null });
            if (data.events?.length) {
                lastId.current = data.events[data.events.length - 1].id;
                setEvents((current) => mergeEvents(current, data.events));
            }
            setHasMore(!!data.has_more);
        } catch {
            handleToast({ message: "Não foi possível carregar mais.", type: "error" });
        } finally {
            setLoadingMore(false);
        }
    };

    const act = (action, text = null, onDone = null) => {
        setBusy(true);
        const payload = text === null ? { action } : { action, text };
        if (["start_capture", "stop_capture"].includes(action)) payload.retry_key = captureRequest.current;
        router.post(route("mida-meetings.action", meeting.uuid), payload, {
            preserveScroll: true,
            onSuccess: (page) => onDone && onDone(page),
            onError: (errors) => handleToast({ message: errors.text || errors.action || "Não foi possível.", type: "error" }),
            onFinish: () => setBusy(false),
        });
    };

    const controlsDisabled = busy || meeting.is_finished || !workerConfigured;
    const { live: showLiveControls, stopCaptureAfterEnd, stopCaptureUnreachable } = meetingControls(meeting);
    const capture = meeting.capture || { state: "blocked", provider_confirmed: false };
    const captureConfirmed = capture.state === "capturing" && capture.provider_confirmed === true;
    const captureLabel = { requested: "Verificação pedida", joining: "A entrar sem captação", awaiting_authorization: "A aguardar autorização", authorized: "Autorização verificada", starting: "A iniciar captação", capturing: captureConfirmed ? "Captação ativa e confirmada" : "Captação por confirmar", stopping: "A parar captação", stopped: "Captação parada", closed: "Captação encerrada", blocked: "Captação bloqueada ou por confirmar" }[capture.state] || "Captação não verificada";
    const captureStart = () => { captureRequest.current ||= window.crypto?.randomUUID?.() || `${Date.now()}-${Math.random().toString(36).slice(2)}`; act("start_capture", null); };
    const captureStop = () => { captureRequest.current ||= window.crypto?.randomUUID?.() || `${Date.now()}-${Math.random().toString(36).slice(2)}`; act("stop_capture", null); };
    const { transcript, diagnostics } = meetingEvents(events);
    const speakers = meetingSpeakers(meeting.participants, events);

    return (
        <>
            <Head title={`Reunião — ${meeting.title}`} />
            <AuthenticatedLayout user={auth.user} news={false}>
                <div className="py-10">
                    <div className="max-w-6xl mx-auto px-4 sm:px-6 lg:px-8">
                        <Link href={route("mida-meetings.index")} className="text-sm font-semibold text-accent hover:underline">
                            ← Reuniões da Mida
                        </Link>

                        <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 mt-3 mb-6">
                            <div>
                                <h1 className="text-3xl font-bold text-primary">{meeting.title}</h1>
                                <p className="text-sm text-gray-600">
                                    {meeting.platform_label} · {meeting.variant_label}
                                    {meeting.requested_by ? ` · pedida por ${meeting.requested_by}` : ""}
                                    {meeting.started_at ? ` · início ${meetingDate(meeting.started_at)}` : ""}
                                    {meeting.ended_at ? ` · fim ${meetingDate(meeting.ended_at)}` : ""}
                                </p>
                            </div>
                            <span className={`self-start text-sm font-semibold px-3 py-1 rounded-full ${statusClass(meeting.status)}`}>
                                {meeting.status_label}
                            </span>
                        </div>

                        {meeting.status === "failed" && meeting.failure_reason && (
                            <p className="mb-4 rounded-md bg-red-50 border border-red-200 px-3 py-2 text-sm text-red-800" role="status">
                                <span className="font-semibold">Porque falhou: </span>{meeting.failure_reason}
                            </p>
                        )}
                        {!workerConfigured && (
                            <p className="mb-4 rounded-md bg-amber-50 border border-amber-200 px-3 py-2 text-sm text-amber-800">
                                Worker não configurado: os comandos estão desligados neste ambiente.
                            </p>
                        )}

                        <section className="bg-white rounded-lg shadow-sm p-5 mb-6" aria-label="Comandos">
                            {meeting.information && <div className="mb-4 rounded-lg border border-neutral-200 p-3 text-sm" aria-label="Informação prévia">
                                <p className="font-semibold">Informação prévia dos participantes</p>
                                <p>{meeting.information.confirmed_at ? `Declaração registada em ${meetingDate(meeting.information.confirmed_at)}.` : "Declaração por verificar."}</p>
                                <p>Avisos no perfil: {meeting.information.sent_count}/{meeting.information.internal_count}. A declaração e os avisos não autorizam, por si só, a captação.</p>
                                {meeting.information.external.length > 0 && <>
                                    <p className="mt-2 font-semibold">Aviso externo pendente: {meeting.information.external.join(", ")}</p>
                                    <p>Copie este texto para o convite ou canal previamente acordado. O envio e a evidência ainda precisam de ser verificados.</p>
                                    <textarea readOnly aria-label="Texto para aviso externo" className="mt-2 w-full rounded-lg border-neutral-300" value={meeting.information.external_notice} rows={4} />
                                </>}
                            </div>}
                            {showLiveControls ? (<>
                            <div className="mb-4 rounded-lg border border-neutral-200 px-3 py-2 text-sm" aria-label="Controlo de captação">
                                <span className="font-semibold">Estado da captação: </span>{captureLabel}
                                <p className="mt-1 text-neutral-600">Silenciar só suspende as respostas da MIDA; não para a recolha.</p>
                                {["joining", "awaiting_authorization"].includes(capture.state) && <span className="ml-2 text-neutral-600">O início da recolha ainda não foi autorizado.</span>}
                                {/* The worker stops (and when blocked, leaves the call) in these states: capture cannot restart in this generation. */}
                                {["blocked", "stopped"].includes(meeting.capture?.state) && !meeting.is_finished && <p className="mt-1 text-neutral-600">A captação não pode ser retomada nesta reunião. Para gravar, crie uma nova reunião.</p>}
                                <div className="mt-2 flex gap-2">
                                    {/* The only state the worker accepts a start from (capture-control.js start()). */}
                                    {capture.state === "awaiting_authorization" && !meeting.is_finished && <SecondaryButton type="button" disabled={busy || !workerConfigured} onClick={captureStart}>Iniciar captação</SecondaryButton>}
                                    <DangerButton type="button" disabled={busy || !workerConfigured || (!captureConfirmed && !["starting", "stopping", "blocked"].includes(capture.state))} onClick={captureStop}>Parar captação</DangerButton>
                                </div>
                            </div>
                            <div className="flex flex-wrap gap-3 mb-4">
                                {meeting.muted ? (
                                    <SecondaryButton type="button" disabled={controlsDisabled} onClick={() => act("unmute")}>
                                        Ativar som
                                    </SecondaryButton>
                                ) : (
                                    <SecondaryButton type="button" disabled={controlsDisabled} onClick={() => act("mute")}>
                                        Silenciar
                                    </SecondaryButton>
                                )}
                                <SecondaryButton
                                    type="button"
                                    disabled={controlsDisabled || !captureConfirmed}
                                    onClick={() => act(meeting.suggestions_enabled ? "suggestions_off" : "suggestions_on")}
                                >
                                    {meeting.suggestions_enabled ? "Sugestões: ligadas" : "Sugestões: desligadas"}
                                </SecondaryButton>
                                <DangerButton
                                    type="button"
                                    disabled={controlsDisabled}
                                    onClick={() => {
                                        if (window.confirm("Tirar a Mida desta reunião?")) act("leave");
                                    }}
                                >
                                    Tirar da reunião
                                </DangerButton>
                            </div>
                            <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <form
                                    onSubmit={(e) => {
                                        e.preventDefault();
                                        if (sayText.trim()) act("say", sayText.trim(), () => setSayText(""));
                                    }}
                                    className="flex gap-2"
                                >
                                    <input
                                        type="text"
                                        className="flex-1 rounded-md border-gray-300 text-sm"
                                        placeholder="Texto que a Mida diz na reunião"
                                        value={sayText}
                                        maxLength={sayMax}
                                        onChange={(e) => setSayText(e.target.value)}
                                        disabled={controlsDisabled}
                                    />
                                    <PrimaryButton type="submit" disabled={controlsDisabled || !captureConfirmed || !sayText.trim()}>
                                        Dizer
                                    </PrimaryButton>
                                </form>
                                <form
                                    onSubmit={(e) => {
                                        e.preventDefault();
                                        if (simulateText.trim()) act("simulate", simulateText.trim(), () => setSimulateText(""));
                                    }}
                                    className="flex gap-2"
                                >
                                    <input
                                        type="text"
                                        className="flex-1 rounded-md border-gray-300 text-sm"
                                        placeholder="Pergunta simulada (como se alguém falasse)"
                                        value={simulateText}
                                        maxLength={sayMax}
                                        onChange={(e) => setSimulateText(e.target.value)}
                                        disabled={controlsDisabled || !captureConfirmed}
                                    />
                                    <PrimaryButton type="submit" disabled={controlsDisabled || !captureConfirmed || !simulateText.trim()}>
                                        Simular
                                    </PrimaryButton>
                                </form>
                            </div>
                            </>) : (
                                <div className="rounded-lg border border-neutral-200 px-3 py-2 text-sm" aria-label="Reunião terminada">
                                    <p>{meeting.status === "failed" ? "A reunião falhou" : "A reunião terminou"}: os comandos ao vivo já não estão disponíveis. Os detalhes da reunião continuam abaixo.</p>
                                    {stopCaptureAfterEnd && (stopRequestedAfterEnd ? (
                                        <p className="mt-2 text-neutral-600" role="status">Paragem pedida.</p>
                                    ) : (
                                        <div className="mt-2">
                                            <p className="text-neutral-600">A captação pode ainda não ter parado: pode pedir a paragem.</p>
                                            <DangerButton type="button" className="mt-2" disabled={busy || !workerConfigured}
                                                onClick={() => { captureRequest.current ||= window.crypto?.randomUUID?.() || `${Date.now()}-${Math.random().toString(36).slice(2)}`; act("stop_capture", null, (page) => { if (!page?.props?.flash?.error) setStopRequestedAfterEnd(true); }); }}>
                                                Parar captação
                                            </DangerButton>
                                        </div>
                                    ))}
                                    {stopCaptureUnreachable && (
                                        <p className="mt-2 text-neutral-600" role="status">Não é possível interromper a captação nesta página porque a reunião já foi libertada pelo serviço. Se suspeitar que a gravação continua ativa, contacte o administrador.</p>
                                    )}
                                </div>
                            )}
                        </section>

                        <div className="grid grid-cols-1 lg:grid-cols-3 gap-6 mb-6">
                            <section className="lg:col-span-2 bg-white rounded-lg shadow-sm p-5" aria-label="Detalhe da reunião">
                                <div role="tablist" aria-label="Detalhe da reunião" className="flex gap-2 border-b border-gray-200 mb-4"
                                    onKeyDown={(e) => {
                                        const next = nextTab(TABS.map(([key]) => key), tab, e.key);
                                        if (!next) return;
                                        e.preventDefault();
                                        setTab(next);
                                        document.getElementById(`meeting-tab-${next}`)?.focus();
                                    }}>
                                    {TABS.map(([key, label]) => (
                                        <button key={key} id={`meeting-tab-${key}`} type="button" role="tab" aria-selected={tab === key} aria-controls={`meeting-panel-${key}`}
                                            tabIndex={tab === key ? 0 : -1} onClick={() => setTab(key)}
                                            className={`px-3 py-2 text-sm font-semibold -mb-px border-b-2 ${tab === key ? "border-accent text-primary" : "border-transparent text-gray-500 hover:text-primary"}`}>
                                            {label}
                                        </button>
                                    ))}
                                </div>
                                <div role="tabpanel" id="meeting-panel-ata" aria-labelledby="meeting-tab-ata" tabIndex={0} hidden={tab !== "ata"}>
                                {meeting.minutes_retry_available && workerConfigured && (
                                    <SecondaryButton type="button" disabled={busy} onClick={() => act("retry_minutes")}>
                                        {meeting.minutes_retry_pending ? "Repetir pedido de recuperação" : "Tentar gerar novamente"}
                                    </SecondaryButton>
                                )}
                            {meeting.minutes ? (
                                <MeetingMinutes text={meeting.minutes} participants={speakers.identified} title={meeting.title} />
                            ) : (
                                <p className="text-sm text-gray-500">
                                    A ata chega alguns minutos depois do fim da reunião e é enviada por email a quem pediu a reunião.
                                </p>
                            )}
                            {meeting.previous_minutes && (
                                <details className="mt-4">
                                    <summary className="text-sm font-semibold text-gray-700 cursor-pointer">Atas de sessões anteriores</summary>
                                    <MeetingMinutes text={meeting.previous_minutes} title={meeting.title} />
                                </details>
                            )}
                                </div>
                                <div role="tabpanel" id="meeting-panel-transcricao" aria-labelledby="meeting-tab-transcricao" tabIndex={0} hidden={tab !== "transcricao"}>
                                {transcript.length === 0 ? (
                                    <p className="text-sm text-gray-500">
                                        {meeting.transcript_purged_at
                                            ? `A transcrição foi apagada em ${meetingDate(meeting.transcript_purged_at)}, no fim do prazo de conservação (${meeting.transcript_days} dias depois da reunião). A ata mantém-se.`
                                            : "Ainda sem transcrição."}
                                    </p>
                                ) : (
                                    <ol className="space-y-2 max-h-[520px] overflow-y-auto text-sm">
                                        {transcript.map((e) => (
                                            <li key={e.id} className="text-gray-800">
                                                <span className="text-xs text-gray-400 mr-2">{eventTime(e.at)}</span>
                                                <span className="font-semibold mr-1">
                                                    {e.kind === "chat" ? KIND_LABELS.chat : (e.speaker || "Participante")}:
                                                </span>
                                                {e.text}
                                            </li>
                                        ))}
                                    </ol>
                                )}
                                {hasMore && meeting.is_finished && (
                                    <SecondaryButton type="button" className="mt-3" disabled={loadingMore} onClick={showMore}>
                                        Mostrar mais
                                    </SecondaryButton>
                                )}
                                </div>
                                <div role="tabpanel" id="meeting-panel-consumos" aria-labelledby="meeting-tab-consumos" tabIndex={0} hidden={tab !== "consumos"}>
                                <section className="mb-6" aria-label="Consumo">
                                    <h2 className="text-lg font-bold text-primary mb-3">Consumo</h2>
                                    {usageRows(meeting.usage).length === 0 ? (
                                        <p className="text-sm text-gray-500">Ainda sem dados de consumo.</p>
                                    ) : (
                                        <>
                                        {meeting.usage?.incomplete && <p className="mb-2 text-xs text-amber-700">Consumo incompleto; os valores apresentados podem ser inferiores ao real.</p>}
                                        <dl className="text-sm grid grid-cols-[1fr_auto] gap-x-3 gap-y-1">
                                            {usageRows(meeting.usage).map((row) => (
                                                <div key={row.key} className="contents">
                                                    <dt className="text-gray-600">
                                                        {row.label} <span className="text-xs text-gray-400">({row.incomplete ? "incompleto" : row.estimated ? "estimado" : "medido localmente"})</span>
                                                    </dt>
                                                    <dd className="text-right text-gray-900">{row.value}</dd>
                                                </div>
                                            ))}
                                        </dl>
                                        </>
                                    )}
                                </section>
                                        <MeetingCosts embedded title="Custo da meeting" finance={finance.userId === auth.user.id ? finance.value : null} />
                                </div>
                            </section>
                            <div className="space-y-6 lg:order-first">
                                <section className="bg-white rounded-lg shadow-sm p-5" aria-label="Participantes">
                                    <h2 className="text-lg font-bold text-primary mb-3">Participantes</h2>
                                    <h3 className="text-sm font-semibold mb-2">Identificados pela fonte da reunião</h3>
                                    {speakers.identified.length ? (
                                        <ul className="text-sm text-gray-800 list-disc pl-5">
                                            {speakers.identified.map((p) => <li key={p}>{p}</li>)}
                                        </ul>
                                    ) : (
                                        <p className="text-sm text-gray-500">A fonte ainda não identificou participantes.</p>
                                    )}
                                    <p className="text-xs text-gray-500 mt-2">Os nomes comunicados pela fonte não verificam a identidade das pessoas.</p>
                                    {speakers.unassociated.length > 0 && (
                                        <>
                                            <h3 className="text-sm font-semibold mt-4 mb-2">Oradores ainda não associados</h3>
                                            <ul className="text-sm list-disc pl-5">{speakers.unassociated.map((name) => <li key={name}>{name}</li>)}</ul>
                                            <p className="text-xs text-gray-500 mt-2">Nomes da transcrição carregada, sem associação confirmada pela fonte.</p>
                                        </>
                                    )}
                                    {speakers.unknown && <p className="text-sm text-gray-500 mt-3">Há intervenções sem orador identificado.</p>}
                                </section>
                                <section className="bg-white rounded-lg shadow-sm p-5" aria-label="Artefactos">
                                    <h2 className="text-lg font-bold text-primary mb-3">Artefactos</h2>
                                    {/* Só o que a plataforma já tem: um link para um ficheiro que falta dava 404. */}
                                    <ul className="text-sm space-y-1">
                                        {[["minutes", "Descarregar ata (PDF)"], ["transcript", "Descarregar transcrição (PDF)"], ["recording", "Descarregar gravação"]].map(([kind, label]) => (
                                            <li key={kind}>
                                                {meeting.artifacts?.[kind] ? (
                                                    <a className="text-accent hover:underline" href={route("mida-meetings.artifact", [meeting.uuid, kind]) + (kind === "recording" ? "" : "?pdf=1")}>
                                                        {label}
                                                    </a>
                                                ) : (
                                                    <span className="text-gray-400" title="Ainda não disponível">{label}</span>
                                                )}
                                            </li>
                                        ))}
                                    </ul>
                                    <p className="text-xs text-gray-500 mt-3">
                                        A gravação fica 30 dias e a transcrição 90 dias depois do fim da reunião; a ata fica com a reunião.
                                    </p>
                                </section>
                        <details className="bg-white rounded-lg shadow-sm p-5">
                            <summary className="font-semibold text-primary cursor-pointer">Diagnóstico técnico ({diagnostics.length})</summary>
                            <p className="text-xs text-gray-500 mt-2">Eventos de execução, latências, fallbacks e erros. Não representam decisões da reunião.</p>
                            {diagnostics.length ? (
                                <ol className="mt-3 space-y-2 max-h-[360px] overflow-y-auto text-xs">
                                    {diagnostics.map((event) => <li key={event.id} className={event.kind === "error" ? "text-red-700" : "text-gray-600"}><time className="mr-2">{eventTime(event.at)}</time><span className="font-semibold">{KIND_LABELS[event.kind] || event.kind}: </span>{event.text}</li>)}
                                </ol>
                            ) : <p className="text-sm text-gray-500 mt-3">Sem eventos de diagnóstico.</p>}
                        </details>
                            </div>
                        </div>


                    </div>
                </div>
            </AuthenticatedLayout>
        </>
    );
}

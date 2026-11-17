import { router } from "@inertiajs/react";
import { useEffect, useRef, useState } from "react";
import Modal from "@/Components/Modal";
import { Button } from "@/Components/ui/button";
import { keyMessage, mouseMessage, normalisePoint, textMessages, wheelMessage } from "@/lib/portalStreamInput";

// LF-1560 (fatia 2) — «Obter automaticamente» das Finanças / Segurança Social
// na página do pedido de documentos.
//
// O cliente escolhe os documentos, autoriza, e entra ELE no portal real,
// mostrado num <canvas> a partir de um browser isolado do nosso serviço de
// sessões. O que escreve vai, evento a evento, pelo WebSocket direto para
// esse browser: esta página não guarda, não regista e não manda à plataforma
// nenhuma tecla (não há registos na consola nem analytics aqui, de propósito). Depois
// do login o ecrã apaga-se, o robô recolhe os documentos e a página mostra o
// resultado documento a documento; o que falhar carrega-se à mão em baixo.
//
// Revisão do #805 (MED-1): o start devolve um segredo deste separador que
// fica SÓ na memória deste componente (nunca em storage nem no URL) e vai
// num cabeçalho em cada pedido sobre a sessão; sem ele a plataforma responde
// 404. Por isso uma sessão aberta noutro separador não se retoma daqui:
// termina sozinha. O serviço também aceita um só WebSocket por sessão.
//
// LF-1629 (L&F meeting 05/11; André, Q1 a): «in the background» means after
// the login. The login stays live (credentials are never stored); the robot
// already collects on the service without this page. So once logged in the
// client may close the modal or the page: the session card re-reads itself
// (a plain JSON read, never an Inertia reload, which would cut an upload) and
// the closure email (LF-1628) tells the holder what came.

const POLL_MS = 3000;
// LF-1629: the page re-reads its sessions while one is still running (the modal closed, or another tab)
const PAGE_POLL_MS = 5000;
const TAB_HEADER = "X-Portal-Tab";
const withTab = (tab) => ({ headers: { [TAB_HEADER]: tab } });
// o serviço recusou esta ligação: outra já está aberta (4409) ou o bilhete é de outro separador (4403)
const NO_RECONNECT = [1000, 4403, 4409, 4410];
const NOTICES = {
    in_use: "Esta ligação ao portal já está aberta noutra página.",
    still_on_login: "Ainda estás na página de entrada do portal. Entra primeiro e depois carrega outra vez.",
};
const SHOW_DONE_BUTTON_AFTER_MS = 20000;

const STATE_LINE = {
    filed: { icon: "✅", text: "obtido e enviado à nossa equipa" },
    failed: { icon: "⚠️", text: "não foi obtido — carrega-o à mão abaixo" },
    // LF-100687: obtained, then removed (by the client or the team); «podes obtê-lo
    // outra vez abaixo» only when the page really offers it again (see SessionResult)
    removed: { icon: "✖", text: "foi removido" },
    pending: { icon: "⏳", text: "a aguardar" },
};

function SessionResult({ session, reoffered = [] }) {
    if (!session) return null;
    return (
        <ul className="mt-2 space-y-1 text-sm">
            {session.documents.map((d) => {
                const line = STATE_LINE[d.state] || STATE_LINE.pending;
                return (
                    <li key={d.doc} className={d.state === "failed" ? "text-amber-800" : "text-neutral-800"}>
                        <span aria-hidden="true">{line.icon}</span> <strong>{d.label}</strong>: {line.text}
                        {d.state === "failed" && d.note ? <span className="text-neutral-600"> ({d.note})</span> : null}
                        {d.state === "removed" && reoffered.includes(d.doc) ? " — podes obtê-lo outra vez abaixo" : null}
                    </li>
                );
            })}
        </ul>
    );
}

function OfferCard({ offer, consent, disabled, onStart, starting, agreed, onAgree }) {
    const [selected, setSelected] = useState(() => offer.docs.map((d) => d.doc));
    const toggle = (doc) => setSelected((s) => (s.includes(doc) ? s.filter((x) => x !== doc) : [...s, doc]));
    const id = `portal-${offer.holder_id}-${offer.portal}`;
    // Only what this card shows now: a document filed by an earlier session is no
    // longer offered, and sending it would make the platform refuse the whole try.
    const chosen = selected.filter((doc) => offer.docs.some((d) => d.doc === doc));
    // LF-100687 (Ricardo, 09/11/2026): the tick stays while the page is open, so a
    // second try does not ask for it again. Every start still sends the consent and
    // the platform records it per session (consent_version, LOW-7).
    const begin = () => onStart(offer, chosen);

    return (
        <div className="border border-neutral-200 rounded-lg p-4">
            <p className="font-semibold text-black">
                {offer.portal_label}
                {offer.holder_label ? <span className="font-normal text-neutral-700"> · {offer.holder_label}{offer.holder_name ? ` (${offer.holder_name})` : ""}</span> : null}
            </p>
            <fieldset className="mt-2">
                <legend className="text-sm text-neutral-700">Escolhe o que queres obter automaticamente. O que não escolheres, carregas à mão como até aqui.</legend>
                {offer.docs.map((d) => (
                    <label key={d.doc} className="flex items-center gap-2 text-sm mt-1">
                        <input type="checkbox" checked={selected.includes(d.doc)} onChange={() => toggle(d.doc)} disabled={disabled} />
                        {d.label}
                    </label>
                ))}
            </fieldset>
            <label className="flex items-start gap-2 text-xs text-neutral-700 mt-3" htmlFor={`${id}-agree`}>
                <input id={`${id}-agree`} type="checkbox" className="mt-0.5" checked={!!agreed} onChange={(e) => onAgree(e.target.checked)} disabled={disabled} />
                {/* o texto e a versão vêm da plataforma: a versão fica guardada com a sessão (LOW-7) */}
                <span>{(consent?.text || "").replace(":portal", offer.portal_label)}</span>
            </label>
            {offer.portal === "at" && (
                <p className="text-xs text-amber-800 mt-2">
                    Confirma a senha antes de entrar: a AT bloqueia o acesso depois de algumas tentativas falhadas, e cada tentativa conta.
                </p>
            )}
            <Button
                type="button"
                variant="primary"
                size="sm"
                className="mt-3"
                disabled={disabled || starting || !agreed || !consent?.version || chosen.length === 0}
                onClick={begin}
            >
                {starting ? "A abrir o portal…" : "Obter automaticamente"}
            </Button>
        </div>
    );
}

/** The live portal: canvas + an invisible text field that catches the keyboard (also on phones). */
function StreamView({ stream, onPhase, onNotice, onReconnect, senderRef, covered = false }) {
    const canvasRef = useRef(null);
    const inputRef = useRef(null);
    const wsRef = useRef(null);
    const [viewport, setViewport] = useState({ width: 1280, height: 800 });
    const [connected, setConnected] = useState(false);
    const lastMove = useRef(0);

    useEffect(() => {
        if (!stream) return undefined;
        let closedByUs = false;
        const ws = new WebSocket(stream.url);
        ws.binaryType = "blob";
        wsRef.current = ws;
        ws.onopen = () => {
            ws.send(JSON.stringify({ type: "hello", ticket: stream.ticket }));
            setConnected(true);
        };
        ws.onmessage = async (ev) => {
            if (typeof ev.data === "string") {
                let msg = null;
                try {
                    msg = JSON.parse(ev.data);
                } catch (e) {
                    return;
                }
                if (msg.type === "viewport") setViewport({ width: msg.width, height: msg.height });
                if (msg.type === "phase") onPhase(msg);
                if (msg.type === "notice") onNotice?.(msg.reason);
                return;
            }
            // a JPEG frame: drawn and dropped, never kept
            const canvas = canvasRef.current;
            if (!canvas) return;
            try {
                const bitmap = await createImageBitmap(ev.data);
                canvas.getContext("2d").drawImage(bitmap, 0, 0, canvas.width, canvas.height);
                bitmap.close?.();
            } catch (e) {
                /* a frame that does not decode is skipped */
            }
        };
        ws.onclose = (ev) => {
            setConnected(false);
            if (!closedByUs && !NO_RECONNECT.includes(ev.code)) onReconnect(ev.code);
            if (!closedByUs && (ev.code === 4403 || ev.code === 4409)) onNotice?.("in_use");
        };
        return () => {
            closedByUs = true;
            ws.close();
        };
    }, [stream]);

    const send = (msg) => {
        const ws = wsRef.current;
        if (msg && ws && ws.readyState === 1) ws.send(JSON.stringify(msg));
    };
    // the modal's «Já entrei no portal» goes down the same socket
    useEffect(() => {
        if (senderRef) senderRef.current = send;
        return () => {
            if (senderRef) senderRef.current = null;
        };
    }, []);
    const point = (e) => normalisePoint(e.clientX, e.clientY, canvasRef.current?.getBoundingClientRect());

    const onPointerDown = (e) => {
        e.preventDefault();
        inputRef.current?.focus({ preventScroll: true });
        send(mouseMessage("move", point(e)));
        send(mouseMessage("down", point(e), e.button, e.detail));
    };
    const onPointerUp = (e) => send(mouseMessage("up", point(e), e.button, e.detail));
    const onPointerMove = (e) => {
        const now = Date.now();
        if (now - lastMove.current < 40) return; // ~25/s is plenty for hovering
        lastMove.current = now;
        send(mouseMessage("move", point(e)));
    };
    const onWheel = (e) => send(wheelMessage(point(e), e.deltaX, e.deltaY));
    const onKeyDown = (e) => {
        const msg = keyMessage("down", e.key, e.shiftKey);
        if (msg) {
            e.preventDefault();
            send(msg);
        }
    };
    const onKeyUp = (e) => send(keyMessage("up", e.key, e.shiftKey));
    const onInput = (e) => {
        const value = e.target.value;
        e.target.value = "";
        textMessages(value).forEach(send);
    };
    const onPaste = (e) => {
        e.preventDefault();
        textMessages(e.clipboardData?.getData("text") || "").forEach(send);
    };

    return (
        <div className="relative w-full">
            <canvas
                ref={canvasRef}
                width={viewport.width}
                height={viewport.height}
                className="w-full h-auto bg-neutral-200 rounded-lg touch-none cursor-default"
                style={covered ? { visibility: "hidden" } : undefined}
                aria-label="Portal real, mostrado a partir do nosso browser seguro. Clica para escrever."
                onPointerDown={onPointerDown}
                onPointerUp={onPointerUp}
                onPointerMove={onPointerMove}
                onWheel={onWheel}
                onContextMenu={(e) => e.preventDefault()}
            />
            {/* Keyboard catcher: emptied on every keystroke, never read back. type=password (LOW-8): no keyboard
                learning, autofill or spellcheck service on phones gets what is typed; the real field is in the portal. */}
            <input
                ref={inputRef}
                type="password"
                aria-label="Escrever no portal"
                autoComplete="off"
                autoCorrect="off"
                autoCapitalize="off"
                spellCheck={false}
                data-lpignore="true"
                data-1p-ignore="true"
                className="absolute left-0 top-0 w-px h-px opacity-0"
                onKeyDown={onKeyDown}
                onKeyUp={onKeyUp}
                onInput={onInput}
                onPaste={onPaste}
            />
            {/* LF-100686: the portal is logged in as far as we can tell: its pages are never shown (an AT
                error page included) while the service confirms; the socket stays open in case it goes back to the login */}
            {covered && (
                <div className="absolute inset-0 flex flex-col items-center justify-center gap-3 rounded-lg bg-neutral-100 text-center px-4" role="status">
                    <span className="h-6 w-6 rounded-full border-2 border-neutral-300 border-t-neutral-700 animate-spin" aria-hidden="true" />
                    <p className="text-sm text-neutral-800">A confirmar a entrada no portal…</p>
                </div>
            )}
            {!connected && <p className="text-sm text-neutral-700 mt-2">A ligar ao portal…</p>}
        </div>
    );
}

function SessionModal({ token, session, tab, stream: initialStream, onClose }) {
    const [phase, setPhase] = useState("login");
    const [notice, setNotice] = useState(null);
    const [stream, setStream] = useState(initialStream);
    const [current, setCurrent] = useState(session);
    const [ended, setEnded] = useState(null);
    const [showDone, setShowDone] = useState(false);
    const reconnects = useRef(0);
    const wsSender = useRef(null);

    useEffect(() => {
        const t = setTimeout(() => setShowDone(true), SHOW_DONE_BUTTON_AFTER_MS);
        return () => clearTimeout(t);
    }, []);

    // LF-100686: «confirming» is still the login (the screen is only covered while the service confirms the entry)
    const loginLive = phase === "login" || phase === "confirming";

    // once logged in, the platform is the source of truth: poll until the session is over
    useEffect(() => {
        if (loginLive) return undefined;
        let stop = false;
        const tick = async () => {
            try {
                const { data } = await window.axios.get(route("public.docs.portal.show", { token, uuid: session.id }), withTab(tab));
                setCurrent(data.session);
                if (!data.session.active) {
                    stop = true;
                    setPhase("finished");
                    return;
                }
            } catch (e) {
                /* try again on the next tick */
            }
            if (!stop) timer = setTimeout(tick, POLL_MS);
        };
        let timer = setTimeout(tick, 500);
        return () => {
            stop = true;
            clearTimeout(timer);
        };
    }, [loginLive]);

    const onPhase = (msg) => {
        if (msg.phase === "confirming") setPhase("confirming");
        if (msg.phase === "login") setPhase("login");
        if (msg.phase === "collecting") setPhase("collecting");
        if (msg.phase === "done") setPhase("collecting"); // the poll reads the filed result
        if (msg.phase === "ended") {
            setEnded(msg.reason || "ended");
            setPhase("collecting");
        }
    };

    const onReconnect = async () => {
        if (!loginLive || reconnects.current >= 2) return;
        reconnects.current += 1;
        try {
            const { data } = await window.axios.post(route("public.docs.portal.ticket", { token, uuid: session.id }), null, withTab(tab));
            setStream(data.stream);
        } catch (e) {
            // LF-1629: the stream could not come back — that is an end, not a login
            setEnded("connection_lost");
            setPhase("collecting");
        }
    };

    const cancel = async () => {
        try {
            const { data } = await window.axios.post(route("public.docs.portal.cancel", { token, uuid: session.id }), null, withTab(tab));
            setCurrent(data.session);
        } catch (e) {
            /* the service ends it on its own */
        }
        setPhase("finished");
    };

    // the service only accepts it once the portal really left its login page (LOW-6); otherwise it sends a notice
    const loggedIn = () => {
        setNotice(null);
        wsSender.current?.({ t: "done" });
    };

    const close = onClose;
    // LF-1629: after the login the robot works without this page; only the login itself is live
    const inBackground = phase === "collecting" && !ended;
    const closeable = !loginLive;

    return (
        <Modal show onClose={closeable ? close : () => {}} closeable={closeable} maxWidth="5xl" labelledBy="portal-session-title" panelClassName="mb-0 p-4 sm:p-6">
            <h3 id="portal-session-title" className="text-lg font-bold text-neutral-900">
                {current?.portal_label || "Portal"}
            </h3>
            {loginLive && (
                <>
                    <p className="text-sm text-neutral-700 mt-1 mb-3">
                        Entra no portal como fazes habitualmente (NIF e senha, ou o código que receberes). Este é o portal real, mostrado a partir do nosso browser
                        seguro; não vemos nem guardamos o que escreves. Assim que entrares, o ecrã fecha e nós tratamos do resto.
                    </p>
                    <StreamView stream={stream} onPhase={onPhase} onNotice={(r) => setNotice(NOTICES[r] || null)} onReconnect={onReconnect} senderRef={wsSender} covered={phase === "confirming"} />
                    {notice && <p className="text-sm text-amber-800 mt-2" role="status">{notice}</p>}
                    <div className="flex flex-wrap gap-3 mt-3">
                        <Button type="button" variant="secondary" size="sm" onClick={cancel}>Cancelar</Button>
                        {showDone && phase === "login" && (
                            <Button type="button" variant="secondary" size="sm" onClick={loggedIn}>Já entrei no portal</Button>
                        )}
                    </div>
                </>
            )}
            {phase === "collecting" && (
                <div className="mt-3" role="status">
                    {ended ? (
                        <>
                            <p className="text-sm text-neutral-800">A sessão terminou. A confirmar o que foi obtido…</p>
                            <Button type="button" variant="secondary" size="sm" className="mt-4" onClick={close}>Fechar</Button>
                        </>
                    ) : (
                        <>
                            <p className="text-sm text-neutral-800">Entraste no portal. Estamos a obter os documentos — demora normalmente menos de dois minutos.</p>
                            <p className="text-sm text-neutral-800 mt-2">
                                Já podes fechar esta página. Quando terminarmos, o resultado aparece aqui e enviamos um email ao titular com os documentos obtidos e o fecho do acesso ao portal.
                            </p>
                            <Button type="button" variant="secondary" size="sm" className="mt-4" onClick={close}>Fechar — continua em segundo plano</Button>
                        </>
                    )}
                </div>
            )}
            {phase === "finished" && (
                <div className="mt-3" role="status">
                    {current?.reason_label && <p className="text-sm text-neutral-800">{current.reason_label}</p>}
                    <SessionResult session={current} />
                    <Button type="button" variant="primary" size="sm" className="mt-4" onClick={close}>Fechar</Button>
                </div>
            )}
        </Modal>
    );
}

export default function PortalAutoFetch({ token, portalRobot, disabled = false }) {
    const [open, setOpen] = useState(null);
    const [starting, setStarting] = useState(null);
    const [error, setError] = useState(null);
    // Result cards the client closed (until the page reloads; nothing is stored in the browser).
    const [closed, setClosed] = useState([]);
    // LF-100687: the consent tick per holder and portal lives here, not in the card,
    // so it survives the card being rebuilt when its list of documents changes
    // (after a partial result, or a removed document offered again).
    const [agreedBy, setAgreedBy] = useState({});
    // LF-1629: the sessions as last re-read by the page (null = the page props are the latest)
    const [live, setLive] = useState(null);
    useEffect(() => setLive(null), [portalRobot]);
    const allSessions = live ?? portalRobot?.sessions ?? [];
    const anyActive = allSessions.some((s) => s.active);
    const modalOpen = open !== null;

    // An Inertia visit in flight (an upload, a delete, the submit): the end-of-session
    // reload waits for it, because a new visit would cancel it.
    const visiting = useRef(false);
    useEffect(() => {
        const offStart = router.on("start", () => {
            visiting.current = true;
        });
        const offFinish = router.on("finish", () => {
            visiting.current = false;
        });
        return () => {
            offStart();
            offFinish();
        };
    }, []);

    // A running session (modal closed, or another tab) is re-read every few seconds while the
    // page is visible; when it ends, the whole page reloads once so the filed documents show.
    useEffect(() => {
        if (!anyActive || modalOpen) return undefined;
        let stop = false;
        const tick = async () => {
            if (stop || document.visibilityState === "hidden") return;
            try {
                const { data } = await window.axios.get(route("public.docs.portal.index", { token }));
                if (stop) return;
                const next = data.sessions || [];
                setLive(next);
                if (!next.some((s) => s.active) && !visiting.current) router.reload({ preserveScroll: true });
            } catch (e) {
                /* try again on the next tick */
            }
        };
        const t = setInterval(tick, PAGE_POLL_MS);
        return () => {
            stop = true;
            clearInterval(t);
        };
    }, [anyActive, modalOpen, token]);

    if (!portalRobot) return null;
    const offers = portalRobot.offers || [];
    const resultKey = (s) => `${s.holder_id}:${s.portal}:${s.status}:${(s.documents || []).map((d) => `${d.doc}=${d.state}`).join(",")}`;
    const sessions = allSessions.filter((s) => s.active || !closed.includes(resultKey(s)));

    const closeModal = () => {
        setOpen(null);
        if (!visiting.current) {
            router.reload({ preserveScroll: true });
            return;
        }
        // LF-1629: a reload would cut the visit in flight (an upload), which brings the fresh
        // page itself; until then a JSON read shows the running session and starts the re-reads
        window.axios
            .get(route("public.docs.portal.index", { token }))
            .then(({ data }) => setLive(data.sessions || []))
            .catch(() => {});
    };

    const start = async (offer, docs) => {
        const key = `${offer.holder_id}:${offer.portal}`;
        setStarting(key);
        setError(null);
        try {
            const { data } = await window.axios.post(route("public.docs.portal.start", { token }), {
                holder_id: offer.holder_id,
                portal: offer.portal,
                docs,
                consent: true,
                consent_version: portalRobot.consent?.version,
            });
            // the tab secret lives only here, in memory, for as long as the modal is open
            setOpen({ session: data.session, stream: data.stream, tab: data.tab_key });
        } catch (e) {
            setError(e?.response?.data?.message || "Não foi possível abrir o portal. Podes carregar os documentos à mão.");
        } finally {
            setStarting(null);
        }
    };

    return (
        <section className="bg-white border border-neutral-100 rounded-2xl p-4 sm:p-6 shadow-sm mb-6" aria-labelledby="portal-auto-title">
            <h4 id="portal-auto-title" className="font-bold text-black text-base sm:text-lg">Obter automaticamente das Finanças e da Segurança Social</h4>
            <p className="text-sm text-neutral-700 mt-1">
                Em vez de descarregares e carregares cada documento, podes entrar tu no portal aqui mesmo e nós obtemos os documentos por ti. Ficam logo
                enviados à nossa equipa. Se algum não vier, carregas esse à mão na lista abaixo.
            </p>
            {error && <p className="text-sm text-red-700 mt-2" role="alert">{error}</p>}

            {sessions.length > 0 && (
                <div className="mt-4 space-y-3">
                    {sessions.map((s, i) => (
                        <div key={`${s.holder_id}:${s.portal}:${i}`} className="relative border border-neutral-100 rounded-lg p-3 pr-10 bg-neutral-50">
                            {!s.active && (
                                <button
                                    type="button"
                                    onClick={() => setClosed((c) => [...c, resultKey(s)])}
                                    aria-label={`Fechar o aviso de ${s.portal_label}`}
                                    title="Fechar"
                                    className="absolute top-1 right-1 inline-flex h-8 w-8 items-center justify-center rounded-full text-lg leading-none text-neutral-500 hover:bg-neutral-200 hover:text-black focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary"
                                >
                                    <span aria-hidden="true">×</span>
                                </button>
                            )}
                            <p className="text-sm font-semibold text-black">{s.portal_label}{s.active ? " — sessão aberta" : ""}</p>
                            {!s.active && s.reason_label && <p className="text-xs text-neutral-700">{s.reason_label}</p>}
                            {s.active && ["waiting", "streaming"].includes(s.status) && (
                                <p className="text-xs text-neutral-700">Se fechaste a página do portal, esta sessão termina sozinha dentro de um minuto.</p>
                            )}
                            {s.active && !["waiting", "streaming", "starting"].includes(s.status) && (
                                <p className="text-xs text-neutral-700" role="status">
                                    Estamos a obter os documentos. Podes fechar esta página: o resultado aparece aqui e enviamos um email ao titular quando terminarmos.
                                </p>
                            )}
                            <SessionResult
                                session={s}
                                reoffered={offers.filter((o) => o.holder_id === s.holder_id && o.portal === s.portal).flatMap((o) => o.docs.map((d) => d.doc))}
                            />
                        </div>
                    ))}
                </div>
            )}

            {offers.length > 0 && (
                <div className="grid gap-3 mt-4 sm:grid-cols-2">
                    {offers.map((o) => (
                        <OfferCard
                            // a different list of documents (after a session) starts the card afresh
                            key={`${o.holder_id}:${o.portal}:${o.docs.map((d) => d.doc).join(",")}`}
                            offer={o}
                            consent={portalRobot.consent}
                            disabled={disabled || sessions.some((s) => s.active)}
                            starting={starting === `${o.holder_id}:${o.portal}`}
                            onStart={start}
                            agreed={agreedBy[`${o.holder_id}:${o.portal}`]}
                            onAgree={(v) => setAgreedBy((m) => ({ ...m, [`${o.holder_id}:${o.portal}`]: v }))}
                        />
                    ))}
                </div>
            )}

            {open && <SessionModal token={token} session={open.session} tab={open.tab} stream={open.stream} onClose={closeModal} />}
        </section>
    );
}

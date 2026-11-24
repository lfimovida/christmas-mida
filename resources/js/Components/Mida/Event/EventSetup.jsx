import { FaCheck, FaPlay } from "react-icons/fa";
import { Button } from "@/Components/ui/button";
import { Card, StatusPill } from "@/Components/ui/v2";
import { cn } from "@/lib/utils";
import { SETUP_STEPS, canStart, safeVideoUrl } from "./eventChecklist.js";

// LF-1737 — a lista de preparação da página do evento (demo aprovada:
// /root/Shared/lf-team/LF-1737/demo-evento-natal.html). Só apresentação: o
// estado e as verificações vivem em Pages/Mida/Evento.jsx.

const PILL = {
    idle: { tone: "neutral", text: { net: "por verificar", sound: "por testar", mic: "por testar" } },
    checking: { tone: "info", text: { net: "a verificar…", sound: "a testar…", mic: "a ouvir…" } },
    ok: { tone: "positive", text: { net: "ligada", sound: "ok", mic: "ok" } },
    fail: { tone: "negative", text: { net: "sem ligação", sound: "falhou", mic: "falhou" } },
};

function Pill({ kind, state = "idle" }) {
    const p = PILL[state] ?? PILL.idle;
    return <StatusPill tone={p.tone} dot>{p.text[kind]}</StatusPill>;
}

/**
 * @param {{
 *   done: Record<string, boolean>,
 *   status: Record<string, {state?: string, note?: string}>,
 *   onStep: (key: string) => void,
 *   onStart: () => void,
 *   fallbackVideoUrl?: string,
 *   notice?: string,
 * }} props
 */
export default function EventSetup({ done, status = {}, onStep, onStart, fallbackVideoUrl = "", notice = "" }) {
    const ready = canStart(done);
    const video = safeVideoUrl(fallbackVideoUrl);

    return (
        <main className="mx-auto max-w-6xl px-4 py-6 sm:px-6 lg:py-8">
            <h1 className="text-2xl font-bold text-fg-primary">Preparar a Mida para o jantar</h1>
            <p className="mt-1 mb-5 text-sm text-fg-secondary">
                Qualquer pessoa da L&amp;F pode preparar: abra esta página no portátil ligado à televisão e siga os 5 passos. Leva cerca de 5 minutos.
            </p>
            {notice && (
                <p role="status" className="mb-4 rounded-lg bg-surface-caution-subtle p-3 text-sm text-fg-caution">{notice}</p>
            )}
            <div className="grid gap-5 lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                <Card title="Passos">
                    <ol className="divide-y divide-line-subtle">
                        {SETUP_STEPS.map((step, i) => {
                            const isDone = done?.[step.key] === true;
                            const checking = status[step.key]?.state === "checking";
                            return (
                                <li key={step.key} className="flex items-start gap-3 py-3">
                                    <span
                                        aria-hidden="true"
                                        className={cn(
                                            "grid h-7 w-7 shrink-0 place-items-center rounded-full border-2 text-xs font-bold",
                                            isDone ? "border-status-positive bg-status-positive text-fg-inverse" : "border-line text-fg-primary",
                                        )}
                                    >
                                        {isDone ? <FaCheck className="h-3 w-3" /> : i + 1}
                                    </span>
                                    <div className="min-w-0 flex-1">
                                        <p className="font-bold text-fg-primary">{step.title}</p>
                                        <p className="text-sm text-fg-secondary">{step.detail}</p>
                                        {status[step.key]?.note && <p className="mt-1 text-sm text-fg-secondary">{status[step.key].note}</p>}
                                    </div>
                                    <Button type="button" variant="secondary" size="sm" onClick={() => onStep?.(step.key)} disabled={checking}>
                                        {step.action}
                                    </Button>
                                </li>
                            );
                        })}
                        <li className="flex items-start gap-3 py-3">
                            <span aria-hidden="true" className="grid h-7 w-7 shrink-0 place-items-center rounded-full border-2 border-line text-xs font-bold text-fg-primary">5</span>
                            <div className="min-w-0 flex-1">
                                <p className="font-bold text-fg-primary">Ecrã inteiro</p>
                                <p className="text-sm text-fg-secondary">Carregue em «Começar»: a Mida ocupa a televisão toda.</p>
                            </div>
                            <StatusPill tone={ready ? "positive" : "neutral"}>{ready ? "pronto" : "por fazer"}</StatusPill>
                        </li>
                    </ol>
                    <Button type="button" size="lg" className="mt-3 w-full text-lg" data-testid="event-start" disabled={!ready} onClick={onStart}>
                        Começar
                    </Button>
                    <p className="mt-2 text-xs text-fg-tertiary">«Começar» fica disponível quando os passos 1 a 4 estiverem feitos.</p>
                </Card>

                <div className="space-y-5">
                    <Card title="Estado">
                        <dl className="space-y-2 text-sm">
                            <div className="flex items-center justify-between"><dt>Internet</dt><dd><Pill kind="net" state={status.net?.state} /></dd></div>
                            <div className="flex items-center justify-between"><dt>Voz da Mida</dt><dd><Pill kind="sound" state={status.sound?.state} /></dd></div>
                            <div className="flex items-center justify-between"><dt>Microfone</dt><dd><Pill kind="mic" state={status.mic?.state} /></dd></div>
                        </dl>
                    </Card>
                    <Card title="Se a internet falhar">
                        <div className="rounded-lg border border-surface-accent-muted bg-surface-accent-subtle p-3 text-sm text-fg-primary">
                            1. Mude para o router 4G/5G (o outro operador).
                            <br />
                            2. Se mesmo assim não houver rede: {video ? "carregue em «Vídeo da Mida». " : ""}o vídeo foi gravado no ensaio e também está guardado no portátil.
                        </div>
                        {video && (
                            <Button asChild variant="secondary" className="mt-3">
                                <a href={video} target="_blank" rel="noopener noreferrer">
                                    <FaPlay className="h-3 w-3" /> Vídeo da Mida
                                </a>
                            </Button>
                        )}
                    </Card>
                    <p className="text-xs text-fg-tertiary">
                        Para voltar a entrar, abra outra vez a ligação do jantar neste portátil (não é preciso palavra-passe). Nada do que se diz é gravado em áudio; os nomes ficam só nesta conversa.
                    </p>
                </div>
            </div>
        </main>
    );
}

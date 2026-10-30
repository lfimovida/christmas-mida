import { useCallback, useEffect, useId, useLayoutEffect, useRef, useState } from "react";
import { createPortal } from "react-dom";
import { balloonPosition, findAnchor, nextPresentIndex, presentSteps } from "@/lib/guidedTour";

/**
 * LF-1553 — o motor das visitas guiadas: destaca a área do passo e mostra o
 * balão «VISITA GUIADA · N DE M» com Saltar visita / Anterior / Seguinte.
 *
 * Sem biblioteca: são um recorte (a sombra enorme à volta do elemento) e um
 * balão posicionado à mão (lib/guidedTour.js → balloonPosition).
 *
 * O que não pode partir:
 *  • Um passo cuja âncora (`data-tour`) não está na página é saltado — à
 *    partida (o N de M conta só os passos presentes) e a meio (a âncora que
 *    desapareceu entretanto). Sem nenhuma âncora, a visita nem abre.
 *  • É um diálogo: role="dialog" + aria-modal, o Tab fica preso no balão, o
 *    Esc salta a visita e o foco volta a quem o tinha antes.
 *  • `hidden`: o GuidedTourMount esconde a visita (sem a perder) enquanto um
 *    modal ou o aviso de cookies estiver à frente.
 *
 * `onClose(status)`: 'seen' ao terminar, 'skipped' ao saltar (botão ou Esc),
 * null quando não havia nada para mostrar.
 */
const BALLOON_WIDTH = 360;
const PADDING = 8;

export default function GuidedTour({ tour, onClose, hidden = false }) {
    const titleId = useId();
    const bodyId = useId();
    const balloonRef = useRef(null);
    const primaryRef = useRef(null);
    const returnFocusRef = useRef(null);
    const closedRef = useRef(false);

    // Os passos presentes no momento em que a visita abre: é deles o «N de M».
    const [steps] = useState(() => (typeof document === "undefined" ? [] : presentSteps(tour?.steps, document)));
    const [index, setIndex] = useState(0);
    const [rect, setRect] = useState(null);
    const [balloon, setBalloon] = useState({ width: BALLOON_WIDTH, height: 180 });

    const close = useCallback((status) => {
        if (closedRef.current) return;
        closedRef.current = true;
        onClose?.(status);
    }, [onClose]);

    // Nada para mostrar: fecha sem gravar nada.
    useEffect(() => {
        if (steps.length === 0) close(null);
    }, [steps, close]);

    useEffect(() => {
        returnFocusRef.current = document.activeElement;
        return () => {
            const el = returnFocusRef.current;
            if (el && typeof el.focus === "function" && document.contains(el)) el.focus();
        };
    }, []);

    const go = useCallback((from, dir) => {
        const next = nextPresentIndex(steps, from, dir, document);
        if (next === -1) {
            // Para a frente, sem mais âncoras: a visita chegou ao fim.
            if (dir > 0) close("seen");
            return;
        }
        setIndex(next);
    }, [steps, close]);

    const step = steps[index];

    // Mede o elemento do passo (e volta a medir com o scroll, o resize e a
    // própria página a mexer). Se a âncora desapareceu, passa à seguinte.
    const measure = useCallback(() => {
        if (!step) return;
        const el = findAnchor(document, step.anchor);
        if (!el) {
            go(index, 1);
            return;
        }
        const r = el.getBoundingClientRect();
        setRect((old) => (old && old.top === r.top && old.left === r.left && old.width === r.width && old.height === r.height
            ? old : { top: r.top, left: r.left, width: r.width, height: r.height, bottom: r.bottom, right: r.right }));
    }, [step, index, go]);

    useLayoutEffect(() => {
        if (!step || hidden) return;
        const el = findAnchor(document, step.anchor);
        if (!el) {
            go(index, 1);
            return;
        }
        const reduce = window.matchMedia?.("(prefers-reduced-motion: reduce)")?.matches;
        el.scrollIntoView?.({ block: "center", inline: "nearest", behavior: reduce ? "auto" : "smooth" });
        measure();
    }, [step, index, hidden, go, measure]);

    useEffect(() => {
        if (!step || hidden) return undefined;
        let frame = 0;
        const schedule = () => {
            cancelAnimationFrame(frame);
            frame = requestAnimationFrame(measure);
        };
        window.addEventListener("resize", schedule);
        window.addEventListener("scroll", schedule, true);
        // A página pode mexer sozinha (uma área a abrir, um cartão a carregar).
        const timer = setInterval(measure, 500);
        return () => {
            cancelAnimationFrame(frame);
            clearInterval(timer);
            window.removeEventListener("resize", schedule);
            window.removeEventListener("scroll", schedule, true);
        };
    }, [step, hidden, measure]);

    // A altura real do balão (muda com o texto do passo) decide se cabe por
    // baixo ou por cima. Guardada num ref: só uma mudança de verdade volta a
    // desenhar, nunca um vai-e-vem entre duas medições.
    const balloonHeightRef = useRef(balloon.height);
    useLayoutEffect(() => {
        const el = balloonRef.current;
        if (!el) return;
        const h = Math.round(el.getBoundingClientRect().height);
        if (h > 0 && Math.abs(balloonHeightRef.current - h) >= 1) {
            balloonHeightRef.current = h;
            setBalloon({ width: BALLOON_WIDTH, height: h });
        }
    });

    // O foco vai para o botão principal a cada passo (Seguinte / Terminar).
    useEffect(() => {
        if (!hidden && step) primaryRef.current?.focus({ preventScroll: true });
    }, [index, hidden, step]);

    const onKeyDown = (e) => {
        if (e.key === "Escape") {
            e.preventDefault();
            e.stopPropagation();
            close("skipped");
            return;
        }
        if (e.key !== "Tab") return;
        const focusables = Array.from(balloonRef.current?.querySelectorAll("button:not([disabled])") ?? []);
        if (focusables.length === 0) return;
        const first = focusables[0];
        const last = focusables[focusables.length - 1];
        if (e.shiftKey && (document.activeElement === first || !balloonRef.current.contains(document.activeElement))) {
            e.preventDefault();
            last.focus();
        } else if (!e.shiftKey && (document.activeElement === last || !balloonRef.current.contains(document.activeElement))) {
            e.preventDefault();
            first.focus();
        }
    };

    if (!step || typeof document === "undefined") return null;

    const total = steps.length;
    const isFirst = nextPresentIndex(steps, index - 1, -1, document) === -1;
    const isLast = nextPresentIndex(steps, index + 1, 1, document) === -1;
    const viewport = { width: window.innerWidth, height: window.innerHeight };
    const hole = rect && {
        top: rect.top - PADDING,
        left: rect.left - PADDING,
        width: rect.width + PADDING * 2,
        height: rect.height + PADDING * 2,
    };
    const pos = hole
        ? balloonPosition({ ...hole, bottom: hole.top + hole.height, right: hole.left + hole.width }, balloon, viewport)
        : { top: 16, left: 16, width: Math.min(BALLOON_WIDTH, viewport.width - 32), placement: "docked" };

    return createPortal(
        <div
            data-guided-tour={tour.key}
            role="dialog"
            aria-modal="true"
            aria-labelledby={titleId}
            aria-describedby={bodyId}
            onKeyDown={onKeyDown}
            className={hidden ? "hidden" : ""}
        >
            {/* Apanha os cliques: durante a visita a página por trás não responde. */}
            <div aria-hidden="true" className="fixed inset-0 z-[70]" />
            {hole && (
                <div
                    aria-hidden="true"
                    data-guided-tour-spotlight=""
                    className="fixed z-[70] rounded-2xl ring-2 ring-accent pointer-events-none transition-all duration-200 motion-reduce:transition-none"
                    style={{
                        top: hole.top,
                        left: hole.left,
                        width: hole.width,
                        height: hole.height,
                        boxShadow: "0 0 0 9999px rgba(23, 23, 23, 0.6)",
                    }}
                />
            )}
            <div
                ref={balloonRef}
                data-guided-tour-balloon={pos.placement}
                className="fixed z-[71] rounded-2xl bg-white p-5 shadow-lg text-primary"
                style={{ top: pos.top, left: pos.left, width: pos.width }}
            >
                <p className="text-xs font-bold uppercase tracking-wide text-accent-ink">
                    Visita guiada · {index + 1} de {total}
                </p>
                <h2 id={titleId} className="mt-1 text-lg font-black">
                    {step.title}
                </h2>
                <p id={bodyId} className="mt-2 text-sm leading-relaxed text-neutral-700">
                    {step.body}
                </p>
                <div className="mt-4 flex flex-wrap items-center justify-between gap-2">
                    <button
                        type="button"
                        onClick={() => close("skipped")}
                        className="rounded-full px-2 py-1 text-sm font-semibold text-neutral-700 underline-offset-4 hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-neutral-800"
                    >
                        Saltar visita
                    </button>
                    <div className="flex items-center gap-2">
                        {!isFirst && (
                            <button
                                type="button"
                                onClick={() => go(index - 1, -1)}
                                className="min-h-10 rounded-full border border-neutral-300 bg-white px-4 py-2 text-sm font-bold text-neutral-800 hover:bg-neutral-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-neutral-800"
                            >
                                Anterior
                            </button>
                        )}
                        <button
                            ref={primaryRef}
                            type="button"
                            onClick={() => (isLast ? close("seen") : go(index + 1, 1))}
                            className="min-h-10 rounded-full bg-accent px-4 py-2 text-sm font-bold text-accent-foreground hover:bg-accent-hover focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-neutral-800"
                        >
                            {isLast ? "Terminar" : "Seguinte"}
                        </button>
                    </div>
                </div>
            </div>
        </div>,
        document.body,
    );
}

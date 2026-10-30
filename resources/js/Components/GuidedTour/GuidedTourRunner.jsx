import { useCallback, useEffect, useRef, useState } from "react";
import GuidedTour from "./GuidedTour";
import { blockingOverlay, effectiveProgress, locallyDone, pageMatches, presentSteps, rememberLocally, requestedTourKey, shouldAutoStart } from "@/lib/guidedTour";

/**
 * LF-1553 — decide QUANDO uma visita abre nesta página, sem saber de Inertia
 * nem de axios (o GuidedTourMount liga-o à página; os testes ligam-no a um
 * fixture).
 *
 *  • Pedida (`?visita=<chave>` no URL: o menu da conta, o manual, a Mida):
 *    abre se a visita for desta página.
 *  • Primeiro acesso: a visita `auto` da página abre sozinha uma vez por
 *    pessoa, e de novo quando a versão sobe (shouldAutoStart).
 *  • Nunca por cima de um modal nem do aviso de cookies: espera que a página
 *    esteja livre durante duas verificações seguidas (os pop-ups da página
 *    inicial abrem um instante depois de a página aparecer). Se um modal abrir
 *    a meio, a visita esconde-se e volta quando ele fechar.
 *  • Sem nenhuma âncora na página, não abre (e não grava nada).
 *  • O que a pessoa fechou fica também no localStorage (por pessoa, visita e
 *    versão): se a gravação no servidor falhar, a visita não volta a abrir
 *    sozinha a cada página (revisão do #793 — o 3D Designer, a quem a rota
 *    era recusada, via-a em todas as visitas).
 */
const POLL_MS = 400;
const CLEAR_CHECKS = 2;

// Visitas já fechadas neste separador: o progresso gravado só chega com os
// props da visita seguinte, e a mesma página não deve reabrir entretanto.
const closedInThisTab = new Set();

export function resetGuidedTourSession() {
    closedInThisTab.clear();
}

export default function GuidedTourRunner({ guidedTours, component, search, record, onClosed, userId = null }) {
    const [active, setActive] = useState(null);
    const [blocked, setBlocked] = useState(false);
    const clearCountRef = useRef(0);
    // O pedido do URL já tratado nesta montagem (o `?visita=` continua no URL
    // da página Inertia depois de a visita fechar; não pode reabri-la). Uma
    // nova visita Inertia — o menu outra vez — remonta a página e limpa isto.
    const handledRequestRef = useRef(null);

    const tours = guidedTours?.tours ?? {};
    const progress = guidedTours?.progress ?? {};

    // A visita que esta página quer abrir, se alguma.
    const wanted = (() => {
        const asked = requestedTourKey(search);
        if (asked && handledRequestRef.current !== asked && tours[asked] && pageMatches(tours[asked], component)) {
            return { tour: tours[asked], requested: true };
        }
        const auto = Object.values(tours).find((t) => pageMatches(t, component)
            && shouldAutoStart(t, effectiveProgress(progress[t.key], locallyDone(userId, t.key)))
            && !closedInThisTab.has(t.key));
        return auto ? { tour: auto, requested: false } : null;
    })();
    const wantedKey = wanted ? `${wanted.tour.key}|${wanted.requested}` : null;

    useEffect(() => {
        if (!wanted && !active) return undefined;
        const timer = setInterval(() => {
            const busy = blockingOverlay(document);
            setBlocked(busy);
            if (active) return;
            clearCountRef.current = busy ? 0 : clearCountRef.current + 1;
            if (clearCountRef.current < CLEAR_CHECKS) return;
            if (presentSteps(wanted.tour.steps, document).length === 0) return;
            setActive(wanted);
        }, POLL_MS);
        return () => clearInterval(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [wantedKey, active]);

    const close = useCallback((status) => {
        const current = active;
        setActive(null);
        clearCountRef.current = 0;
        if (!current) return;
        closedInThisTab.add(current.tour.key);
        if (current.requested) handledRequestRef.current = current.tour.key;
        if (status) {
            rememberLocally(userId, current.tour.key, current.tour.version);
            record?.(current.tour.key, status);
        }
        onClosed?.(current.tour.key, status);
    }, [active, record, onClosed, userId]);

    if (!active) return null;

    return <GuidedTour key={active.tour.key} tour={active.tour} onClose={close} hidden={blocked} />;
}

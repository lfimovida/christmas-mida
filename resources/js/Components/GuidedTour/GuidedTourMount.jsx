import { useCallback } from "react";
import { usePage } from "@inertiajs/react";
import GuidedTourRunner from "./GuidedTourRunner";
import { withoutTourParam } from "@/lib/guidedTour";

/**
 * LF-1553 — liga o GuidedTourRunner à página Inertia: o prop partilhado
 * `guidedTours` (null quando as visitas estão desligadas para esta pessoa), o
 * componente da página e o `?visita=` do URL. Montado no AuthenticatedLayout.
 */
export default function GuidedTourMount() {
    const { props, component, url } = usePage();
    const guidedTours = props?.guidedTours ?? null;
    const userId = props?.authUserId ?? null;
    const search = typeof url === "string" && url.includes("?") ? url.slice(url.indexOf("?")) : "";

    const record = useCallback((key, status) => {
        // Gravar é melhor esforço: uma falha só significa que a visita volta a
        // abrir no próximo acesso, nunca um erro à frente da pessoa.
        window.axios?.post(route("guided-tours.progress", key), { status }).catch(() => {});
    }, []);

    const onClosed = useCallback(() => {
        // Um recarregar a seguir não reabre a visita que a pessoa acabou de fechar.
        const clean = withoutTourParam(window.location.href);
        if (clean && clean !== window.location.pathname + window.location.search + window.location.hash) {
            // O estado do Inertia guarda o URL da página: o «voltar» também não a reabre.
            const state = window.history.state;
            window.history.replaceState(state && typeof state === "object" ? { ...state, url: clean } : state, "", clean);
        }
    }, []);

    if (!guidedTours) return null;

    return (
        <GuidedTourRunner
            guidedTours={guidedTours}
            component={component}
            search={search}
            record={record}
            userId={userId}
            onClosed={onClosed}
        />
    );
}

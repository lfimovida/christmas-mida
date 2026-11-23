import { useEffect, useRef, useState } from "react";
import { buildPannellumConfig, enhancePannellumControls, sceneKey } from "@/lib/virtualTours";

/**
 * Visualizador 360° (LF-1554) — Pannellum, vindo do npm e empacotado pelo
 * Vite: nenhum pedido a uma CDN em runtime. Carregado só quando o componente
 * aparece (import dinâmico), para a página do imóvel não pagar os ~60 KB de
 * quem nunca abre uma visita.
 *
 * `scenes` = [{ id, name, url, thumb_url }], pela ordem da visita. A primeira é
 * a de entrada. Não há setas entre divisões nesta versão: muda-se de divisão
 * pelos botões por baixo.
 *
 * LF-101088: `onStart` avisa quem monta o visualizador da primeira ação que
 * arranca o 360° (clique no botão de iniciar, ou uma divisão escolhida);
 * `largeControls` (página pública) dá 44×44 px a cada controlo do Pannellum.
 */
export default function PanoramaViewer({ scenes = [], autoLoad = false, onStart, largeControls = false, className = "" }) {
    const containerRef = useRef(null);
    const viewerRef = useRef(null);
    // Num ref para o efeito não depender do callback (recriaria o visualizador).
    const onStartRef = useRef(onStart);
    onStartRef.current = onStart;
    const [current, setCurrent] = useState(scenes[0] ? sceneKey(scenes[0]) : null);
    const [failed, setFailed] = useState(false);
    const signature = JSON.stringify(
        scenes.map(({ id, name, url, thumb_url }) => ({
            id,
            name,
            url,
            thumb_url,
        }))
    );

    useEffect(() => {
        let cancelled = false;
        let cleanupControls = () => {};
        if (!containerRef.current || scenes.length === 0) return undefined;

        Promise.all([import("pannellum/build/pannellum.js"), import("pannellum/build/pannellum.css")])
            .then(() => {
                const container = containerRef.current;
                if (cancelled || !container || !window.pannellum) return;
                const viewer = window.pannellum.viewer(container, buildPannellumConfig(scenes, { autoLoad }));
                viewer.on("scenechange", (key) => setCurrent(key));
                viewerRef.current = viewer;
                setCurrent(sceneKey(scenes[0]));

                // O Pannellum cria os controlos no construtor: já estão no DOM.
                const releaseControls = enhancePannellumControls(container);
                const loadButton = container.querySelector(".pnlm-load-button");
                const onLoadClick = () => onStartRef.current?.();
                loadButton?.addEventListener("click", onLoadClick);
                cleanupControls = () => {
                    releaseControls();
                    loadButton?.removeEventListener("click", onLoadClick);
                };
            })
            .catch(() => !cancelled && setFailed(true));

        return () => {
            cancelled = true;
            cleanupControls();
            try {
                viewerRef.current?.destroy();
            } catch {
                // o Pannellum já pode ter limpo o contentor
            }
            viewerRef.current = null;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [signature, autoLoad]);

    if (scenes.length === 0) return null;

    const goTo = (scene) => {
        const key = sceneKey(scene);
        if (viewerRef.current && key !== current) {
            viewerRef.current.loadScene(key);
            onStartRef.current?.();
        }
    };

    return (
        <div className={className}>
            <div className={`relative w-full aspect-[16/9] rounded-2xl overflow-hidden bg-neutral-900${largeControls ? " lf-pano-large-controls" : ""}`}>
                <div ref={containerRef} className="absolute inset-0" />
                {failed && (
                    <p className="absolute inset-0 flex items-center justify-center text-sm text-white p-4 text-center">
                        Não foi possível abrir o visualizador 360°. Recarregue a página e tente novamente.
                    </p>
                )}
            </div>
            {scenes.length > 1 && (
                <div className="flex gap-2 overflow-x-auto pt-3 pb-1" role="tablist" aria-label="Divisões">
                    {scenes.map((scene) => {
                        const active = sceneKey(scene) === current;
                        return (
                            <button
                                key={scene.id}
                                type="button"
                                role="tab"
                                aria-selected={active}
                                onClick={() => goTo(scene)}
                                className={`flex-shrink-0 flex items-center gap-2 rounded-full pl-1 pr-3 py-1 text-xs font-bold border transition-colors ${active ? "border-primary bg-primary text-white" : "border-neutral-200 bg-white text-neutral-700 hover:border-primary"}`}
                            >
                                {scene.thumb_url && <img src={scene.thumb_url} alt="" className="h-7 w-14 object-cover rounded-full" loading="lazy" />}
                                {scene.name}
                            </button>
                        );
                    })}
                </div>
            )}
        </div>
    );
}

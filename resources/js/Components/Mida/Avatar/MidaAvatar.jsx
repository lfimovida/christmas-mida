import { Component, Suspense, forwardRef, lazy, useEffect, useState } from "react";

// three.js + the R3F scene are lazy-loaded so they land in their own build
// chunk — nobody pays for that weight unless the Mida panel is actually
// opened.
const MidaAvatarScene = lazy(() => import("./MidaAvatarScene"));

const FALLBACK_SRC = "/mida/avatar/mida-fallback.png";

function supportsWebGL() {
    try {
        const canvas = document.createElement("canvas");
        return !!(canvas.getContext("webgl2") || canvas.getContext("webgl"));
    } catch {
        return false;
    }
}

function useReducedMotion() {
    const [reduced, setReduced] = useState(() => {
        if (typeof window === "undefined" || !window.matchMedia) return false;
        return window.matchMedia("(prefers-reduced-motion: reduce)").matches;
    });

    useEffect(() => {
        if (typeof window === "undefined" || !window.matchMedia) return undefined;
        const mq = window.matchMedia("(prefers-reduced-motion: reduce)");
        const onChange = (e) => setReduced(e.matches);
        mq.addEventListener?.("change", onChange);
        return () => mq.removeEventListener?.("change", onChange);
    }, []);

    return reduced;
}

/**
 * A loader error, safe to show in the admin preview: any word with a slash (URL, route, file
 * path, query string) and any long token-like run (release file hashes, keys) is cut, so no
 * route, token or storage path reaches the page.
 */
export function safeAvatarError(error) {
    const message = typeof error?.message === "string" ? error.message : "";
    const safe = message
        .replace(/\S*[\\/]\S*/g, "[ficheiro]")
        .replace(/[A-Za-z0-9_+=.-]{24,}/g, "[…]")
        .replace(/[0-9a-f]{16,}/gi, "[…]")
        .trim();
    return safe ? safe.slice(0, 160) : "Erro desconhecido.";
}

// Class component only because React error boundaries still require one
// (no hook equivalent). Catches any failure loading/rendering the 3D scene
// (bad GLB, WebGL context loss, ...) and swaps in the 2D fallback instead of
// taking down the whole Mida panel. With `showLoadError` (admin preview only)
// it also says that the 3D model did not load, and why.
export class AvatarErrorBoundary extends Component {
    constructor(props) {
        super(props);
        this.state = { hasError: false, error: null };
    }

    static getDerivedStateFromError(error) {
        return { hasError: true, error };
    }

    componentDidCatch(error) {
        console.error("MidaAvatar: 3D scene failed, falling back to static image.", error?.message);
    }

    render() {
        if (!this.state.hasError) return this.props.children;
        if (!this.props.showLoadError) return this.props.fallback;
        return <div className="flex h-full w-full flex-col items-center gap-2">
            <p role="alert" className="max-w-full rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-800">
                <strong className="font-semibold">O modelo 3D não foi carregado.</strong> A mostrar a imagem estática. Motivo: {safeAvatarError(this.state.error)}
            </p>
            <div className="min-h-0 flex-1">{this.props.fallback}</div>
        </div>;
    }
}

/**
 * Public entry point for the Mida 3D avatar. Renders a WebGL bust when
 * possible, and degrades to a static PNG when WebGL is unavailable, while
 * the scene chunk is loading, or if the scene throws.
 *
 * @param {{ state?: 'idle'|'listening'|'thinking'|'speaking', className?: string, height?: number }} props
 */
/**
 * `ref` exposes the model's imperative handle once the 3D scene is mounted:
 * { setViseme(idOrName, weight), setMorph(name, weight), applyViseme(id) }.
 * It stays null on the 2D fallback path.
 *
 * `static` forces the 2D portrait: the role has no avatar (MIDA_AVATAR_ROLES).
 * The lazy scene element is never rendered, so the three.js chunk and the
 * GLB are never fetched — not "loaded and hidden", simply absent.
 *
 * `showLoadError` (admin preview only): when the scene fails, say so and why above the fallback.
 * `onReport` (admin preview only): receives what the loaded GLB has and lacks (glbReport.js).
 */
const MidaAvatar = forwardRef(function MidaAvatar({ state = "idle", className = "", height = 220, lipSync = false, variant = "bust", static: staticOnly = false, assetUrls = null, sceneConfig = null, showLoadError = false, onReport = null }, ref) {
    const [webglOk] = useState(supportsWebGL);
    const reducedMotion = useReducedMotion();

    const fallback = (
        <img
            src={FALLBACK_SRC}
            alt="Mida"
            className="h-full w-auto max-w-full object-contain mx-auto select-none"
            draggable={false}
        />
    );

    return (
        <div
            className={`relative flex items-center justify-center overflow-hidden ${className}`}
            style={{ height }}
        >
            {webglOk && !staticOnly ? (
                <AvatarErrorBoundary key={assetUrls?.[variant] ?? variant} fallback={fallback} showLoadError={showLoadError}>
                    <Suspense fallback={fallback}>
                        <MidaAvatarScene ref={ref} state={state} reducedMotion={reducedMotion} lipSync={lipSync} variant={variant} assetUrls={assetUrls} sceneConfig={sceneConfig} onReport={onReport} />
                    </Suspense>
                </AvatarErrorBoundary>
            ) : (
                fallback
            )}
        </div>
    );
});

export default MidaAvatar;

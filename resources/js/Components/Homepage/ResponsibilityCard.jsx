import { Link } from "@inertiajs/react";

// LF-100369 G7 — um cartão que só leva à página «Em breve» não se desenha:
// no menu é uma promessa que abre uma página vazia (Produção do DE, cinco
// cartões do SuperAdmin, …). Quando a funcionalidade existir, o cartão passa
// a apontar para a rota verdadeira e volta a aparecer sozinho.
export function isComingSoonHref(href) {
    if (typeof href !== "string") return false;
    const target = typeof route === "function" ? route("coming-soon") : "/em-breve";
    const path = (u) => {
        try { return new URL(u, "http://x").pathname; } catch { return u; }
    };
    return path(href) === path(target);
}

// LF-1553 — `tourId`: a âncora da visita guiada (`data-tour`) deste cartão.
export default function ResponsibilityCard({ title, Icon, onClick, invertColors, tourId }) {
    if (isComingSoonHref(onClick)) return null;

    const cardColor = invertColors ? 'bg-white' : "bg-primary";
    const iconColor = invertColors ? 'text-accent-ink' : "text-white";
    const textColor = invertColors ? 'text-black' : "text-primary";

    // Check if onClick is an external URL (different origin)
    const isExternalUrl = (() => {
        if (typeof onClick !== 'string') return false;
        
        // If it doesn't start with http:// or https://, it's an internal route
        if (!onClick.startsWith('http://') && !onClick.startsWith('https://')) {
            return false;
        }
        
        // If it's an absolute URL, check if it's on the same origin
        try {
            const url = new URL(onClick);
            const currentOrigin = window.location.origin;
            // Only treat as external if it's a different origin
            return url.origin !== currentOrigin;
        } catch (e) {
            // If URL parsing fails, treat as external to be safe
            return true;
        }
    })();

    const cardContent = (
        <div className="flex flex-col items-center space-y-2 w-[140px] sm:w-[160px] md:w-[180px] lg:w-[192px] flex-shrink-0">
            <div className={`flex items-center justify-center w-full aspect-square rounded-2xl cursor-pointer transition-transform hover:scale-105 ${cardColor}`}>
                <Icon className={`w-12 h-12 sm:w-16 sm:h-16 md:w-20 md:h-20 ${iconColor}`} />
            </div>
            <span className={`text-xs text-center leading-tight px-1 ${textColor}`}>
                {title}
            </span>
        </div>
    );

    // Use regular anchor for external URLs, Inertia Link for internal routes
    if (isExternalUrl) {
        return (
            <a href={onClick} target="_blank" rel="noopener noreferrer" data-tour={tourId}>
                {cardContent}
            </a>
        );
    }

    return (
        <Link href={onClick} data-tour={tourId}>
            {cardContent}
        </Link>
    );
}

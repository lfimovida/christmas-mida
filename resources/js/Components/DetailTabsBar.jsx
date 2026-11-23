// LF-100389 — the tab bar of the detail pages: credit process, real estate
// (LF-1771), insurance proposal and policy. Lives inside <Tabs> (Radix: arrow
// keys, Home/End, focus).
//
// • When the tabs do not fit (a phone, 4–7 tabs) the bar scrolls sideways and
//   says so: a fade and an arrow at the edge that still hides tabs (UX U12).
//   The arrows are a pointer aid; keyboard users move with the arrow keys.
// • The active tab is scrolled into view on load and whenever it changes.
// • Tabs are at least 44 px tall on a touch screen (U12).
// • In forced colours (Windows high contrast) the active tab keeps an outline,
//   since its dark fill is dropped there (U13).
// • `sticky` (real estate, insurance): below 1024 the bar sticks to the top when
//   scrolling (z-20, under the dialogs' z-50). The credit bar is not sticky.
// • The number beside a tab only when there is something to act on.
import { useCallback, useEffect, useRef, useState } from "react";
import { ChevronLeft, ChevronRight } from "lucide-react";
import { TabsList, TabsTrigger } from "@/Components/ui/tabs";

const TRIGGER = "px-4 gap-2 hover:text-neutral-900 data-[state=active]:bg-neutral-800 data-[state=active]:text-white [@media(pointer:coarse)]:min-h-[44px] forced-colors:data-[state=active]:outline forced-colors:data-[state=active]:outline-2 forced-colors:data-[state=active]:-outline-offset-2";

export default function DetailTabsBar({
    id,
    tabs,
    available,
    activeTab = null,
    badges = {},
    ariaLabel,
    testIdPrefix = null,
    badgeLabel = (n) => `${n} por tratar`,
    sticky = true,
}) {
    const scroller = useRef(null);
    const [edges, setEdges] = useState({ left: false, right: false });
    const availableKey = available.join(",");

    const measure = useCallback(() => {
        const el = scroller.current;
        if (!el) return;
        const left = el.scrollLeft > 1;
        const right = el.scrollLeft + el.clientWidth < el.scrollWidth - 1;
        setEdges((prev) => (prev.left === left && prev.right === right ? prev : { left, right }));
    }, []);

    useEffect(() => {
        const el = scroller.current;
        if (!el || typeof window === "undefined") return undefined;
        measure();
        el.addEventListener("scroll", measure, { passive: true });
        window.addEventListener("resize", measure);
        return () => {
            el.removeEventListener("scroll", measure);
            window.removeEventListener("resize", measure);
        };
    }, [measure, availableKey]);

    // The active tab in view, sideways only (never moves the page up or down).
    useEffect(() => {
        const el = scroller.current;
        const tab = el?.querySelector('[role="tab"][data-state="active"]');
        if (!el || !tab) return;
        const margin = 24;
        if (tab.offsetLeft < el.scrollLeft) {
            el.scrollLeft = Math.max(0, tab.offsetLeft - margin);
        } else if (tab.offsetLeft + tab.offsetWidth > el.scrollLeft + el.clientWidth) {
            el.scrollLeft = tab.offsetLeft + tab.offsetWidth - el.clientWidth + margin;
        }
        measure();
    }, [activeTab, availableKey, measure]);

    const nudge = (direction) => {
        const el = scroller.current;
        if (el) el.scrollBy({ left: direction * Math.max(120, el.clientWidth * 0.7), behavior: "smooth" });
    };

    const edge = (side) => {
        const right = side === "right";
        return (
            <div className={`pointer-events-none absolute inset-y-0 ${right ? "right-0 bg-gradient-to-l" : "left-0 bg-gradient-to-r"} flex w-12 items-center ${right ? "justify-end" : "justify-start"} from-white via-white/80 to-transparent`} data-testid={`detail-tabs-more-${side}`}>
                <button type="button" tabIndex={-1} aria-hidden="true" onClick={() => nudge(right ? 1 : -1)}
                    className="pointer-events-auto flex h-11 w-8 items-center justify-center text-neutral-700 hover:text-neutral-900">
                    {right ? <ChevronRight size={18} /> : <ChevronLeft size={18} />}
                </button>
            </div>
        );
    };

    return (
        <div id={id} className={`-mx-2 px-2 scroll-mt-4 ${sticky ? "max-lg:sticky max-lg:top-0 max-lg:z-20 max-lg:bg-secondary max-lg:py-2" : ""}`}>
            <div className="relative">
                <div ref={scroller} className="relative overflow-x-auto">
                    <TabsList aria-label={ariaLabel} className="w-max min-w-full sm:min-w-0 justify-start bg-white shadow-sm">
                        {tabs.filter((t) => available.includes(t.id)).map((t) => (
                            <TabsTrigger key={t.id} value={t.id} className={TRIGGER} {...(testIdPrefix ? { "data-testid": `${testIdPrefix}${t.id}` } : {})}>
                                {t.label}
                                {badges[t.id] > 0 && (
                                    <span className="inline-flex items-center justify-center min-w-5 h-5 px-1.5 rounded-full bg-accent text-accent-foreground text-xs font-bold" aria-label={badgeLabel(badges[t.id], t.id)}>{badges[t.id]}</span>
                                )}
                            </TabsTrigger>
                        ))}
                    </TabsList>
                </div>
                {edges.left && edge("left")}
                {edges.right && edge("right")}
            </div>
        </div>
    );
}

// LF-100773: Kbd from the 2.0 kit (Figma «Design System · Componentes», Ações e
// campos, node 703-1118). Shows a keyboard shortcut next to the action it
// triggers (⌘K on the search field, / , Esc, ↑↓).
//
// - keys: one string («⌘K») or a list of keys (["Ctrl", "K"]), each in its own
//   <kbd> inside an outer <kbd>, as HTML recommends for key combinations.
// - surface: "light" (on white/cream) | "band" (on the dark top band).
// - Desktop only: hidden under sm (Figma: «escondido no telemóvel»), because a
//   phone has no keyboard. It is also aria-hidden: the action itself should
//   carry aria-keyshortcuts, so screen readers hear the shortcut once.
// Fazer: next to the action it triggers (⌘K search, / navigate).
// Evitar: shortcuts on phone; a Kbd with no action next to it.
// 2.0 tokens (design-tokens.js semantic: surface-*, line-*, fg-*). Radius
// rounded-lg.
import { cn } from "@/lib/utils";

const SURFACES = {
    light: "border-line bg-surface-raised text-fg-secondary",
    band: "border-line-on-band bg-surface-on-band text-fg-on-band",
};

export function kbdKeys(keys) {
    const list = Array.isArray(keys) ? keys : [keys];
    return list.filter((k) => k !== null && k !== undefined && String(k).trim() !== "").map(String);
}

export default function Kbd({ keys, surface = "light", className, ...props }) {
    const list = kbdKeys(keys);
    if (list.length === 0) return null;
    return (
        <kbd
            {...props}
            aria-hidden="true"
            data-kbd={SURFACES[surface] ? surface : "light"}
            className={cn(
                "hidden h-5 min-w-5 items-center justify-center gap-0.5 rounded-lg border px-1.5 font-sans text-xs font-medium leading-none sm:inline-flex",
                SURFACES[surface] ?? SURFACES.light,
                className
            )}
        >
            {list.length === 1 ? list[0] : list.map((k, i) => <kbd key={i} className="font-sans">{k}</kbd>)}
        </kbd>
    );
}

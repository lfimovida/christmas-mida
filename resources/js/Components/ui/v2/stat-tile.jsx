// LF-100767: Stat Tile from the 2.0 kit (Figma «Design System · Componentes»,
// Dados, node 703-5345). A small number with its label, in groups of 2 to 4
// (Figma: «Em backlog · Já tratados · Em atraso · Pendentes»). Not a KPI card:
// no trend, no target, no link.
//
// - StatGrid: 2 columns on phone, `cols` (2, 3 or 4) from sm up. A <dl>.
// - StatTile: label (<dt>, caption, fg-secondary / tone ink; wraps, never cut)
//   above the value (<dd>, 2xl, tabular figures). Always inside a StatGrid
//   (it emits <dt>/<dd>).
// - tone: neutral (white with a thin border) · positive · negative · caution
//   (soft tone background, label + value in the tone ink). Unknown → neutral.
//   The label says what the number is; the colour only adds emphasis.
// Fazer: a few counts side by side. Evitar: money or long numbers (use the
// KPI card), more than 4 in a row.
// Colours: 2.0 tokens only (designTokensGuard), same pairs as StatusPill.
import { cn } from "@/lib/utils";

export const STAT_TILE_TONES = {
    neutral: { box: "border border-line-subtle bg-surface-raised", label: "text-fg-secondary", value: "text-fg-primary" },
    positive: { box: "bg-surface-positive-subtle", label: "text-fg-positive", value: "text-fg-positive" },
    negative: { box: "bg-surface-negative-subtle", label: "text-fg-negative", value: "text-fg-negative" },
    caution: { box: "bg-surface-caution-subtle", label: "text-fg-caution", value: "text-fg-caution" },
};

const COLS = { 2: "sm:grid-cols-2", 3: "sm:grid-cols-3", 4: "sm:grid-cols-4" };

export function StatGrid({ cols = 4, className, children, ...props }) {
    return (
        <dl {...props} className={cn("grid grid-cols-2 gap-3", COLS[cols] ?? COLS[4], className)}>
            {children}
        </dl>
    );
}

export function StatTile({ label, value, tone = "neutral", className, ...props }) {
    // hasOwnProperty.call e não Object.hasOwn: este rebenta no iOS < 15.4
    const key = Object.prototype.hasOwnProperty.call(STAT_TILE_TONES, tone) ? tone : "neutral";
    const t = STAT_TILE_TONES[key];
    const blank = value === null || value === undefined || value === "" || value === false || Number.isNaN(value);
    return (
        <div {...props} data-stat-tile={key} className={cn("flex min-w-0 flex-col gap-1 rounded-lg px-4 py-3", t.box, className)}>
            <dt className={cn("break-words text-xs font-medium leading-4", t.label)}>{label}</dt>
            <dd className={cn("text-2xl font-semibold leading-8 tabular-nums", t.value)}>{blank ? "—" : value}</dd>
        </div>
    );
}

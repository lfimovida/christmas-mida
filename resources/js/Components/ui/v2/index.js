// LF-1682 (Plataforma 2.0, A3) — componentes base 2.0, só com tokens 2.0
// (design-tokens.js / DESIGN.md). Ainda não usados em nenhum ecrã: entram com
// a casca (B) e as páginas iniciais (C), cada uma atrás de uma flag.
export { Card } from "./card";
export { KpiTile } from "./kpi-tile";
export { Sparkline, sparklinePoints, SPARKLINE_TONES } from "./sparkline";
export { ProgressBar, PROGRESS_TONES, clampPercent } from "./progress-bar";
export { BarColumns, barHeights } from "./bar-columns";
export { ActionRow } from "./action-row";
export { StatusPill, PILL_TONES } from "./status-pill";
export { WithAside } from "./aside";
export { FOCUS_RING } from "./focus";
export { Icon, ICONS, ICON_SIZES } from "./icons";
// LF-100728 — a tabela comum 2.0 e a sua forma de lista no telemóvel.
export { DataTable, toggleAllKeys, toggleKey, sortIconFor } from "./data-table";
export { ListRow } from "./list-row";
export { SelectBox } from "./select-box";
export { TablePager, rangeLabel } from "./table-pager";
// LF-100729 — aviso, estado vazio e par rótulo → valor.
export { Banner, BANNER_TONES } from "./banner";
export { EmptyState } from "./empty-state";
export { DetailList, DetailRow } from "./detail-row";
export { ActionButton, SECONDARY_ACTION_CLASS } from "./action-button";
export { StatGrid, StatTile, STAT_TILE_TONES } from "./stat-tile";

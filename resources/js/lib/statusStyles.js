// O mapa de estados da plataforma (LF-100369 F7, DESIGN-proposta §1).
//
// Antes havia 9 cópias: `getStatusColor`/`getStatusBadgeColor` iguais em 5
// ficheiros de comissões e pagamentos, `STATUS_COLORS` em 2 ficheiros de leads
// que diferiam entre si, e 2 mapas próprios (imobiliário, apólices). O mesmo
// «pago/ganho/activo» tinha 3 tratamentos.
//
// Cada estado aponta para um TOM; cada tom tem as suas classes. Texto sobre o
// fundo suave passa os 4,5:1 (texto 700 da semântica sobre o `-light`).
// Classes escritas por extenso: o Tailwind só gera o que lê no código.
export const TONES = {
    success: { bg: "bg-success-light", text: "text-success", border: "border-success/30", accentBorder: "border-t-success", leftBorder: "border-l-success" },
    warning: { bg: "bg-warning-light", text: "text-warning", border: "border-warning/30", accentBorder: "border-t-warning", leftBorder: "border-l-warning" },
    danger: { bg: "bg-danger-light", text: "text-danger", border: "border-danger/30", accentBorder: "border-t-danger", leftBorder: "border-l-danger" },
    info: { bg: "bg-info-light", text: "text-info", border: "border-info/30", accentBorder: "border-t-info", leftBorder: "border-l-info" },
    accent: { bg: "bg-accent-light", text: "text-accent-ink", border: "border-accent", accentBorder: "border-t-accent", leftBorder: "border-l-accent" },
    neutral: { bg: "bg-neutral-100", text: "text-neutral-800", border: "border-neutral-300", accentBorder: "border-t-neutral-500", leftBorder: "border-l-neutral-300" },
    // LF-100389 — «Simulação — não enviado / recebida» in the team WhatsApp
    // panel: its phase-1 look (amber-900 on amber-100, 4.5:1+), not a warning.
    simulation: { bg: "bg-amber-100", text: "text-amber-900", border: "border-amber-200", accentBorder: "border-t-amber-500", leftBorder: "border-l-amber-300" },
};

/** Comissões e pagamentos (`pending-receipt` / `pending-payment` / `paid`). */
export const COMMISSION_STATUS_TONE = {
    "pending-receipt": "danger",
    "pending-payment": "warning",
    paid: "success",
};

/** Funil das leads. */
export const LEAD_STATUS_TONE = {
    novo: "info",
    contactado: "neutral",
    qualificado: "accent",
    proposta: "warning",
    ganho: "success",
    perdido: "danger",
};

/** Leads do agente imobiliário. */
export const PROPERTY_LEAD_STATUS_TONE = {
    interested: "info",
    viewing: "accent",
    offer: "warning",
    closed: "success",
    lost: "danger",
};

/** Apólices. */
export const POLICY_STATUS_TONE = {
    active: "success",
    cancelled: "danger",
    suspended: "warning",
};

const tone = (map, status) => TONES[map[status]] ?? TONES.neutral;

/** Badge: fundo suave + texto do mesmo tom. */
export const statusBadge = (map, status) => {
    const t = tone(map, status);
    return `${t.bg} ${t.text}`;
};

/** Badge com contorno. */
export const statusBadgeBordered = (map, status) => {
    const t = tone(map, status);
    return `${t.bg} ${t.text} ${t.border}`;
};

/** Superfície de um cartão (fundo suave + borda). */
export const statusSurface = (map, status) => {
    const t = tone(map, status);
    return `${t.bg} ${t.border}`;
};

/** Barra de cor no topo de uma coluna (kanban). */
export const statusTopBorder = (map, status) => tone(map, status).accentBorder;

/** Barra de cor à esquerda de um cartão. */
export const statusLeftBorder = (map, status) => tone(map, status).leftBorder;

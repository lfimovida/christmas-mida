// LF-100710 (Plataforma 2.0, A1) — as cores da plataforma, num só sítio.
//
// Fonte: Figma «Plataforma 2.0», Design System · Fundamentos (node 703-845),
// modo claro. Regras e nomes: DESIGN.md (raiz do repositório).
//
// Dois blocos:
//   • `semantic` — os tokens 2.0 (bg/*, text/*, border/*, action/*, status/*,
//     chart/*, icon/*), com os nomes do Figma. Código novo usa estes.
//   • `legacy` — os nomes de antes (primary, secondary, accent, neutral, success…)
//     ficam como ALIASES, para nenhum ecrã mudar neste PR. A única mudança
//     visível: os neutros passam da escala fria (#212121…#F5F5F5) para o passo
//     mais próximo da escala quente do 2.0 (#201E1D…#F3F2F2).
//
// Ficheiro de dados puro (sem imports): o tailwind.config.js e a guarda
// tests/js/designTokensGuard.test.mjs leem-no.

// Primitivos do 2.0 (o Figma proíbe usá-los direto nos componentes; só servem
// para compor os semânticos abaixo).
export const warmNeutral = {
    white: '#FFFFFF',
    50: '#F8F4F4', 100: '#F3F2F2', 150: '#EBEBEB', 200: '#EAE7E7', 250: '#E4E2DF',
    300: '#D9D6D3', 400: '#BAB6B6', 500: '#A8A49F', 600: '#6F6B68', 700: '#605D5D',
    800: '#444141', 850: '#2D2B2A', 900: '#201E1D', 950: '#161514', 1000: '#0E0D0C',
};
const amber = { 50: '#FDF5DC', 100: '#FAEAB8', 300: '#ECC03F', 500: '#E3A500', 600: '#C99200', 700: '#8F6500' };
const red = { 50: '#FBE4E0', 500: '#D64534', 600: '#C8361C', 700: '#B42E17', 900: '#8A2517' };
const orange = { 50: '#FDEBDC', 500: '#E8782A', 900: '#8A3F0C' };
const green = { 50: '#E2F2E7', 500: '#3E9B5A', 900: '#1F5A31' };
const blue = { 50: '#E4ECFA', 500: '#3B6FD8', 900: '#1D3E7E' };

// Transparências do Figma (alpha/*) em hexadecimal de 8 dígitos.
const alpha = (hex, pct) => hex + Math.round((pct / 100) * 255).toString(16).padStart(2, '0').toUpperCase();

/**
 * Tokens 2.0 → grupos do Tailwind. Classe = utilitário + grupo + nome:
 *   bg/page → `bg-surface-page`, text/secondary → `text-fg-secondary`,
 *   border/default → `border-line`, action/primary → `bg-action-primary`.
 * O grupo existe porque os nomes do Figma colidem com os antigos
 * (`text-primary` já é #333 em 1175 sítios).
 */
export const semantic = {
    // bg/*
    surface: {
        DEFAULT: warmNeutral[50], // bg/surface
        page: warmNeutral[200],
        raised: warmNeutral.white,
        subtle: warmNeutral[200],
        muted: warmNeutral[100],
        hover: warmNeutral[300],
        inverse: warmNeutral[900],
        band: warmNeutral[950],
        'band-glow': alpha(amber[500], 16),
        'on-band': alpha(warmNeutral[100], 8),
        'on-band-hover': alpha(warmNeutral[100], 16),
        'on-band-selected': warmNeutral[100],
        scrim: alpha(warmNeutral[950], 60),
        accent: amber[500],
        'accent-subtle': amber[50],
        'accent-muted': amber[100],
        'positive-subtle': green[50],
        'negative-subtle': red[50],
        'caution-subtle': orange[50],
        'info-subtle': blue[50],
    },
    // text/*
    fg: {
        primary: warmNeutral[900],
        secondary: warmNeutral[700],
        tertiary: warmNeutral[500],
        inverse: warmNeutral[100],
        'on-band': warmNeutral[100],
        'on-band-secondary': alpha(warmNeutral[100], 60),
        'on-accent': warmNeutral[900],
        accent: amber[700],
        positive: green[900],
        negative: red[900],
        danger: red[700],
        caution: orange[900],
        info: blue[900],
    },
    // border/*
    line: {
        subtle: warmNeutral[150],
        DEFAULT: warmNeutral[300], // border/default
        strong: warmNeutral[500],
        focus: amber[500],
        'on-band': alpha(warmNeutral[100], 12),
    },
    // action/*
    action: {
        primary: amber[500],
        'primary-hover': amber[600],
        secondary: warmNeutral[200],
        'secondary-hover': warmNeutral[300],
        selected: warmNeutral[900],
        danger: red[600],
        'danger-hover': red[700],
    },
    // status/* (pontos, barras, ícones de estado; texto usa fg-*)
    status: {
        positive: green[500],
        caution: orange[500],
        negative: red[500],
        neutral: warmNeutral[500],
        accent: amber[500],
        info: blue[500],
    },
    // chart/*
    chart: { bar: warmNeutral[300], 'bar-active': amber[500], track: warmNeutral[200] },
    // icon/*
    icon: { primary: warmNeutral[900], secondary: warmNeutral[600] },
};

/**
 * Nomes de antes, mantidos como aliases. Os neutros apontam para um passo
 * quente próximo (valor antigo no comentário; porquê 100/250 e não 50/200:
 * DESIGN.md §1.2); o resto fica igual.
 * Trocar o dourado, os estados ou os raios é visível e fica para os cards
 * seguintes do épico LF-1680 (A3 em diante), cada um atrás de uma flag.
 */
export const legacy = {
    primary: {
        DEFAULT: warmNeutral[850], // #333333
        hover: warmNeutral[800], // #404040
        light: warmNeutral[100], // #F5F5F5
    },
    secondary: {
        DEFAULT: warmNeutral[250], // #E6E6E6
        hover: warmNeutral[300], // #D4D4D4
        light: warmNeutral[100], // #F0F0F0
    },
    // `accent` é só para FUNDOS. Texto sobre o dourado usa
    // `accent-foreground` (8,8:1); branco sobre o dourado dá 1,8:1 e falha a
    // WCAG. Texto ou ligação dourada sobre fundo claro usa `accent-ink`
    // (6,3:1 no branco): o próprio #EAB849 como texto só se lê sobre o escuro
    // (LF-100369). Valores inalterados no A1.
    accent: {
        DEFAULT: '#EAB849',
        hover: '#D4A43F',
        light: '#F8E9B8',
        ink: '#7A5B00',
        foreground: warmNeutral[900], // #212121
    },
    neutral: {
        950: warmNeutral[950], // era o #0A0A0A por omissão do Tailwind (5 usos)
        900: warmNeutral[900], // #212121
        800: warmNeutral[850], // #333333
        700: warmNeutral[800], // #4A4A4A
        600: warmNeutral[700], // #616161
        500: warmNeutral[600], // #787878
        400: warmNeutral[500], // #9E9E9E
        300: warmNeutral[400], // #BDBDBD
        200: warmNeutral[300], // #D4D4D4
        100: warmNeutral[250], // #E6E6E6
        50: warmNeutral[100], // #F5F5F5
    },
    white: warmNeutral.white,
    // Semânticas sóbrias (LF-100369): todas passam 4,5:1 sobre branco.
    // `light` = fundo suave do mesmo estado; o texto por cima usa o DEFAULT.
    // Mapa de estados: `lib/statusStyles.js`. Valores inalterados no A1.
    success: { DEFAULT: '#15803D', light: '#DCFCE7' },
    warning: { DEFAULT: '#C2410C', light: '#FFEDD5' },
    error: { DEFAULT: '#B91C1C', light: '#FEE2E2' },
    danger: { DEFAULT: '#B91C1C', hover: '#991B1B', light: '#FEE2E2' },
    info: { DEFAULT: '#1D4ED8', light: '#DBEAFE' },
};

// LF-1681 (Plataforma 2.0, A2) — escala tipográfica do Design System 2.0
// (Figma 703-845; tabela em design-tokens-2.0.md). Uma classe por estilo,
// `type-<nome>` (type-display-xl, type-label-m, type-numeric-l…), gerada pelo
// plugin em tailwind.config.js e só emitida quando usada. [tamanho, linha,
// tracking em em, peso]; `responsive` = Display/XL 28 → 32 (≥768) → 36 (≥1024).
export const typeScale = {
    'display-xl': { size: 28, line: 34, tracking: -0.03, weight: 600, responsive: { md: [32, 38], lg: [36, 40] } },
    'display-l': { size: 30, line: 36, tracking: -0.025, weight: 600 },
    'display-m': { size: 22, line: 28, tracking: -0.02, weight: 600 },
    'heading-l': { size: 18, line: 24, tracking: -0.01, weight: 600 },
    'heading-m': { size: 16, line: 22, tracking: -0.01, weight: 600 },
    'heading-s': { size: 14, line: 20, weight: 600 },
    'body-l': { size: 14, line: 20, weight: 400 },
    'body-m': { size: 13.5, line: 20, weight: 400 },
    'body-s': { size: 12.5, line: 18, weight: 400 },
    'label-l': { size: 13.5, line: 20, weight: 600 },
    'label-m': { size: 13.5, line: 20, weight: 500 },
    'label-s': { size: 12, line: 16, weight: 600 },
    'label-xs': { size: 11, line: 14, weight: 600 },
    caption: { size: 12, line: 16, weight: 400 },
    overline: { size: 11.5, line: 16, tracking: 0.06, weight: 600, uppercase: true },
    'numeric-l': { size: 30, line: 36, tracking: -0.025, weight: 600, tabular: true },
    'numeric-m': { size: 13.5, line: 20, weight: 600, tabular: true },
};

import defaultTheme from "tailwindcss/defaultTheme";
import forms from "@tailwindcss/forms";
import plugin from "tailwindcss/plugin";
import { legacy, semantic, typeScale } from "./design-tokens.js";

// LF-1681 — `type-<estilo>` a partir de typeScale (design-tokens.js).
const typeUtilities = plugin(({ addUtilities, theme }) => {
    const rule = (size, line) => ({ fontSize: `${size}px`, lineHeight: `${line}px` });
    const out = {};
    for (const [name, t] of Object.entries(typeScale)) {
        const r = { ...rule(t.size, t.line), fontWeight: String(t.weight) };
        if (t.tracking) r.letterSpacing = `${t.tracking}em`;
        if (t.uppercase) r.textTransform = "uppercase";
        if (t.tabular) r.fontVariantNumeric = "tabular-nums";
        for (const [bp, [size, line]] of Object.entries(t.responsive ?? {})) {
            r[`@media (min-width: ${theme(`screens.${bp}`)})`] = rule(size, line);
        }
        out[`.type-${name}`] = r;
    }
    addUtilities(out);
});

/** @type {import('tailwindcss').Config} */
export default {
    content: [
        "./vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php",
        "./storage/framework/views/*.php",
        "./resources/views/**/*.blade.php",
        "./resources/js/**/*.jsx",
        // Plain .js too. Class strings live in .js helpers as well as in
        // components — `Components/ProcessManagement/dateTimeInput.js` holds the
        // whole LF-1089 rule, and while this glob said `.jsx` only, Tailwind
        // never saw those class names, never emitted the CSS, and the feature
        // was inert in every build: the class was on the element and the
        // `::-webkit-calendar-picker-indicator` rule simply did not exist, so
        // the native black icon stayed next to the designed one.
        "./resources/js/**/*.js",
    ],

    theme: {
    	extend: {
    		fontFamily: {
    			sans: [
    				'BwModelica',
                    ...defaultTheme.fontFamily.sans
                ]
    		},
    		colors: {
    			// LF-100710 (Plataforma 2.0, A1): os valores vivem em design-tokens.js.
    			// `legacy` = os nomes de antes (primary, accent, neutral, success…),
    			// mantidos como aliases; `semantic` = os tokens 2.0 do Figma
    			// (surface-*, fg-*, line-*, action-*, status-*, chart-*, icon-*).
    			// Código novo usa os 2.0. Regras: DESIGN.md.
    			...legacy,
    			...semantic,
    			// Cores de marcas de terceiros (logótipos, botões de partilha) e do
    			// folheto impresso: únicas cores fora da paleta, com nome, para a
    			// guarda de `[#…]` não ter excepções (LF-100369 F7).
    			brand: {
    				whatsapp: '#25D366',
    				'whatsapp-hover': '#20BA5A',
    				linkedin: '#0A66C2',
    				multibanco: '#003DA5',
    				navy: '#1B2A4A',
    			},
    		},
    		// O BwModelica não tem ficheiro 600: `font-semibold` era desenhado com
    		// o 700 na mesma. Declarado aqui para a escala dizer a verdade.
    		fontWeight: {
    			semibold: '700',
    		},
    		// 4 raios (DESIGN-proposta §4): none (tabelas), lg 8 px (células,
    		// menus), 2xl 16 px (cartões, modais), full (botões, campos, badges).
    		// 2 sombras (§5): sm (cartões) e lg (modais, menus, toasts). As antigas
    		// `below`/`right` (83 cartões) passaram a sm. A guarda
    		// tests/js/designTokensGuard recusa as outras (LF-100369 F7).
    		borderRadius: {
    			lg: 'var(--radius)',
    		}
    	}
    },

    plugins: [forms, require("tailwindcss-animate"), typeUtilities],
};

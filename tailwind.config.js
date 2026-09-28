import defaultTheme from "tailwindcss/defaultTheme";
import forms from "@tailwindcss/forms";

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
    			// Design Tokens - Cores Semânticas (use estas para novo código)
                primary: {
                    DEFAULT: '#333333',
                    hover: '#404040',
                    light: '#F5F5F5',
                },
                secondary: {
                    DEFAULT: '#E6E6E6',
                    hover: '#D4D4D4',
                    light: '#F0F0F0',
                },
    			// `accent` é só para FUNDOS. Texto sobre o dourado usa
    			// `accent-foreground` (#212121, 8,8:1); branco sobre o dourado dá
    			// 1,8:1 e falha a WCAG. Texto ou ligação dourada sobre fundo claro
    			// usa `accent-ink` (6,3:1 no branco, 5,1:1 no #E6E6E6): o próprio
    			// #EAB849 como texto só se lê sobre #212121/#333 (LF-100369).
    			accent: {
    				DEFAULT: '#EAB849',
    				hover: '#D4A43F',
    				light: '#F8E9B8',
    				ink: '#7A5B00',
    				foreground: '#212121',
    			},
    			neutral: {
    				900: '#212121',
    				800: '#333333',
    				700: '#4A4A4A',
    				600: '#616161',
    				500: '#787878',
    				400: '#9E9E9E',
    				300: '#BDBDBD',
    				200: '#D4D4D4',
    				100: '#E6E6E6',
    				50: '#F5F5F5',
    			},
    			white: '#FFFFFF',
    			// Semânticas sóbrias: os valores antigos eram neon (#00FF00 dava
    			// 1,37:1 sobre branco). Todos passam 4,5:1 sobre branco (LF-100369).
    			// `light` = fundo suave do mesmo estado (badges, avisos); o texto
    			// por cima usa o DEFAULT. Mapa de estados: `lib/statusStyles.js`.
    			success: { DEFAULT: '#15803D', light: '#DCFCE7' },
    			warning: { DEFAULT: '#C2410C', light: '#FFEDD5' },
    			error: { DEFAULT: '#B91C1C', light: '#FEE2E2' },
    			danger: { DEFAULT: '#B91C1C', hover: '#991B1B', light: '#FEE2E2' },
    			info: { DEFAULT: '#1D4ED8', light: '#DBEAFE' },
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

    plugins: [forms, require("tailwindcss-animate")],
};

import defaultTheme from "tailwindcss/defaultTheme";
import forms from "@tailwindcss/forms";

/** @type {import('tailwindcss').Config} */
export default {
    darkMode: ["class"],
    content: [
        "./vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php",
        "./storage/framework/views/*.php",
        "./resources/views/**/*.blade.php",
        "./resources/js/**/*.jsx",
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
    				DEFAULT: 'var(--color-primary)',
    				hover: 'var(--color-primary-hover)',
    				light: 'var(--color-primary-light)',
    			},
    			secondary: {
    				DEFAULT: 'var(--color-secondary)',
    				hover: 'var(--color-secondary-hover)',
    				light: 'var(--color-secondary-light)',
    			},
    			accent: {
    				DEFAULT: 'var(--color-accent)',
    				hover: 'var(--color-accent-hover)',
    				light: 'var(--color-accent-light)',
    			},
    			neutral: {
    				900: 'var(--color-neutral-900)',
    				800: 'var(--color-neutral-800)',
    				700: 'var(--color-neutral-700)',
    				600: 'var(--color-neutral-600)',
    				500: 'var(--color-neutral-500)',
    				400: 'var(--color-neutral-400)',
    				300: 'var(--color-neutral-300)',
    				200: 'var(--color-neutral-200)',
    				100: 'var(--color-neutral-100)',
    				50: 'var(--color-neutral-50)',
    			},
    			white: 'var(--color-white)',
    			success: 'var(--color-success)',
    			warning: 'var(--color-warning)',
    			error: 'var(--color-error)',

    			// Legacy Support - Mantém compatibilidade (deprecated, use cores semânticas)
    			'lf-blue': 'var(--lf-blue)',
    			'lf-orange': 'var(--lf-orange)',
    			'lf-light-blue': 'var(--lf-light-blue)',
    		},
    		boxShadow: {
    			right: '10px 0 15px -3px rgba(0, 0, 0, 0.1)',
    			below: '0 10px 15px -3px rgba(0, 0, 0, 0.1)'
    		},
    		borderRadius: {
    			lg: 'var(--radius)',
    			md: 'calc(var(--radius) - 2px)',
    			sm: 'calc(var(--radius) - 4px)'
    		}
    	}
    },

    plugins: [forms, require("tailwindcss-animate")],
};
